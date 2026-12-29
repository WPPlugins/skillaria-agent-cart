<?php
/**
 * Админка: WooCommerce → Agent Cart (настройки, воронка, журнал).
 */

defined('ABSPATH') || exit;

class Agent_Cart_Settings {

	const OPTION = 'agent_cart_settings';

	public static function defaults(): array {
		return ['enabled' => 1, 'rate_limit' => 60, 'log_enabled' => 1];
	}

	public static function get(string $key) {
		$o = wp_parse_args((array) get_option(self::OPTION, []), self::defaults());
		return $o[$key] ?? null;
	}

	public static function init(): void {
		add_filter('agent_cart_enabled', fn($v) => $v && (bool) self::get('enabled'));
		add_filter('agent_cart_rate_limit', fn() => (int) self::get('rate_limit'));
		if (is_admin()) {
			add_action('admin_menu', [self::class, 'menu'], 60);
			add_action('admin_init', [self::class, 'register']);
		}
	}

	public static function menu(): void {
		add_submenu_page('woocommerce', __('Agent Cart', 'skillaria-agent-cart'), __('Agent Cart', 'skillaria-agent-cart'), 'manage_woocommerce', 'agent-cart', [self::class, 'render']);
	}

	public static function register(): void {
		register_setting('agent_cart', self::OPTION, [
			'type'              => 'array',
			'sanitize_callback' => function ($in) {
				$in = (array) $in;
				return [
					'enabled'     => empty($in['enabled']) ? 0 : 1,
					'rate_limit'  => max(1, min(10000, (int) ($in['rate_limit'] ?? 60))),
					'log_enabled' => empty($in['log_enabled']) ? 0 : 1,
				];
			},
		]);
	}

	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- GET-параметры только для навигации по вкладкам и страницам (чтение).
	public static function render(): void {
		if (!current_user_can('manage_woocommerce')) {
			return;
		}
		$tab  = isset($_GET['tab']) ? sanitize_key($_GET['tab']) : 'overview';
		$base = admin_url('admin.php?page=agent-cart');
		$tabs = [
			'overview' => __('Overview', 'skillaria-agent-cart'),
			'log'      => __('Agent requests', 'skillaria-agent-cart'),
			'settings' => __('Settings', 'skillaria-agent-cart'),
		];
		echo '<div class="wrap"><h1>' . esc_html__('Agent Cart', 'skillaria-agent-cart') . '</h1><nav class="nav-tab-wrapper">';
		foreach ($tabs as $k => $label) {
			printf('<a href="%s" class="nav-tab%s">%s</a>', esc_url(add_query_arg('tab', $k, $base)), $tab === $k ? ' nav-tab-active' : '', esc_html($label));
		}
		echo '</nav>';
		match ($tab) {
			'log'      => self::render_log(),
			'settings' => self::render_settings(),
			default    => self::render_overview(),
		};
		echo '</div>';
	}

	private static function render_overview(): void {
		$days   = isset($_GET['days']) ? max(1, min(365, (int) $_GET['days'])) : 30;
		$f      = Agent_Cart_Log::funnel($days);
		$labels = [
			'cart_created'  => __('Carts built by agents', 'skillaria-agent-cart'),
			'cart_opened'   => __('Opened by shoppers', 'skillaria-agent-cart'),
			'order_created' => __('Orders placed', 'skillaria-agent-cart'),
			'order_paid'    => __('Orders paid', 'skillaria-agent-cart'),
		];
		$top = max(1, $f['cart_created']);

		if (!self::get('enabled')) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__('Agent access is disabled.', 'skillaria-agent-cart') . '</p></div>';
		}
		if (get_option('woocommerce_coming_soon') === 'yes') {
			printf(
				'<div class="notice notice-error inline"><p>%s <a href="%s">%s</a></p></div>',
				esc_html__('Your store is in "Coming soon" mode: shoppers who open a cart link from an AI assistant will see the coming soon page instead of their cart.', 'skillaria-agent-cart'),
				esc_url(admin_url('admin.php?page=wc-settings&tab=site-visibility')),
				esc_html__('Change site visibility', 'skillaria-agent-cart')
			);
		}
		echo '<p>';
		foreach ([7, 30, 90] as $d) {
			printf('<a class="button%s" href="%s">%s</a> ', $d === $days ? ' button-primary' : '', esc_url(add_query_arg(['tab' => 'overview', 'days' => $d], admin_url('admin.php?page=agent-cart'))), esc_html(sprintf(/* translators: %d: days */ _n('%d day', '%d days', $d, 'skillaria-agent-cart'), $d)));
		}
		echo '</p><h2>' . esc_html__('Funnel', 'skillaria-agent-cart') . '</h2><table class="widefat striped" style="max-width:640px"><tbody>';
		foreach ($labels as $k => $label) {
			$pct = round($f[$k] * 100 / $top);
			printf(
				'<tr><td>%s</td><td style="width:60px"><strong>%d</strong></td><td style="width:240px"><div style="background:#2271b1;height:12px;width:%d%%"></div></td><td style="width:50px">%d%%</td></tr>',
				esc_html($label), (int) $f[$k], (int) $pct, (int) $pct
			);
		}
		echo '</tbody></table><p>' . esc_html(sprintf(
			/* translators: %s: revenue amount */
			__('Paid revenue from agent carts: %s', 'skillaria-agent-cart'),
			html_entity_decode(wp_strip_all_tags(wc_price(Agent_Cart_Log::revenue($days))))
		)) . '</p>';

