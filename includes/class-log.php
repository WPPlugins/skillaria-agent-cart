<?php
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- собственная таблица журнала, кэш не нужен.
/**
 * Журнал обращений агентов и событий воронки (своя таблица, хранение — RETENTION_DAYS).
 * События воронки: cart_created → cart_opened → order_created → order_paid.
 */

defined('ABSPATH') || exit;

class Agent_Cart_Log {

	const DB_VERSION     = '1';
	const RETENTION_DAYS = 90;
	const FUNNEL         = ['cart_created', 'cart_opened', 'order_created', 'order_paid'];

	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'agent_cart_log';
	}

	public static function init(): void {
		if (get_option('agent_cart_db_version') !== self::DB_VERSION) {
			self::install();
		}
		add_filter('rest_post_dispatch', [self::class, 'log_rest'], 10, 3);
		// «Собрана» = в корзину добавлен первый товар (пустые корзины в воронку не попадают).
		add_action('agent_cart_built', fn($cart) => self::add('cart_created', 'agent', $cart['id']));
		add_action('agent_cart_opened', fn($cart) => self::add('cart_opened', 'web', $cart['id']));
		add_action('agent_cart_order_created', fn($order, $id) => self::add('order_created', 'web', $id, 200, ['order_id' => $order->get_id(), 'total' => $order->get_total()]), 10, 2);
		add_action('agent_cart_order_paid', fn($order, $id) => self::add('order_paid', 'web', $id, 200, ['order_id' => $order->get_id(), 'total' => $order->get_total()]), 10, 2);
		add_action('agent_cart_cleanup', [self::class, 'cleanup']);
		if (!wp_next_scheduled('agent_cart_cleanup')) {
			wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', 'agent_cart_cleanup');
		}
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		dbDelta('CREATE TABLE ' . self::table() . " (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			event varchar(32) NOT NULL,
			channel varchar(8) NOT NULL,
			cart_id varchar(32) NOT NULL DEFAULT '',
			status smallint(5) unsigned NOT NULL DEFAULT 200,
			client varchar(190) NOT NULL DEFAULT '',
			ip_hash char(16) NOT NULL DEFAULT '',
			details text NULL,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY event_cart (event, cart_id)
		) $charset;");
		update_option('agent_cart_db_version', self::DB_VERSION);
	}

	public static function add(string $event, string $channel, string $cart_id = '', int $status = 200, array $details = []): void {
		if (!Agent_Cart_Settings::get('log_enabled') && !in_array($event, self::FUNNEL, true)) {
			return;
		}
		global $wpdb;
		$ip = isset($_SERVER['REMOTE_ADDR']) ? sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR'])) : '';
		$ua = isset($_SERVER['HTTP_USER_AGENT']) ? sanitize_text_field(wp_unslash($_SERVER['HTTP_USER_AGENT'])) : '';
		$wpdb->insert(self::table(), [
			'created_at' => current_time('mysql', true),
			'event'      => substr($event, 0, 32),
			'channel'    => $channel,
			'cart_id'    => substr($cart_id, 0, 32),
			'status'     => $status,
			'client'     => substr($ua, 0, 190),
			// IP не храним в открытом виде.
			'ip_hash'    => $ip ? substr(hash_hmac('sha256', $ip, wp_salt('nonce')), 0, 16) : '',
			'details'    => $details ? wp_json_encode($details, JSON_UNESCAPED_UNICODE) : null,
		]);
	}

	/** Пишет в журнал каждый запрос к agent-cart/v1. */
	public static function log_rest($response, $server, WP_REST_Request $request) {
		$route = $request->get_route();
		if (!str_starts_with($route, '/agent-cart/v1/') || $request->get_method() !== 'POST' && $request->get_method() !== 'GET') {
			return $response;
		}
		$status = $response instanceof WP_HTTP_Response ? $response->get_status() : 200;
		$data   = $response instanceof WP_HTTP_Response ? $response->get_data() : [];
		$cart   = is_array($data) ? (string) ($data['cart_id'] ?? '') : '';

		if ($route === '/agent-cart/v1/mcp') {
			$msg    = json_decode($request->get_body(), true);
			$method = is_array($msg) ? (string) ($msg['method'] ?? '') : '';
			if ($method === '' || str_starts_with($method, 'notifications/')) {
				return $response;
			}
			$event   = $method;
			$details = [];
			if ($method === 'tools/call') {
				$event = (string) ($msg['params']['name'] ?? 'tools/call');
				$args  = $msg['params']['arguments'] ?? [];
				$res   = is_array($data) ? ($data['result'] ?? []) : [];
				$cart  = (string) ($res['structuredContent']['cart_id'] ?? ($args['cart_id'] ?? ''));
				if (!empty($res['isError'])) {
					$status = 400;
				}
				$details = array_intersect_key(is_array($args) ? $args : [], array_flip(['query', 'category', 'product_id', 'variation_id', 'quantity']));
			} elseif ($method === 'initialize') {
				$details = ['client' => $msg['params']['clientInfo'] ?? null];
			}
			self::add($event, 'mcp', $cart, $status, $details);
			return $response;
		}

		$event = match (true) {
			$route === '/agent-cart/v1/products'                     => 'search_products',
			(bool) preg_match('#^/agent-cart/v1/products/\d+$#', $route) => 'get_product',
			$route === '/agent-cart/v1/carts'                        => 'create_cart',
			str_ends_with($route, '/items')                          => 'add_to_cart',
			default                                                  => 'get_cart',
		};
		$cart = $cart ?: (string) ($request['cart_id'] ?? '');
		$details = array_intersect_key($request->get_params(), array_flip(['q', 'category', 'id', 'product_id', 'variation_id', 'quantity']));
		self::add($event, 'rest', $cart, $status, $details);
		return $response;
	}

	/** @return array<string,int> event => число уникальных корзин за $days дней */
	public static function funnel(int $days): array {
		global $wpdb;
		$since = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
		$rows  = $wpdb->get_results($wpdb->prepare(
			"SELECT event, COUNT(DISTINCT cart_id) n FROM %i WHERE created_at >= %s AND cart_id <> '' AND event IN (%s, %s, %s, %s) GROUP BY event",
			self::table(), $since, self::FUNNEL[0], self::FUNNEL[1], self::FUNNEL[2], self::FUNNEL[3]
		), OBJECT_K);
		$out = [];
		foreach (self::FUNNEL as $e) {
			$out[$e] = isset($rows[$e]) ? (int) $rows[$e]->n : 0;
		}
		return $out;
	}

	public static function revenue(int $days): float {
		global $wpdb;
		$since = gmdate('Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS);
		$rows  = $wpdb->get_col($wpdb->prepare("SELECT details FROM %i WHERE event = 'order_paid' AND created_at >= %s", self::table(), $since));
		return array_sum(array_map(fn($d) => (float) (json_decode((string) $d, true)['total'] ?? 0), $rows));
	}

	public static function recent(int $limit = 100, int $offset = 0): array {
		global $wpdb;
		return $wpdb->get_results($wpdb->prepare('SELECT * FROM %i ORDER BY id DESC LIMIT %d OFFSET %d', self::table(), $limit, $offset));
	}

	public static function count(): int {
		global $wpdb;
		return (int) $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i', self::table()));
	}

	public static function cleanup(): void {
		global $wpdb;
		$wpdb->query($wpdb->prepare('DELETE FROM %i WHERE created_at < %s', self::table(), gmdate('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS)));
	}
}
