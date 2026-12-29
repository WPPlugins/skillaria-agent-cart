<?php
/**
 * Plugin Name: Skillaria Agent Cart for WooCommerce
 * Description: Lets AI agents search products and build a cart (MCP/REST); the shopper opens the ready cart by link and pays at the regular checkout.
 * Author: skillariatop
 * Author URI: https://profiles.wordpress.org/skillariatop/
 * Requires at least: 6.5
 * WC requires at least: 9.0
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Version: 0.1.0
 * Requires PHP: 8.0
 * Requires Plugins: woocommerce
 * Text Domain: skillaria-agent-cart
 */

defined('ABSPATH') || exit;

define('AGENT_CART_VERSION', '0.1.0');
define('AGENT_CART_DIR', __DIR__);

require_once AGENT_CART_DIR . '/includes/class-catalog.php';
require_once AGENT_CART_DIR . '/includes/class-cart-store.php';
require_once AGENT_CART_DIR . '/includes/class-rest.php';
require_once AGENT_CART_DIR . '/includes/class-mcp.php';
require_once AGENT_CART_DIR . '/includes/class-handoff.php';
require_once AGENT_CART_DIR . '/includes/class-discovery.php';
require_once AGENT_CART_DIR . '/includes/class-log.php';
require_once AGENT_CART_DIR . '/includes/class-settings.php';

add_action('plugins_loaded', function () {
	if (!class_exists('WooCommerce')) {
		return;
	}
	Agent_Cart_Settings::init();
	Agent_Cart_Log::init();
	Agent_Cart_Handoff::init();
	Agent_Cart_Discovery::init();
});

register_activation_hook(__FILE__, ['Agent_Cart_Log', 'install']);
register_deactivation_hook(__FILE__, function () {
	wp_clear_scheduled_hook('agent_cart_cleanup');
});

add_action('before_woocommerce_init', function () {
	if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
	}
});

add_action('rest_api_init', function () {
	if (class_exists('WooCommerce')) {
		(new Agent_Cart_REST())->register_routes();
		(new Agent_Cart_MCP())->register_routes();
	}
});
