<?php
/**
 * Обнаружение магазина агентами: /llms.txt и markdown-версии карточек товаров.
 * Разметку Schema.org Product/Offer выводит сам WooCommerce.
 */

defined('ABSPATH') || exit;

class Agent_Cart_Discovery {

	public static function init(): void {
		add_action('parse_request', [self::class, 'maybe_llms_txt'], 0);
		add_action('template_redirect', [self::class, 'maybe_markdown'], 0);
		add_action('wp_head', [self::class, 'head_links']);
	}

	public static function maybe_llms_txt(): void {
		$path = wp_parse_url(isset($_SERVER['REQUEST_URI']) ? esc_url_raw(wp_unslash($_SERVER['REQUEST_URI'])) : '', PHP_URL_PATH);
		$home = rtrim((string) wp_parse_url(home_url('/'), PHP_URL_PATH), '/');
		if ($path !== $home . '/llms.txt' || !apply_filters('agent_cart_enabled', true)) {
			return;
		}
		self::send(self::llms_txt(), 'text/plain');
	}

	public static function llms_txt(): string {
		$api  = rest_url('agent-cart/v1');
		$name = get_bloginfo('name');
		$out  = "# {$name}\n\n";
		$desc = get_bloginfo('description');
		if ($desc !== '') {
			$out .= '> ' . $desc . "\n\n";
		}
		$out .= __('AI assistants can search this store, build a cart and hand the shopper a checkout link. The assistant never handles payment: the shopper reviews the cart and pays on this website.', 'skillaria-agent-cart') . "\n\n";
		$out .= "## " . __('Agent access', 'skillaria-agent-cart') . "\n\n";
		$out .= '- [MCP server (Streamable HTTP)](' . $api . '/mcp): tools search_products, get_product, create_cart, add_to_cart, get_cart' . "\n";
		$out .= '- [REST: search products](' . $api . '/products?q=): GET, params q, category, limit, page' . "\n";
		$out .= '- REST: product details: GET ' . $api . '/products/{id}' . "\n";
		$out .= '- REST: cart: POST ' . $api . '/carts, POST ' . $api . '/carts/{cart_id}/items {product_id|variation_id, quantity}, GET ' . $api . '/carts/{cart_id} (returns checkout_url)' . "\n";
		$out .= '- ' . __('Any product page is available as Markdown: append ?format=md', 'skillaria-agent-cart') . "\n\n";

		$cats = get_terms(['taxonomy' => 'product_cat', 'hide_empty' => true, 'number' => 30]);
		if (!is_wp_error($cats) && $cats) {
			$out .= "## " . __('Categories', 'skillaria-agent-cart') . "\n\n";
			foreach ($cats as $c) {
				$out .= '- [' . $c->name . '](' . get_term_link($c) . '): ' . $c->count . "\n";
			}
			$out .= "\n";
		}
		$out .= "## " . __('Products', 'skillaria-agent-cart') . "\n\n";
		$limit = (int) apply_filters('agent_cart_llms_products', 100);
		foreach (wc_get_products(['status' => 'publish', 'visibility' => 'catalog', 'has_password' => false, 'limit' => $limit, 'orderby' => 'popularity']) as $p) {
			if (!Agent_Cart_Catalog::is_public($p)) {
				continue;
			}
			$out .= '- [' . $p->get_name() . '](' . add_query_arg('format', 'md', $p->get_permalink()) . '): '
				. self::price_text($p) . ' ' . get_woocommerce_currency()
				. ($p->is_in_stock() ? '' : ' — ' . __('out of stock', 'skillaria-agent-cart')) . "\n";
		}
		return apply_filters('agent_cart_llms_txt', $out);
	}

