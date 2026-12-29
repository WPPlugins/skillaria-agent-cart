<?php
/**
 * Передача корзины покупателю: подписанная ссылка /?agent-cart=<cart_id>.<exp>.<sig>
 * Ссылка открывает страницу подтверждения; только после нажатия кнопки (POST с nonce)
 * корзина WooCommerce заменяется содержимым корзины агента и покупатель попадает в корзину.
 */

defined('ABSPATH') || exit;

class Agent_Cart_Handoff {

	const QUERY_VAR = 'agent-cart';
	const META_KEY  = '_agent_cart_id';

	const FIELD_TOKEN = 'agent_cart_token';
	const FIELD_NONCE = 'agent_cart_nonce';

	/**
	 * Префикс «woocommerce» нужен намеренно: для гостей WooCommerce привязывает такие nonce
	 * к id сессии покупателя (фильтр nonce_user_logged_out), иначе nonce у всех гостей одинаковый.
	 */
	const NONCE_ACTION = 'woocommerce-skillaria-agent-cart-confirm';

	public static function init(): void {
		add_action('wp_loaded', [self::class, 'maybe_open'], 20);
		add_action('woocommerce_checkout_order_created', [self::class, 'tag_order']);
		add_action('woocommerce_store_api_checkout_order_processed', [self::class, 'tag_order']);
		add_action('woocommerce_payment_complete', [self::class, 'mark_paid']);
		add_action('woocommerce_order_status_processing', [self::class, 'mark_paid']);
		add_action('woocommerce_order_status_completed', [self::class, 'mark_paid']);
	}

	public static function url(array $cart): string {
		$exp = $cart['updated_at'] + Agent_Cart_Store::CART_TTL;
		$tok = $cart['id'] . '.' . $exp . '.' . self::sign($cart['id'] . '.' . $exp);
		return add_query_arg(self::QUERY_VAR, $tok, home_url('/'));
	}

	/** @return string|null cart_id, если подпись верна и срок не истёк */
	public static function verify(string $token): ?string {
		$parts = explode('.', $token);
		if (count($parts) !== 3) {
			return null;
		}
		[$id, $exp, $sig] = $parts;
		if (!ctype_digit($exp) || (int) $exp < time()) {
			return null;
		}
		return hash_equals(self::sign($id . '.' . $exp), $sig) ? $id : null;
	}

