<?php
/**
 * REST API для агентов: /wp-json/agent-cart/v1/
 */

defined('ABSPATH') || exit;

class Agent_Cart_REST {

	const NS = 'agent-cart/v1';

	/** Запросов в минуту с одного IP. */
	const RATE_LIMIT = 60;

	public function register_routes(): void {
		$perm = [$this, 'permission'];

		register_rest_route(self::NS, '/products', [
			'methods'             => 'GET',
			'callback'            => [$this, 'search_products'],
			'permission_callback' => $perm,
			'args'                => [
				'q'        => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
				'category' => ['type' => 'string', 'default' => '', 'sanitize_callback' => 'sanitize_text_field'],
				'limit'    => ['type' => 'integer', 'default' => 10, 'minimum' => 1, 'maximum' => 50],
				'page'     => ['type' => 'integer', 'default' => 1, 'minimum' => 1],
			],
		]);
		register_rest_route(self::NS, '/products/(?P<id>\d+)', [
			'methods'             => 'GET',
			'callback'            => [$this, 'get_product'],
			'permission_callback' => $perm,
		]);
		register_rest_route(self::NS, '/carts', [
			'methods'             => 'POST',
			'callback'            => [$this, 'create_cart'],
			'permission_callback' => $perm,
		]);
		register_rest_route(self::NS, '/carts/(?P<cart_id>[A-Za-z0-9]{32})', [
			'methods'             => 'GET',
			'callback'            => [$this, 'get_cart'],
			'permission_callback' => $perm,
		]);
		register_rest_route(self::NS, '/carts/(?P<cart_id>[A-Za-z0-9]{32})/items', [
			'methods'             => 'POST',
			'callback'            => [$this, 'add_to_cart'],
			'permission_callback' => $perm,
			'args'                => [
				'product_id'   => ['type' => 'integer', 'default' => 0, 'minimum' => 0],
				'variation_id' => ['type' => 'integer', 'default' => 0, 'minimum' => 0],
				'quantity'     => ['type' => 'integer', 'default' => 1, 'minimum' => 0, 'maximum' => Agent_Cart_Store::MAX_QTY],
				'set'          => ['type' => 'boolean', 'default' => false],
			],
		]);
	}

	/** Публичный доступ для агентов + ограничение частоты по IP. */
	public function permission() {
		if (!apply_filters('agent_cart_enabled', true)) {
			return new WP_Error('agent_cart_disabled', __('Agent Cart is disabled.', 'skillaria-agent-cart'), ['status' => 503]);
		}
		$ip    = sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'] ?? ''));
		$key   = 'agent_cart_rl_' . md5($ip . '|' . floor(time() / 60));
		$count = (int) get_transient($key);
		$limit = (int) apply_filters('agent_cart_rate_limit', self::RATE_LIMIT);
		if ($count >= $limit) {
			return new WP_Error('agent_cart_rate_limited', __('Too many requests, retry in a minute.', 'skillaria-agent-cart'), ['status' => 429]);
		}
		set_transient($key, $count + 1, 70);
		return true;
	}

	public function search_products(WP_REST_Request $r) {
		return rest_ensure_response(Agent_Cart_Catalog::search($r['q'], $r['category'], (int) $r['limit'], (int) $r['page']));
	}

	public function get_product(WP_REST_Request $r) {
		$p = wc_get_product((int) $r['id']);
		if (!$p || !Agent_Cart_Catalog::is_public($p)) {
			return new WP_Error('agent_cart_no_product', __('Product not found.', 'skillaria-agent-cart'), ['status' => 404]);
		}
		return rest_ensure_response(Agent_Cart_Catalog::details($p));
	}

	public function create_cart() {
		$cart = Agent_Cart_Store::create();
		$res  = rest_ensure_response(Agent_Cart_Store::present($cart));
		$res->set_status(201);
		return $res;
	}

	public function get_cart(WP_REST_Request $r) {
		$cart = Agent_Cart_Store::get($r['cart_id']);
		return $cart ? rest_ensure_response(Agent_Cart_Store::present($cart)) : $this->no_cart();
	}

	public function add_to_cart(WP_REST_Request $r) {
		$cart = Agent_Cart_Store::get($r['cart_id']);
		if (!$cart) {
			return $this->no_cart();
		}
		if (!$r['product_id'] && !$r['variation_id']) {
			return new WP_Error('agent_cart_bad_request', __('product_id or variation_id is required.', 'skillaria-agent-cart'), ['status' => 400]);
		}
		$cart = Agent_Cart_Store::add_item($cart, (int) $r['product_id'], (int) $r['variation_id'], (int) $r['quantity'], (bool) $r['set']);
		return is_wp_error($cart) ? $cart : rest_ensure_response(Agent_Cart_Store::present($cart));
	}

	private function no_cart(): WP_Error {
		return new WP_Error('agent_cart_no_cart', __('Cart not found or expired.', 'skillaria-agent-cart'), ['status' => 404]);
	}
}
