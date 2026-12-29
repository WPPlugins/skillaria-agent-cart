<?php
/**
 * Хранилище корзин агента (на сервере, вне сессии WC). Корзина живёт CART_TTL.
 * cart_id — случайный секрет: кто знает id, тот может читать и менять корзину.
 */

defined('ABSPATH') || exit;

class Agent_Cart_Store {

	const CART_TTL  = 7 * DAY_IN_SECONDS;
	const MAX_ITEMS = 50;
	const MAX_QTY   = 100;

	public static function create(): array {
		$cart = [
			'id'         => wp_generate_password(32, false, false),
			'items'      => [],
			'created_at' => time(),
			'updated_at' => time(),
		];
		self::save($cart);
		return $cart;
	}

	public static function get(string $id): ?array {
		if (!preg_match('/^[A-Za-z0-9]{32}$/', $id)) {
			return null;
		}
		$cart = get_transient(self::key($id));
		return is_array($cart) ? $cart : null;
	}

	public static function save(array $cart): void {
		$cart['updated_at'] = time();
		set_transient(self::key($cart['id']), $cart, self::CART_TTL);
	}

	/**
	 * Добавляет товар (или увеличивает количество). quantity=0 в set-режиме удаляет позицию.
	 *
	 * @return array|WP_Error
	 */
	public static function add_item(array $cart, int $product_id, int $variation_id, int $quantity, bool $set = false) {
		$product = wc_get_product($variation_id ?: $product_id);
		$parent = $product && $product->is_type('variation') ? wc_get_product($product->get_parent_id()) : $product;
		if (!$product || !$parent || !Agent_Cart_Catalog::is_public($parent) || $product->get_status() !== 'publish') {
			return new WP_Error('agent_cart_no_product', __('Product not found.', 'skillaria-agent-cart'), ['status' => 404]);
		}
		if ($product->is_type('variable')) {
			return new WP_Error('agent_cart_need_variation', __('This product has variations: pass variation_id (see get_product).', 'skillaria-agent-cart'), ['status' => 400]);
		}
		if ($product->is_type('variation')) {
			if ($product_id && $product->get_parent_id() !== $product_id) {
				return new WP_Error('agent_cart_bad_variation', __('variation_id does not belong to product_id.', 'skillaria-agent-cart'), ['status' => 400]);
			}
			$product_id   = $product->get_parent_id();
			$variation_id = $product->get_id();
		} elseif (!in_array($product->get_type(), ['simple'], true)) {
			return new WP_Error('agent_cart_unsupported', __('This product type cannot be added by an agent.', 'skillaria-agent-cart'), ['status' => 400]);
		}
		if (!$product->is_purchasable()) {
			return new WP_Error('agent_cart_not_purchasable', __('Product is not purchasable.', 'skillaria-agent-cart'), ['status' => 400]);
		}

		$key = $product_id . ':' . $variation_id;
		$qty = $set ? $quantity : (($cart['items'][$key]['quantity'] ?? 0) + $quantity);
		if ($qty <= 0) {
			unset($cart['items'][$key]);
			self::save($cart);
			return $cart;
		}
		$qty = min($qty, self::MAX_QTY);
		if (!$product->is_in_stock()) {
			return new WP_Error('agent_cart_stock', __('Out of stock.', 'skillaria-agent-cart'), ['status' => 409, 'stock_quantity' => 0]);
		}
		if (!$product->has_enough_stock($qty)) {
			$available = (int) $product->get_stock_quantity();
			return new WP_Error('agent_cart_stock', sprintf(
				/* translators: 1: requested quantity, 2: available quantity */
				__('Not enough stock: requested %1$d, available %2$d. Add the available quantity or choose another product.', 'skillaria-agent-cart'),
				$qty,
				$available
			), ['status' => 409, 'stock_quantity' => $available]);
		}
		if (!isset($cart['items'][$key]) && count($cart['items']) >= self::MAX_ITEMS) {
			return new WP_Error('agent_cart_full', __('Too many items in cart.', 'skillaria-agent-cart'), ['status' => 400]);
		}
		$cart['items'][$key] = ['product_id' => $product_id, 'variation_id' => $variation_id, 'quantity' => $qty];
		$first = empty($cart['built_at']);
		if ($first) {
			$cart['built_at'] = time();
		}
		self::save($cart);
		if ($first) {
			/** Первый товар в корзине агента: корзина «собрана» (шаг воронки). */
			do_action('agent_cart_built', $cart);
		}
		return $cart;
	}

	/** Корзина с актуальными ценами и суммой. */
	public static function present(array $cart): array {
		$items = [];
		$total = 0.0;
		foreach ($cart['items'] as $it) {
			$p = wc_get_product($it['variation_id'] ?: $it['product_id']);
			if (!$p) {
				continue;
			}
			$line   = (float) $p->get_price() * $it['quantity'];
			$total += $line;
			$items[] = [
				'product_id'   => $it['product_id'],
				'variation_id' => $it['variation_id'] ?: null,
				'name'         => $p->get_name(),
				'attributes'   => (object) self::labels($p),
				'quantity'     => $it['quantity'],
				'unit_price'   => Agent_Cart_Catalog::money($p->get_price()),
				'line_total'   => Agent_Cart_Catalog::money($line),
				'in_stock'     => $p->has_enough_stock($it['quantity']) && $p->is_in_stock(),
			];
		}
		return [
			'cart_id'    => $cart['id'],
			'items'      => $items,
			'item_count' => array_sum(array_column($items, 'quantity')),
			'subtotal'   => Agent_Cart_Catalog::money($total),
			'currency'   => get_woocommerce_currency(),
			'checkout_url' => Agent_Cart_Handoff::url($cart),
			'note'       => __('Give checkout_url to the shopper: it opens this cart on the store website for review and payment. Subtotal excludes shipping, taxes and coupons; final total is shown at checkout.', 'skillaria-agent-cart'),
			'expires_at' => gmdate('c', $cart['updated_at'] + self::CART_TTL),
		];
	}

	private static function labels(WC_Product $p): array {
		$out = [];
		if ($p->is_type('variation')) {
			$parent = wc_get_product($p->get_parent_id());
			foreach ($p->get_variation_attributes(false) as $k => $v) {
				$out[wc_attribute_label($k, $parent)] = $v;
			}
		}
		return $out;
	}

	private static function key(string $id): string {
		return 'agent_cart_' . $id;
	}
}