		$mcp = rest_url('agent-cart/v1/mcp');
		echo '<h2>' . esc_html__('Connect an agent', 'skillaria-agent-cart') . '</h2><table class="form-table"><tbody>';
		printf('<tr><th>%s</th><td><code>%s</code></td></tr>', esc_html__('MCP server URL', 'skillaria-agent-cart'), esc_html($mcp));
		printf('<tr><th>%s</th><td><a href="%2$s" target="_blank">%2$s</a></td></tr>', esc_html__('llms.txt', 'skillaria-agent-cart'), esc_url(home_url('/llms.txt')));
		printf('<tr><th>%s</th><td><code>%s</code></td></tr>', esc_html__('REST API', 'skillaria-agent-cart'), esc_html(rest_url('agent-cart/v1/')));
		echo '</tbody></table>';
	}

	private static function render_log(): void {
		$per   = 50;
		$paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
		$rows  = Agent_Cart_Log::recent($per, ($paged - 1) * $per);
		$total = Agent_Cart_Log::count();
		echo '<table class="widefat striped"><thead><tr>';
		foreach ([__('Time (UTC)', 'skillaria-agent-cart'), __('Event', 'skillaria-agent-cart'), __('Channel', 'skillaria-agent-cart'), __('Status', 'skillaria-agent-cart'), __('Cart', 'skillaria-agent-cart'), __('Details', 'skillaria-agent-cart'), __('Client', 'skillaria-agent-cart')] as $h) {
			echo '<th>' . esc_html($h) . '</th>';
		}
		echo '</tr></thead><tbody>';
		if (!$rows) {
			echo '<tr><td colspan="7">' . esc_html__('No agent requests yet.', 'skillaria-agent-cart') . '</td></tr>';
		}
		foreach ($rows as $r) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td><code>%s</code></td><td><code>%s</code></td><td>%s</td></tr>',
				esc_html($r->created_at), esc_html($r->event), esc_html($r->channel), (int) $r->status,
				esc_html($r->cart_id ? substr($r->cart_id, 0, 8) . '…' : ''), esc_html((string) $r->details), esc_html(mb_strimwidth($r->client, 0, 60, '…'))
			);
		}
		echo '</tbody></table>';
		$pages = (int) ceil($total / $per);
		if ($pages > 1) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(paginate_links([
				'base'    => add_query_arg('paged', '%#%'),
				'format'  => '',
				'current' => $paged,
				'total'   => $pages,
			])) . '</div></div>';
		}
	}

	private static function render_settings(): void {
		$o = wp_parse_args((array) get_option(self::OPTION, []), self::defaults());
		echo '<form method="post" action="options.php">';
		settings_fields('agent_cart');
		echo '<table class="form-table"><tbody>';
		printf(
			'<tr><th>%s</th><td><label><input type="checkbox" name="%s[enabled]" value="1"%s> %s</label></td></tr>',
			esc_html__('Agent access', 'skillaria-agent-cart'), esc_attr(self::OPTION), checked($o['enabled'], 1, false),
			esc_html__('Allow AI agents to search products and build carts (MCP, REST, llms.txt)', 'skillaria-agent-cart')
		);
		printf(
			'<tr><th>%s</th><td><input type="number" min="1" max="10000" name="%s[rate_limit]" value="%d" class="small-text"> %s</td></tr>',
			esc_html__('Rate limit', 'skillaria-agent-cart'), esc_attr(self::OPTION), (int) $o['rate_limit'], esc_html__('requests per minute per IP', 'skillaria-agent-cart')
		);
		printf(
			'<tr><th>%s</th><td><label><input type="checkbox" name="%s[log_enabled]" value="1"%s> %s</label><p class="description">%s</p></td></tr>',
			esc_html__('Request log', 'skillaria-agent-cart'), esc_attr(self::OPTION), checked($o['log_enabled'], 1, false),
			esc_html__('Log every agent request', 'skillaria-agent-cart'),
			esc_html(sprintf(/* translators: %d: days */ __('Funnel events are always recorded. IPs are stored hashed. Records are kept for %d days.', 'skillaria-agent-cart'), Agent_Cart_Log::RETENTION_DAYS))
		);
		echo '</tbody></table>';
		submit_button();
		echo '</form>';
	}
}
