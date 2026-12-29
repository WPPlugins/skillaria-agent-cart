<?php
/**
 * MCP-сервер (Streamable HTTP, без состояния): POST /wp-json/agent-cart/v1/mcp
 * JSON-RPC 2.0, ответы — application/json (без SSE). Сессии не используются.
 */

defined('ABSPATH') || exit;

class Agent_Cart_MCP {

	const PROTOCOL_VERSIONS = ['2025-06-18', '2025-03-26', '2024-11-05'];

	public function register_routes(): void {
		register_rest_route(Agent_Cart_REST::NS, '/mcp', [
			[
				'methods'             => 'POST',
				'callback'            => [$this, 'handle'],
				'permission_callback' => [new Agent_Cart_REST(), 'permission'],
			],
			[
				// Сервер без состояния: SSE-поток и завершение сессии не поддерживаются.
				'methods'             => 'GET, DELETE',
				'callback'            => fn() => new WP_REST_Response(null, 405),
				'permission_callback' => '__return_true',
			],
		]);
	}

	public function handle(WP_REST_Request $r): WP_REST_Response {
		$msg = json_decode($r->get_body(), true);
		if (!is_array($msg) || ($msg['jsonrpc'] ?? '') !== '2.0' || isset($msg[0])) {
			return $this->error(null, -32600, 'Invalid Request');
		}
		$id     = $msg['id'] ?? null;
		$method = (string) ($msg['method'] ?? '');
		// Уведомления и ответы клиента: подтверждаем без тела.
		if (!array_key_exists('id', $msg) || $method === '') {
			return new WP_REST_Response(null, 202);
		}
		$params = is_array($msg['params'] ?? null) ? $msg['params'] : [];

		switch ($method) {
			case 'initialize':
				$want = (string) ($params['protocolVersion'] ?? '');
				return $this->result($id, [
					'protocolVersion' => in_array($want, self::PROTOCOL_VERSIONS, true) ? $want : self::PROTOCOL_VERSIONS[0],
					'capabilities'    => ['tools' => ['listChanged' => false]],
					'serverInfo'      => ['name' => 'agent-cart', 'title' => get_bloginfo('name'), 'version' => AGENT_CART_VERSION],
					'instructions'    => sprintf(
						/* translators: %s: shop name */
						__('Shopping assistant for the store "%s". Search products, inspect variations, build a cart and give the shopper the checkout link. You never handle payment: the shopper reviews and pays on the store website.', 'skillaria-agent-cart'),
						get_bloginfo('name')
					),
				]);
			case 'ping':
				return $this->result($id, new stdClass());
			case 'tools/list':
				return $this->result($id, ['tools' => array_values($this->tools())]);
			case 'tools/call':
				return $this->call($id, (string) ($params['name'] ?? ''), is_array($params['arguments'] ?? null) ? $params['arguments'] : []);
			default:
				return $this->error($id, -32601, 'Method not found');
		}
	}

