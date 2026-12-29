<?php
/**
 * Каталог: поиск и описание товаров в формате, удобном агенту.
 */

defined('ABSPATH') || exit;

class Agent_Cart_Catalog {

	public static function search(string $query, string $category = '', int $limit = 10, int $page = 1): array {
		$limit = max(1, min(50, $limit));
		$page  = max(1, $page);

		/**
		 * Подмена поиска (например, семантический поиск в Pro).
		 * Верните null — сработает стандартный поиск WooCommerce, или
		 * ['ids' => int[] товары этой страницы по порядку, 'total' => int всего найдено].
		 * Скрытые, неопубликованные и вариации из ids отбрасываются.
		 *
		 * @param null|array $result
		 */
		$custom = apply_filters('agent_cart_pre_search', null, $query, $category, $limit, $page);
		if (is_array($custom) && isset($custom['ids'])) {
			$products = [];
			foreach (array_slice(array_map('intval', (array) $custom['ids']), 0, $limit) as $id) {
				$p = wc_get_product($id);
				if ($p && self::is_public($p) && in_array($p->get_catalog_visibility(), ['visible', 'catalog'], true)) {
					$products[] = $p;
				}
			}
			$total = max(count($products), (int) ($custom['total'] ?? count($products)));
			return self::result($products, $total, $page, (int) ceil($total / $limit), $query);
		}

		$args = [
			'status'     => 'publish',
			'visibility' => 'catalog',
			'has_password' => false, // товары под паролем агентам не показываем
			'limit'      => $limit,
			'page'       => $page,
			'paginate'   => true,
			'orderby'    => 'relevance',
		];
		if ($query !== '') {
			$args['s'] = $query;
		} else {
			$args['orderby'] = 'date';
		}
		if ($category !== '') {
			$args['category'] = [sanitize_title($category)];
		}
		$res = wc_get_products($args);
		$products = array_values(array_filter($res->products, [self::class, 'is_public']));
		return self::result($products, (int) $res->total, $page, (int) $res->max_num_pages, $query);
	}

	/**
	 * Товар доступен агентам: опубликован, не скрыт из каталога, не вариация и не защищён паролем.
	 * Для вариаций проверяется родитель.
	 */
	public static function is_public(WC_Product $p): bool {
		if ($p->is_type('variation')) {
			return false;
		}
		return $p->get_status() === 'publish'
			&& $p->get_catalog_visibility() !== 'hidden'
			&& (string) get_post_field('post_password', $p->get_id()) === '';
	}

	private static function result(array $products, int $total, int $page, int $pages, string $query): array {
		/** Итоговая выдача поиска (для REST и MCP). */
		return apply_filters('agent_cart_search_results', [
			'total'    => $total,
			'page'     => $page,
			'pages'    => $pages,
			'products' => array_map([self::class, 'summary'], $products),
		], $query);
	}

	public static function summary(WC_Product $p): array {
		return [
			'id'                => $p->get_id(),
			'name'              => $p->get_name(),
			'type'              => $p->get_type(),
			'price'             => self::money($p->get_price()),
			'currency'          => get_woocommerce_currency(),
			'in_stock'          => $p->is_in_stock(),
			'short_description' => wp_strip_all_tags($p->get_short_description()),
			'categories'        => wp_list_pluck(wc_get_product_terms($p->get_id(), 'product_cat'), 'name'),
			'url'               => $p->get_permalink(),
			'has_variations'    => $p->is_type('variable'),
		];
	}

	public static function details(WC_Product $p): array {
		$data                = self::summary($p);
		$data['description'] = wp_strip_all_tags($p->get_description());
		$data['sku']         = $p->get_sku();
		$data['image']       = wp_get_attachment_url($p->get_image_id()) ?: null;
		$data['stock_quantity'] = $p->get_manage_stock() ? $p->get_stock_quantity() : null;
		$data['attributes']  = [];
		foreach ($p->get_attributes() as $attr) {
			$data['attributes'][] = [
				'name'      => wc_attribute_label($attr->get_name()),
				'options'   => $attr->is_taxonomy()
					? wc_get_product_terms($p->get_id(), $attr->get_name(), ['fields' => 'names'])
					: $attr->get_options(),
				'variation' => $attr->get_variation(),
			];
		}
		if ($p->is_type('variable')) {
			$data['variations'] = [];
			foreach ($p->get_children() as $vid) {
				$v = wc_get_product($vid);
				if (!$v || $v->get_status() !== 'publish') {
					continue;
				}
				$attrs = [];
				foreach ($v->get_variation_attributes(false) as $k => $val) {
					$attrs[wc_attribute_label($k, $p)] = $val;
				}
				$data['variations'][] = [
					'variation_id' => $vid,
					'attributes'   => $attrs,
					'price'        => self::money($v->get_price()),
					'in_stock'     => $v->is_in_stock(),
					'stock_quantity' => $v->get_manage_stock() ? $v->get_stock_quantity() : null,
				];
			}
		}
		return $data;
	}

	public static function money($v): ?string {
		return $v === '' || $v === null ? null : wc_format_decimal($v, wc_get_price_decimals());
	}
}
