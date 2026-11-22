<?php
/**
 * Products: the list of products sent to Solve.rs (to link them with the warehouse) and the
 * stock that Solve.rs sends back.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product list and stock.
 */
final class Solve_Rs_Fisk_Catalog {

	const ACTION_ALL = 'solve_rs_fisk_push_catalog';
	const ACTION_ONE = 'solve_rs_fisk_push_product';
	const BATCH      = 100;

	/**
	 * While Solve.rs writes stock, product saves are not sent back.
	 *
	 * @var bool
	 */
	private static $applying = false;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::ACTION_ALL, array( __CLASS__, 'push_page' ), 10, 1 );
		add_action( self::ACTION_ONE, array( __CLASS__, 'push_product' ), 10, 1 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'on_product_saved' ), 20, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_saved' ), 20, 1 );
	}

	/**
	 * Product ID as Solve.rs knows it: "p:<product>" or "v:<product>:<variation>" (the same `ref`
	 * that order lines carry).
	 *
	 * @param int $product_id   Product ID.
	 * @param int $variation_id Variation ID or 0.
	 * @return string|null
	 */
	public static function ref( $product_id, $variation_id ) {
		if ( $product_id <= 0 ) {
			return null;
		}
		return $variation_id > 0 ? 'v:' . $product_id . ':' . $variation_id : 'p:' . $product_id;
	}

	/**
	 * Starts sending all products (in the background, page by page).
	 */
	public static function queue_all() {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION_ALL, array( 'page' => 1 ), Solve_Rs_Fisk_Orders::GROUP );
			return;
		}
		self::push_page( 1 );
	}

	/**
	 * A product was saved in the admin: send it (and its variations) again.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function on_product_saved( $product_id ) {
		if ( self::$applying || ! Solve_Rs_Fisk_Settings::is_configured() || (int) Solve_Rs_Fisk_Settings::get( 'connected_at' ) <= 0 ) {
			return;
		}
		$args = array( 'product_id' => (int) $product_id );
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			if ( ! as_has_scheduled_action( self::ACTION_ONE, $args, Solve_Rs_Fisk_Orders::GROUP ) ) {
				as_enqueue_async_action( self::ACTION_ONE, $args, Solve_Rs_Fisk_Orders::GROUP );
			}
			return;
		}
		self::push_product( (int) $product_id );
	}

	/**
	 * Sends one page of products and schedules the next one.
	 *
	 * @param int $page Page number.
	 */
	public static function push_page( $page = 1 ) {
		$page     = max( 1, (int) $page );
		$products = wc_get_products(
			array(
				'status'  => array( 'publish', 'private' ),
				'type'    => array( 'simple', 'variable' ),
				'limit'   => self::BATCH,
				'page'    => $page,
				'orderby' => 'ID',
				'order'   => 'ASC',
			)
		);
		$items = array();
		foreach ( $products as $product ) {
			$items = array_merge( $items, self::items_for( $product ) );
		}
		if ( $items ) {
			foreach ( array_chunk( $items, 500 ) as $chunk ) {
				$result = Solve_Rs_Fisk_Api::request( 'PUT', '/api/v1/products', array( 'items' => $chunk ), 30 );
				if ( ! $result['ok'] ) {
					Solve_Rs_Fisk_Settings::update( array( 'last_error' => $result['error'] ) );
					return;
				}
			}
		}
		if ( count( $products ) === self::BATCH && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::ACTION_ALL, array( 'page' => $page + 1 ), Solve_Rs_Fisk_Orders::GROUP );
		}
	}

	/**
	 * Sends one product.
	 *
	 * @param int $product_id Product ID.
	 */
	public static function push_product( $product_id ) {
		$product = wc_get_product( (int) $product_id );
		if ( ! $product ) {
			return;
		}
		if ( $product->get_parent_id() ) {
			$product = wc_get_product( $product->get_parent_id() );
		}
		$items = $product ? self::items_for( $product ) : array();
		if ( $items ) {
			Solve_Rs_Fisk_Api::request( 'PUT', '/api/v1/products', array( 'items' => array_slice( $items, 0, 500 ) ), 30 );
		}
	}

	/**
	 * Product (or each of its variations) in the Solve.rs format.
	 *
	 * @param WC_Product $product Product.
	 * @return array[]
	 */
	public static function items_for( $product ) {
		if ( ! $product instanceof WC_Product || in_array( $product->get_status(), array( 'trash', 'auto-draft' ), true ) ) {
			return array();
		}
		$name = wp_strip_all_tags( $product->get_name() );
		if ( $product->is_type( 'variable' ) ) {
			$items = array();
			foreach ( $product->get_children() as $child_id ) {
				$variation = wc_get_product( $child_id );
				if ( ! $variation instanceof WC_Product_Variation ) {
					continue;
				}
				$items[] = array(
					'id'      => self::ref( $product->get_id(), $variation->get_id() ),
					'sku'     => $variation->get_sku() ? substr( (string) $variation->get_sku(), 0, 80 ) : null,
					'name'    => self::cut( $name, 300 ),
					'variant' => self::cut( wc_get_formatted_variation( $variation, true, false, false ), 200 ),
					'price'   => '' !== $variation->get_price() ? (float) $variation->get_price() : null,
					'stock'   => $variation->managing_stock() ? (float) $variation->get_stock_quantity() : null,
				);
			}
			return $items;
		}
		return array(
			array(
				'id'      => self::ref( $product->get_id(), 0 ),
				'sku'     => $product->get_sku() ? substr( (string) $product->get_sku(), 0, 80 ) : null,
				'name'    => self::cut( $name, 300 ),
				'variant' => null,
				'price'   => '' !== $product->get_price() ? (float) $product->get_price() : null,
				'stock'   => $product->managing_stock() ? (float) $product->get_stock_quantity() : null,
			),
		);
	}

	/**
	 * Stock from Solve.rs (`stock.changed`): Solve.rs is the main stock when this is turned on.
	 *
	 * @param array $items Items `{ id?, sku, quantity }`.
	 * @return int Updated products.
	 */
	public static function apply_stock( array $items ) {
		$updated        = 0;
		self::$applying = true;
		foreach ( array_slice( $items, 0, 500 ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['quantity'] ) || ! is_numeric( $item['quantity'] ) ) {
				continue;
			}
			$product = self::find( isset( $item['id'] ) ? (string) $item['id'] : '', isset( $item['sku'] ) ? (string) $item['sku'] : '' );
			if ( ! $product ) {
				continue;
			}
			$qty = wc_stock_amount( $item['quantity'] );
			if ( ! $product->managing_stock() ) {
				$product->set_manage_stock( true );
				$product->save();
			}
			if ( (float) $product->get_stock_quantity() !== (float) $qty ) {
				wc_update_product_stock( $product, $qty, 'set' );
			}
			++$updated;
		}
		self::$applying = false;
		return $updated;
	}

	/**
	 * Product by Solve.rs ID ("p:12", "v:12:34") or by SKU.
	 *
	 * @param string $id  ID as sent in the product list.
	 * @param string $sku SKU.
	 * @return WC_Product|null
	 */
	private static function find( $id, $sku ) {
		if ( preg_match( '/^v:\d+:(\d+)$/', $id, $m ) || preg_match( '/^p:(\d+)$/', $id, $m ) ) {
			$product = wc_get_product( (int) $m[1] );
			if ( $product ) {
				return $product;
			}
		}
		if ( '' !== $sku ) {
			$found = wc_get_product_id_by_sku( $sku );
			if ( $found ) {
				return wc_get_product( $found );
			}
		}
		return null;
	}

	/**
	 * Cuts a string to a number of characters.
	 *
	 * @param string $text Text.
	 * @param int    $max  Characters.
	 * @return string
	 */
	private static function cut( $text, $max ) {
		$text = (string) $text;
		return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $max ) : substr( $text, 0, $max );
	}
}
