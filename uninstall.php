<?php
/**
 * Удаление плагина: настройки, таблица журнала, корзины агентов (транзиенты), задача cron.
 * Метки на заказах (_agent_cart_id, _agent_cart_paid) остаются — это история заказов магазина.
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

global $wpdb;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- одноразовая очистка при удалении.

delete_option('agent_cart_settings');
delete_option('agent_cart_db_version');
delete_option('agent_cart_demo_seeded');
wp_clear_scheduled_hook('agent_cart_cleanup');

$wpdb->query($wpdb->prepare('DROP TABLE IF EXISTS %i', $wpdb->prefix . 'agent_cart_log'));
$wpdb->query(
	"DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_agent\\_cart\\_%' OR option_name LIKE '\\_transient\\_timeout\\_agent\\_cart\\_%'"
);
