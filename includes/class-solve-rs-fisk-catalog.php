<?php
/**
 * Products: the list of products sent to Solve.rs (to link them with the warehouse), stock that
 * Solve.rs sends back, and two-way changes of stock, price and SKU (1.0.2).
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Product list, stock, price and SKU.
 */
final class Solve_Rs_Fisk_Catalog {

	const ACTION_ALL = 'solve_rs_fisk_push_catalog';
	const ACTION_ONE = 'solve_rs_fisk_push_product';
	const BATCH      = 100;

	/**
	 * While Solve.rs writes stock, price or SKU, product saves are not sent back.
	 *
	 * @var bool
	 */
	private static $applying = false;

	/**
	 * While WooCommerce changes stock for an order (placed, paid, cancelled), product saves are not
	 * sent right away: the order goes to Solve.rs first and then its products are sent, so Solve.rs
	 * never sees the lower stock before it knows the order.
	 *
	 * @var bool
	 */
	private static $order_stock = false;

	/**
	 * Products (and their parents) not to send in this request: changed by Solve.rs or by an order.
	 *
	 * @var array<int, bool>
	 */
	private static $quiet = array();

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::ACTION_ALL, array( __CLASS__, 'push_page' ), 10, 2 );
		add_action( self::ACTION_ONE, array( __CLASS__, 'push_product' ), 10, 1 );
		add_action( 'woocommerce_new_product', array( __CLASS__, 'on_product_saved' ), 20, 1 );
		add_action( 'woocommerce_update_product', array( __CLASS__, 'on_product_saved' ), 20, 1 );
		add_action( 'woocommerce_new_product_variation', array( __CLASS__, 'on_product_saved' ), 20, 1 );
		add_action( 'woocommerce_update_product_variation', array( __CLASS__, 'on_product_saved' ), 20, 1 );
		add_filter( 'woocommerce_can_reduce_order_stock', array( __CLASS__, 'order_stock_start' ), 9999, 1 );
		add_filter( 'woocommerce_can_restore_order_stock', array( __CLASS__, 'order_stock_start' ), 9999, 1 );
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'order_stock_end' ), 10, 0 );
		add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'order_stock_end' ), 10, 0 );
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
	 * WooCommerce is about to change stock for an order.
	 *
	 * @param bool $can Whether the stock is changed.
	 * @return bool The same value.
	 */
	public static function order_stock_start( $can ) {
		if ( $can ) {
			self::$order_stock = true;
		}
		return $can;
	}

	/**
	 * WooCommerce finished changing stock for an order.
	 */
	public static function order_stock_end() {
		self::$order_stock = false;
	}

	/**
	 * Keeps a product (and its parent) from being sent in this request.
	 *
	 * @param WC_Product|int $product Product or its ID.
	 */
	private static function quiet( $product ) {
		$product = is_numeric( $product ) ? wc_get_product( (int) $product ) : $product;
		if ( ! $product instanceof WC_Product ) {
			return;
		}
		self::$quiet[ $product->get_id() ] = true;
		if ( $product->get_parent_id() ) {
			self::$quiet[ $product->get_parent_id() ] = true;
		}
	}

	/**
	 * Starts sending all products (in the background, page by page).
	 *
	 * @param string $sync_id Request ID from Solve.rs (“Sync” button), so Solve.rs knows when it is done.
	 */
	public static function queue_all( $sync_id = '' ) {
		$sync_id = substr( sanitize_text_field( (string) $sync_id ), 0, 100 );
		if ( '' === $sync_id ) {
			$sync_id = wp_generate_uuid4();
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				self::ACTION_ALL,
				array(
					'page' => 1,
					'sync' => $sync_id,
				),
				Solve_Rs_Fisk_Orders::GROUP
			);
			return;
		}
		self::push_page( 1, $sync_id );
	}

	/**
	 * A product was saved in the admin (or by another plugin): send it (and its variations) again.
	 *
	 * @param int $product_id Product or variation ID.
	 */
	public static function on_product_saved( $product_id ) {
		$product_id = (int) $product_id;
		if ( self::$applying || isset( self::$quiet[ $product_id ] ) || ! Solve_Rs_Fisk_Settings::is_configured() || (int) Solve_Rs_Fisk_Settings::get( 'connected_at' ) <= 0 ) {
			return;
		}
		if ( self::$order_stock ) {
			// The order is sent first; its products follow it (see Solve_Rs_Fisk_Orders::push()).
			self::quiet( $product_id );
			return;
		}
		$product = wc_get_product( $product_id );
		if ( $product && $product->get_parent_id() ) {
			if ( isset( self::$quiet[ $product->get_parent_id() ] ) ) {
				return;
			}
			$product_id = $product->get_parent_id();
		}
		self::schedule( $product_id );
	}

	/**
	 * Sends one product in the background (once, even when it is saved several times).
	 *
	 * @param int $product_id Product ID.
	 */
	private static function schedule( $product_id ) {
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
	 * After an order reached Solve.rs: send its products, so stock changed by the order (and any
	 * change made meanwhile) reaches Solve.rs too.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function queue_products_of( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$ids = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( $item instanceof WC_Order_Item_Product && $item->get_product_id() > 0 ) {
				$ids[ (int) $item->get_product_id() ] = true;
			}
		}
		foreach ( array_slice( array_keys( $ids ), 0, 50 ) as $id ) {
			self::schedule( $id );
		}
	}

	/**
	 * Request body for `PUT /api/v1/products`.
	 *
	 * @param array[]    $items Items.
	 * @param array|null $sync  Part of “send all products”: `{ id, page, last }`.
	 * @return array
	 */
	private static function body( array $items, $sync = null ) {
		$body = array(
			'items'              => $items,
			// Prices in WooCommerce include VAT unless taxes are on and prices are entered without them.
			'prices_include_tax' => ! wc_tax_enabled() || wc_prices_include_tax(),
		);
		if ( is_array( $sync ) ) {
			$body['sync'] = $sync;
		}
		return $body;
	}

	/**
	 * Sends one page of products and schedules the next one.
	 *
	 * @param int    $page    Page number.
	 * @param string $sync_id Request ID from Solve.rs (or empty).
	 */
	public static function push_page( $page = 1, $sync_id = '' ) {
		$page     = max( 1, (int) $page );
		$sync_id  = (string) $sync_id;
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
		$last  = count( $products ) < self::BATCH;
		$items = array();
		foreach ( $products as $product ) {
			$items = array_merge( $items, self::items_for( $product ) );
		}
		$chunks = $items ? array_chunk( $items, 500 ) : array( array() );
		foreach ( $chunks as $i => $chunk ) {
			$sync = array(
				'id'   => '' !== $sync_id ? $sync_id : null,
				'page' => ( $page - 1 ) * 10 + $i + 1,
				'last' => $last && count( $chunks ) - 1 === $i,
			);
			// An empty last page still tells Solve.rs that the whole list has arrived.
			if ( ! $chunk && ! $sync['last'] ) {
				break;
			}
			$result = Solve_Rs_Fisk_Api::request( 'PUT', '/api/v1/products', self::body( $chunk, $sync ), 30 );
			if ( ! $result['ok'] ) {
				Solve_Rs_Fisk_Settings::update( array( 'last_error' => $result['error'] ) );
				return;
			}
		}
		if ( ! $last && function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action(
				self::ACTION_ALL,
				array(
					'page' => $page + 1,
					'sync' => $sync_id,
				),
				Solve_Rs_Fisk_Orders::GROUP
			);
		}
		Solve_Rs_Fisk_Settings::update( array( 'catalog_sent_at' => time() ) );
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
			Solve_Rs_Fisk_Api::request( 'PUT', '/api/v1/products', self::body( array_slice( $items, 0, 500 ) ), 30 );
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
				$items[] = self::item( $variation, self::ref( $product->get_id(), $variation->get_id() ), $name, self::cut( wc_get_formatted_variation( $variation, true, false, false ), 200 ), $product );
			}
			return $items;
		}
		return array( self::item( $product, self::ref( $product->get_id(), 0 ), $name, null ) );
	}

	/**
	 * One product or variation. A variation without its own SKU or stock reports its parent's (the
	 * same SKU and stock for every size and color of a model).
	 *
	 * @param WC_Product      $product Product or variation.
	 * @param string          $id      Solve.rs ID.
	 * @param string          $name    Product name.
	 * @param string|null     $variant Variation attributes.
	 * @param WC_Product|null $parent  Parent of a variation (its SKU and stock are edited there).
	 * @return array
	 */
	private static function item( $product, $id, $name, $variant, $parent = null ) {
		$modified = $product->get_date_modified();
		$changed  = $parent ? $parent->get_date_modified() : null;
		if ( $changed && ( ! $modified || $changed->getTimestamp() > $modified->getTimestamp() ) ) {
			$modified = $changed;
		}
		return array(
			'id'            => $id,
			'sku'           => $product->get_sku() ? substr( (string) $product->get_sku(), 0, 80 ) : null,
			'name'          => self::cut( $name, 300 ),
			'variant'       => $variant,
			'price'         => '' !== $product->get_price() ? (float) $product->get_price() : null,
			'regular_price' => '' !== $product->get_regular_price() ? (float) $product->get_regular_price() : null,
			'stock'         => $product->managing_stock() ? (float) $product->get_stock_quantity() : null,
			'modified'      => $modified ? $modified->format( 'c' ) : null,
		);
	}

	/**
	 * Stock from Solve.rs (`stock.changed`).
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
			self::quiet( $product );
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
	 * Price and SKU changed in Solve.rs (`product.changed`): the regular price goes to the product
	 * or variation, the SKU to whoever owns it (a variation without its own SKU uses its parent's,
	 * so the parent gets it). Nothing is sent back to Solve.rs.
	 *
	 * @param array $items Items `{ id, sku?, regular_price? }`.
	 * @return array{updated: int, errors: string[]}
	 */
	public static function apply_product( array $items ) {
		$updated        = 0;
		$errors         = array();
		$parents        = array();
		self::$applying = true;
		foreach ( array_slice( $items, 0, 500 ) as $item ) {
			if ( ! is_array( $item ) || empty( $item['id'] ) ) {
				continue;
			}
			$product = self::find( (string) $item['id'], '' );
			if ( ! $product ) {
				continue;
			}
			self::quiet( $product );
			$changed = false;
			if ( isset( $item['regular_price'] ) && is_numeric( $item['regular_price'] ) ) {
				$price = wc_format_decimal( $item['regular_price'] );
				if ( (string) $product->get_regular_price() !== (string) $price ) {
					$product->set_regular_price( $price );
					$changed = true;
				}
			}
			$sku = isset( $item['sku'] ) && is_string( $item['sku'] ) ? substr( trim( $item['sku'] ), 0, 80 ) : '';
			if ( '' !== $sku && $sku !== $product->get_sku() ) {
				$owner = $product;
				if ( $product->get_parent_id() && '' === (string) $product->get_sku( 'edit' ) ) {
					$owner = isset( $parents[ $product->get_parent_id() ] ) ? $parents[ $product->get_parent_id() ] : wc_get_product( $product->get_parent_id() );
					if ( $owner instanceof WC_Product ) {
						$parents[ $owner->get_id() ] = $owner;
					}
				}
				if ( $owner instanceof WC_Product && $owner->get_sku( 'edit' ) !== $sku ) {
					try {
						$owner->set_sku( $sku );
						if ( $owner !== $product ) {
							$owner->save();
						} else {
							$changed = true;
						}
					} catch ( WC_Data_Exception $e ) {
						/* translators: 1: SKU, 2: error message. */
						$errors[] = sprintf( __( 'SKU %1$s: %2$s', 'solve-rs-fiskalizacija' ), $sku, $e->getMessage() );
					}
				}
			}
			if ( $changed ) {
				$product->save();
				++$updated;
			}
		}
		self::$applying = false;
		return array(
			'updated' => $updated,
			'errors'  => array_slice( $errors, 0, 5 ),
		);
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