	/**
	 * Открытие ссылки (GET) ничего не меняет: показывает состав корзины и просит подтверждения.
	 * Корзина WooCommerce наполняется только после POST формы подтверждения с nonce.
	 */
	public static function maybe_open(): void {
		if (is_admin() || wp_doing_ajax() || !function_exists('WC')) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- presence check only, to route the request; confirm() verifies the nonce before using any input.
		if (isset($_POST[self::FIELD_TOKEN])) {
			self::confirm();
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- GET only renders a confirmation page, no state changes.
		if (!isset($_GET[self::QUERY_VAR])) {
			return;
		}
		nocache_headers();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- see above; the token is HMAC-signed and checked.
		$token = sanitize_text_field(wp_unslash($_GET[self::QUERY_VAR]));
		$cart  = self::cart_from_token($token);
		if (!$cart) {
			self::invalid();
		}
		self::render_confirmation($cart, $token);
	}

	/** POST формы подтверждения: nonce + подпись ссылки, затем замена корзины WC. */
	private static function confirm(): void {
		nocache_headers();
		$nonce = isset($_POST[self::FIELD_NONCE]) ? sanitize_text_field(wp_unslash($_POST[self::FIELD_NONCE])) : '';
		$token = isset($_POST[self::FIELD_TOKEN]) ? sanitize_text_field(wp_unslash($_POST[self::FIELD_TOKEN])) : '';
		if (!wp_verify_nonce($nonce, self::NONCE_ACTION)) {
			wc_add_notice(__('The confirmation has expired. Please open the cart link again.', 'skillaria-agent-cart'), 'error');
			wp_safe_redirect(wc_get_page_permalink('shop'));
			exit;
		}
		$cart = self::cart_from_token($token);
		if (!$cart) {
			self::invalid();
		}

		if (WC()->session && !WC()->session->has_session()) {
			WC()->session->set_customer_session_cookie(true);
		}
		WC()->cart->empty_cart();
		$skipped = 0;
		foreach ($cart['items'] as $it) {
			$variation = [];
			if ($it['variation_id']) {
				$v = wc_get_product($it['variation_id']);
				$variation = $v ? $v->get_variation_attributes() : [];
			}
			$ok = WC()->cart->add_to_cart($it['product_id'], $it['quantity'], $it['variation_id'], $variation, ['agent_cart_id' => $cart['id']]);
			if (!$ok) {
				$skipped++;
			}
		}
		WC()->session->set('agent_cart_id', $cart['id']);

		if (empty($cart['opened_at'])) {
			$cart['opened_at'] = time();
			Agent_Cart_Store::save($cart);
		}
		do_action('agent_cart_opened', $cart);

		if ($skipped) {
			wc_add_notice(__('Some items prepared by the assistant are no longer available and were not added.', 'skillaria-agent-cart'), 'notice');
		} else {
			wc_add_notice(__('Your cart was prepared by an AI assistant. Please review it before checkout.', 'skillaria-agent-cart'), 'success');
		}
		wp_safe_redirect(wc_get_cart_url());
		exit;
	}

	private static function cart_from_token(string $token): ?array {
		$id = self::verify($token);
		return $id ? Agent_Cart_Store::get($id) : null;
	}

	private static function invalid(): void {
		wc_add_notice(__('This cart link has expired or is invalid.', 'skillaria-agent-cart'), 'error');
		wp_safe_redirect(wc_get_page_permalink('shop'));
		exit;
	}

	/** Страница подтверждения: состав корзины агента, предупреждение о замене текущей корзины, кнопка. */
	private static function render_confirmation(array $cart, string $token): void {
		$data = Agent_Cart_Store::present($cart);
		$html = '<h1>' . esc_html__('Cart prepared by an AI assistant', 'skillaria-agent-cart') . '</h1>';
		if (!$data['items']) {
			$html .= '<p>' . esc_html__('This cart is empty.', 'skillaria-agent-cart') . '</p>';
			$html .= '<p><a href="' . esc_url(wc_get_page_permalink('shop')) . '">' . esc_html__('Go to the shop', 'skillaria-agent-cart') . '</a></p>';
		} else {
			$html .= '<p>' . esc_html__('An AI assistant has prepared the following items. Add them to your cart to review and check out on this website.', 'skillaria-agent-cart') . '</p><ul>';
			foreach ($data['items'] as $it) {
				$attrs = [];
				foreach ((array) $it['attributes'] as $k => $v) {
					$attrs[] = $k . ': ' . $v;
				}
				$html .= '<li>' . esc_html($it['name'] . ($attrs ? ' (' . implode(', ', $attrs) . ')' : '')) . ' &times; ' . esc_html((string) $it['quantity']) . '</li>';
			}
			$html .= '</ul>';
			if (!WC()->cart->is_empty()) {
				$html .= '<p><strong>' . esc_html__('The items currently in your cart will be replaced.', 'skillaria-agent-cart') . '</strong></p>';
			}
			$html .= '<form method="post" action="' . esc_url(home_url('/')) . '">'
				. '<input type="hidden" name="' . esc_attr(self::FIELD_TOKEN) . '" value="' . esc_attr($token) . '" />'
				. '<input type="hidden" name="' . esc_attr(self::FIELD_NONCE) . '" value="' . esc_attr(wp_create_nonce(self::NONCE_ACTION)) . '" />'
				. '<p><button type="submit" class="button">' . esc_html__('Add to my cart', 'skillaria-agent-cart') . '</button> '
				. '<a href="' . esc_url(wc_get_page_permalink('shop')) . '">' . esc_html__('Cancel', 'skillaria-agent-cart') . '</a></p>'
				. '</form>';
		}
		$allowed = [
			'h1'     => [],
			'p'      => [],
			'ul'     => [],
			'li'     => [],
			'strong' => [],
			'a'      => ['href' => true],
			'form'   => ['method' => true, 'action' => true],
			'input'  => ['type' => true, 'name' => true, 'value' => true],
			'button' => ['type' => true, 'class' => true],
		];
		header('X-Robots-Tag: noindex');
		wp_die(wp_kses($html, $allowed), esc_html__('Cart prepared by an AI assistant', 'skillaria-agent-cart'), ['response' => 200]);
	}

	/** Помечает заказ id корзины агента (HPOS-совместимо через meta API заказа). */
	public static function tag_order($order): void {
		if (!$order instanceof WC_Order || !WC()->session) {
			return;
		}
		$id = WC()->session->get('agent_cart_id');
		if ($id && Agent_Cart_Store::get($id)) {
			$order->update_meta_data(self::META_KEY, $id);
			$order->save();
			WC()->session->set('agent_cart_id', null);
			do_action('agent_cart_order_created', $order, $id);
		}
	}

	public static function mark_paid($order_id): void {
		$order = wc_get_order($order_id);
		$id    = $order ? $order->get_meta(self::META_KEY) : '';
		if ($id && !$order->get_meta('_agent_cart_paid')) {
			$order->update_meta_data('_agent_cart_paid', time());
			$order->save();
			do_action('agent_cart_order_paid', $order, $id);
		}
	}

	private static function sign(string $data): string {
		return substr(hash_hmac('sha256', $data, wp_salt('auth') . 'skillaria-agent-cart'), 0, 32);
	}
}