	private function tools(): array {
		$cart_id = ['type' => 'string', 'description' => 'Cart id returned by create_cart'];
		/**
		 * Список инструментов MCP. Добавьте свой инструмент (name, description, inputSchema)
		 * и обработайте его вызов в фильтре agent_cart_mcp_call.
		 */
		return apply_filters('agent_cart_mcp_tools', [
			[
				'name'        => 'search_products',
				'description' => 'Search the store catalog. Returns products with price, stock and whether they have variations.',
				'inputSchema' => ['type' => 'object', 'properties' => [
					'query'    => ['type' => 'string', 'description' => 'Search words; empty = newest products'],
					'category' => ['type' => 'string', 'description' => 'Category slug or name'],
					'limit'    => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 10],
					'page'     => ['type' => 'integer', 'minimum' => 1, 'default' => 1],
				]],
				'annotations' => ['readOnlyHint' => true],
			],
			[
				'name'        => 'get_product',
				'description' => 'Full product details: description, attributes and variations (variation_id per size/color etc.).',
				'inputSchema' => ['type' => 'object', 'properties' => ['product_id' => ['type' => 'integer']], 'required' => ['product_id']],
				'annotations' => ['readOnlyHint' => true],
			],
			[
				'name'        => 'create_cart',
				'description' => 'Create an empty cart. Keep the returned cart_id for the next calls.',
				'inputSchema' => ['type' => 'object', 'properties' => new stdClass()],
			],
			[
				'name'        => 'add_to_cart',
				'description' => 'Add a product to the cart (quantity is added). For variable products pass variation_id. With set=true quantity replaces the current one; set=true and quantity=0 removes the line.',
				'inputSchema' => ['type' => 'object', 'properties' => [
					'cart_id'      => $cart_id,
					'product_id'   => ['type' => 'integer'],
					'variation_id' => ['type' => 'integer'],
					'quantity'     => ['type' => 'integer', 'minimum' => 0, 'maximum' => Agent_Cart_Store::MAX_QTY, 'default' => 1],
					'set'          => ['type' => 'boolean', 'default' => false],
				], 'required' => ['cart_id']],
			],
			[
				'name'        => 'get_cart',
				'description' => 'Current cart contents with up-to-date prices, subtotal and checkout_url for the shopper.',
				'inputSchema' => ['type' => 'object', 'properties' => ['cart_id' => $cart_id], 'required' => ['cart_id']],
				'annotations' => ['readOnlyHint' => true],
			],
		]);
	}

	private function call($id, string $name, array $a): WP_REST_Response {
		/**
		 * Выполнение инструмента. Верните массив (результат) или WP_Error, чтобы обработать
		 * свой инструмент или переопределить встроенный; null — встроенная обработка.
		 */
		$out = apply_filters('agent_cart_mcp_call', null, $name, $a);
		$out ??= match ($name) {
			'search_products' => Agent_Cart_Catalog::search(
				sanitize_text_field((string) ($a['query'] ?? '')),
				sanitize_text_field((string) ($a['category'] ?? '')),
				(int) ($a['limit'] ?? 10),
				(int) ($a['page'] ?? 1)
			),
			'get_product'     => $this->get_product((int) ($a['product_id'] ?? 0)),
			'create_cart'     => Agent_Cart_Store::present(Agent_Cart_Store::create()),
			'add_to_cart'     => $this->add_to_cart($a),
			'get_cart'        => $this->with_cart((string) ($a['cart_id'] ?? ''), fn($c) => Agent_Cart_Store::present($c)),
			default           => null,
		};
		if ($out === null) {
			return $this->error($id, -32602, 'Unknown tool: ' . $name);
		}
		if (is_wp_error($out)) {
			return $this->result($id, ['content' => [['type' => 'text', 'text' => $out->get_error_message()]], 'isError' => true]);
		}
		return $this->result($id, [
			'content'           => [['type' => 'text', 'text' => wp_json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]],
			'structuredContent' => $out,
		]);
	}

	private function get_product(int $pid) {
		$p = wc_get_product($pid);
		if (!$p || !Agent_Cart_Catalog::is_public($p)) {
			return new WP_Error('agent_cart_no_product', __('Product not found.', 'skillaria-agent-cart'));
		}
		return Agent_Cart_Catalog::details($p);
	}

	private function add_to_cart(array $a) {
		return $this->with_cart((string) ($a['cart_id'] ?? ''), function ($cart) use ($a) {
			$pid = max(0, (int) ($a['product_id'] ?? 0));
			$vid = max(0, (int) ($a['variation_id'] ?? 0));
			if (!$pid && !$vid) {
				return new WP_Error('agent_cart_bad_request', __('product_id or variation_id is required.', 'skillaria-agent-cart'));
			}
			$qty  = max(0, min(Agent_Cart_Store::MAX_QTY, (int) ($a['quantity'] ?? 1)));
			$cart = Agent_Cart_Store::add_item($cart, $pid, $vid, $qty, !empty($a['set']));
			return is_wp_error($cart) ? $cart : Agent_Cart_Store::present($cart);
		});
	}

	private function with_cart(string $cart_id, callable $fn) {
		$cart = Agent_Cart_Store::get($cart_id);
		return $cart ? $fn($cart) : new WP_Error('agent_cart_no_cart', __('Cart not found or expired.', 'skillaria-agent-cart'));
	}

	private function result($id, $result): WP_REST_Response {
		return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => $id, 'result' => $result], 200);
	}

	private function error($id, int $code, string $message): WP_REST_Response {
		return new WP_REST_Response(['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]], 200);
	}
}