	public static function maybe_markdown(): void {
		if (!is_singular('product') || !apply_filters('agent_cart_enabled', true)) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- публичный выбор формата, без изменения данных.
		$format = isset($_GET['format']) ? sanitize_key(wp_unslash($_GET['format'])) : '';
		$accept = isset($_SERVER['HTTP_ACCEPT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_ACCEPT'])) : '';
		$want   = $format === 'md' || str_contains(strtolower($accept), 'text/markdown');
		if (!$want) {
			return;
		}
		$p = wc_get_product(get_queried_object_id());
		if (!$p || !Agent_Cart_Catalog::is_public($p)) {
			return;
		}
		self::send(self::product_markdown($p), 'text/markdown');
	}

	public static function product_markdown(WC_Product $p): string {
		$d   = Agent_Cart_Catalog::details($p);
		$md  = '# ' . $d['name'] . "\n\n";
		$md .= '- ' . __('Product ID', 'skillaria-agent-cart') . ': ' . $d['id'] . "\n";
		$md .= '- ' . __('Price', 'skillaria-agent-cart') . ': ' . self::price_text($p) . ' ' . $d['currency'] . "\n";
		$md .= '- ' . __('In stock', 'skillaria-agent-cart') . ': ' . ($d['in_stock'] ? __('yes', 'skillaria-agent-cart') : __('no', 'skillaria-agent-cart')) . "\n";
		if ($d['categories']) {
			$md .= '- ' . __('Categories', 'skillaria-agent-cart') . ': ' . implode(', ', $d['categories']) . "\n";
		}
		if ($d['sku']) {
			$md .= '- SKU: ' . $d['sku'] . "\n";
		}
		$md .= '- URL: ' . $d['url'] . "\n";
		if ($d['image']) {
			$md .= "\n![" . $d['name'] . '](' . $d['image'] . ")\n";
		}
		if ($d['description']) {
			$md .= "\n## " . __('Description', 'skillaria-agent-cart') . "\n\n" . trim($d['description']) . "\n";
		}
		if (!empty($d['variations'])) {
			$md .= "\n## " . __('Variations', 'skillaria-agent-cart') . "\n\n| variation_id | " . __('Options', 'skillaria-agent-cart') . ' | ' . __('Price', 'skillaria-agent-cart') . ' | ' . __('In stock', 'skillaria-agent-cart') . " |\n|---|---|---|---|\n";
			foreach ($d['variations'] as $v) {
				$opts = [];
				foreach ($v['attributes'] as $k => $val) {
					$opts[] = $k . ': ' . ($val === '' ? __('any', 'skillaria-agent-cart') : $val);
				}
				$md .= '| ' . $v['variation_id'] . ' | ' . implode(', ', $opts) . ' | ' . $v['price'] . ' | ' . ($v['in_stock'] ? __('yes', 'skillaria-agent-cart') : __('no', 'skillaria-agent-cart')) . " |\n";
			}
		}
		$md .= "\n" . sprintf(
			/* translators: %s: MCP endpoint URL */
			__('To buy: an AI assistant can add this product to a cart via the MCP server %s and give the shopper the checkout link.', 'skillaria-agent-cart'),
			rest_url('agent-cart/v1/mcp')
		) . "\n";
		return apply_filters('agent_cart_product_markdown', $md, $p);
	}

	public static function head_links(): void {
		if (is_singular('product')) {
			echo '<link rel="alternate" type="text/markdown" href="' . esc_url(add_query_arg('format', 'md', get_permalink())) . '" />' . "\n";
		}
	}

	private static function price_text(WC_Product $p): string {
		if ($p->is_type('variable')) {
			$min = $p->get_variation_price('min');
			$max = $p->get_variation_price('max');
			return $min === $max ? (string) Agent_Cart_Catalog::money($min) : Agent_Cart_Catalog::money($min) . '–' . Agent_Cart_Catalog::money($max);
		}
		return (string) Agent_Cart_Catalog::money($p->get_price());
	}

	private static function send(string $body, string $type): void {
		status_header(200);
		header('Content-Type: ' . $type . '; charset=utf-8');
		header('X-Robots-Tag: noindex');
		header('X-Content-Type-Options: nosniff');
		header('Vary: Accept');
		echo wp_strip_all_tags($body); // phpcs:ignore WordPress.Security.EscapeOutput -- text/plain or text/markdown, tags stripped, nosniff set
		exit;
	}
}
