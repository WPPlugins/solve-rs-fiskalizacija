<?php
/**
 * Sends orders to Solve.rs and keeps what Solve.rs answers on the order.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Orders: payload, sending in the background, receipt data on the order.
 */
final class Solve_Rs_Fisk_Orders {

	const ACTION = 'solve_rs_fisk_push_order';
	const GROUP  = 'solve-rs-fiskalizacija';

	/** Seconds to wait before each retry when Solve.rs is not reachable. */
	const BACKOFF = array( 60, 300, 1800, 7200, 21600, 43200 );

	/** Order meta keys (the same ones Solve.rs writes over the WooCommerce REST API). */
	const META_PFR          = '_solve_fiscal_pfr';
	const META_URL          = '_solve_fiscal_url';
	const META_ENV          = '_solve_fiscal_env';
	const META_ISSUED       = '_solve_fiscal_issued_at';
	const META_STATE        = '_solve_fiscal_state';
	const META_ERROR        = '_solve_fiscal_error';
	const META_REFUND_PFR   = '_solve_fiscal_refund_pfr';
	const META_REFUND_URL   = '_solve_fiscal_refund_url';
	const META_ADVANCE_PFR  = '_solve_fiscal_advance_pfr';
	const META_ADVANCE_URL  = '_solve_fiscal_advance_url';
	const META_PROFORMA     = '_solve_proforma_number';
	const META_PROFORMA_URL = '_solve_proforma_url';
	const META_SYNC_ERROR   = '_solve_sync_error';
	const META_SENT_AT      = '_solve_sent_at';
	const META_IPS_MODE     = '_solve_ips_mode';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_status_changed', array( __CLASS__, 'on_status_changed' ), 20, 1 );
		add_action( 'woocommerce_checkout_order_processed', array( __CLASS__, 'on_new_order' ), 20, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'on_new_order' ), 20, 1 );
		add_action( self::ACTION, array( __CLASS__, 'push' ), 10, 2 );
	}

	/**
	 * Order status changed (paid, shipped, completed, cancelled, refunded…).
	 *
	 * @param int $order_id Order ID.
	 */
	public static function on_status_changed( $order_id ) {
		self::queue( (int) $order_id );
	}

	/**
	 * New order from the checkout (classic or block).
	 *
	 * @param int|WC_Order $order Order or its ID.
	 */
	public static function on_new_order( $order ) {
		self::queue( is_object( $order ) ? (int) $order->get_id() : (int) $order );
	}

	/**
	 * Sends the order in the background (Action Scheduler), so the checkout and the admin stay fast.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function queue( $order_id ) {
		if ( $order_id <= 0 || ! Solve_Rs_Fisk_Settings::is_configured() ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			$args = array(
				'order_id' => $order_id,
				'attempt'  => 0,
			);
			if ( ! as_has_scheduled_action( self::ACTION, $args, self::GROUP ) ) {
				as_enqueue_async_action( self::ACTION, $args, self::GROUP );
			}
			return;
		}
		self::push( $order_id, 0 );
	}

	/**
	 * Whether this order goes to Solve.rs. Orders made before the shop was connected are left
	 * alone: they may already have a fiscal receipt from elsewhere.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function should_sync( $order ) {
		if ( ! $order instanceof WC_Order || $order instanceof WC_Order_Refund ) {
			return false;
		}
		if ( in_array( $order->get_status(), array( 'checkout-draft', 'auto-draft' ), true ) ) {
			return false;
		}
		$connected = (int) Solve_Rs_Fisk_Settings::get( 'connected_at' );
		$created   = $order->get_date_created();
		$is_new    = $connected > 0 && $created && $created->getTimestamp() >= $connected - 60;
		/**
		 * Whether an order is sent to Solve.rs.
		 *
		 * @param bool     $send  True for orders made after the shop was connected.
		 * @param WC_Order $order Order.
		 */
		return (bool) apply_filters( 'solve_rs_fisk_should_sync_order', $is_new, $order );
	}

	/**
	 * Sends the order and saves the answer. Called by Action Scheduler (and right away at the IPS
	 * checkout, so the pro forma invoice is ready for the thank-you page and the email).
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Retry number.
	 * @param int $timeout  Seconds to wait for Solve.rs.
	 * @return bool Whether Solve.rs accepted the order.
	 */
	public static function push( $order_id, $attempt = 0, $timeout = 20 ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order || ! self::should_sync( $order ) || ! Solve_Rs_Fisk_Settings::is_configured() ) {
			return false;
		}
		$result = Solve_Rs_Fisk_Api::request( 'POST', '/api/v1/orders', self::payload( $order ), (int) $timeout );
		if ( $result['ok'] && isset( $result['body']['order'] ) && is_array( $result['body']['order'] ) ) {
			$order->delete_meta_data( self::META_SYNC_ERROR );
			$order->update_meta_data( self::META_SENT_AT, time() );
			self::apply_view( $order, $result['body']['order'] );
			$order->save();
			// Now that Solve.rs knows the order, its products follow (stock changed by the order).
			Solve_Rs_Fisk_Catalog::queue_products_of( $order );
			return true;
		}
		$order->update_meta_data( self::META_SYNC_ERROR, $result['error'] );
		$order->save();
		$attempt = (int) $attempt;
		if ( Solve_Rs_Fisk_Api::is_temporary( $result ) && $attempt < count( self::BACKOFF ) && function_exists( 'as_schedule_single_action' ) ) {
			as_schedule_single_action(
				time() + self::BACKOFF[ $attempt ],
				self::ACTION,
				array(
					'order_id' => (int) $order_id,
					'attempt'  => $attempt + 1,
				),
				self::GROUP
			);
			return false;
		}
		$order->add_order_note(
			/* translators: %s: error message from Solve.rs. */
			sprintf( __( 'Solve.rs did not accept the order: %s', 'solve-rs-fiskalizacija' ), $result['error'] )
		);
		return false;
	}

	/**
	 * Saves the order state and receipts returned by Solve.rs (API answer or webhook).
	 *
	 * @param WC_Order $order Order.
	 * @param array    $view  `order` object from the API.
	 */
	public static function apply_view( $order, array $view ) {
		if ( isset( $view['state'] ) && is_string( $view['state'] ) ) {
			$order->update_meta_data( self::META_STATE, sanitize_key( $view['state'] ) );
		}
		if ( ! empty( $view['error'] ) && is_string( $view['error'] ) ) {
			$order->update_meta_data( self::META_ERROR, sanitize_text_field( $view['error'] ) );
		} elseif ( isset( $view['state'] ) && 'failed' !== $view['state'] ) {
			$order->delete_meta_data( self::META_ERROR );
		}
		if ( ! empty( $view['receipt'] ) && is_array( $view['receipt'] ) ) {
			self::save_receipt( $order, $view['receipt'] );
		}
		if ( ! empty( $view['refund'] ) && is_array( $view['refund'] ) ) {
			self::save_refund( $order, $view['refund'] );
		}
		if ( ! empty( $view['proforma'] ) && is_array( $view['proforma'] ) ) {
			self::save_proforma( $order, $view['proforma'] );
		}
	}

	/**
	 * Pro forma invoice with an IPS QR code for a bank transfer or an IPS payment (from the
	 * `proforma.created` event or from the answer to the order).
	 *
	 * @param WC_Order $order    Order.
	 * @param array    $proforma Pro forma (number, total, valid_until, url, emailed).
	 */
	public static function save_proforma( $order, array $proforma ) {
		$number = isset( $proforma['number'] ) ? sanitize_text_field( (string) $proforma['number'] ) : '';
		if ( '' === $number ) {
			return;
		}
		$order->update_meta_data( self::META_PROFORMA, $number );
		$order->update_meta_data( self::META_PROFORMA_URL, isset( $proforma['url'] ) ? esc_url_raw( (string) $proforma['url'] ) : '' );
		self::note_once(
			$order,
			'proforma:' . $number,
			/* translators: %s: pro forma invoice number. */
			sprintf( __( 'Pro forma invoice %s with an IPS QR code was made in Solve.rs. The fiscal receipt follows when the payment arrives.', 'solve-rs-fiskalizacija' ), $number )
		);
	}

	/**
	 * Fiscal receipt (Promet Prodaja) on the order, with a note the first time.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $receipt Receipt from Solve.rs.
	 */
	public static function save_receipt( $order, array $receipt ) {
		$pfr = isset( $receipt['pfr_number'] ) ? sanitize_text_field( (string) $receipt['pfr_number'] ) : '';
		if ( '' === $pfr || $order->get_meta( self::META_PFR ) === $pfr ) {
			return;
		}
		$url = isset( $receipt['verification_url'] ) ? esc_url_raw( (string) $receipt['verification_url'] ) : '';
		$env = ( isset( $receipt['environment'] ) && 'prod' === $receipt['environment'] ) ? 'prod' : 'demo';
		$order->update_meta_data( self::META_PFR, $pfr );
		$order->update_meta_data( self::META_URL, $url );
		$order->update_meta_data( self::META_ENV, $env );
		$order->update_meta_data( self::META_ISSUED, isset( $receipt['issued_at'] ) ? sanitize_text_field( (string) $receipt['issued_at'] ) : '' );
		$order->update_meta_data( self::META_STATE, 'issued' );
		$order->delete_meta_data( self::META_ERROR );
		self::note_once(
			$order,
			'receipt:' . $pfr,
			'demo' === $env
				/* translators: %s: fiscal receipt number (PFR). */
				? sprintf( __( 'Test fiscal receipt issued in Solve.rs (demo, not a real receipt): %s', 'solve-rs-fiskalizacija' ), $pfr )
				/* translators: %s: fiscal receipt number (PFR). */
				: sprintf( __( 'Fiscal receipt issued in Solve.rs: %s', 'solve-rs-fiskalizacija' ), $pfr )
		);
	}

	/**
	 * Adds an order note once per receipt. The receipt webhook usually arrives while the API call
	 * that caused it is still open, in another request that cannot see this request's cached
	 * order; a short-lived flag in the database keeps the note from being written twice.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   What the note is about (e.g. "receipt:<PFR>").
	 * @param string   $note  Note text.
	 */
	public static function note_once( $order, $key, $note ) {
		$flag = 'solve_rs_fisk_n_' . md5( $order->get_id() . '|' . $key );
		if ( get_transient( $flag ) ) {
			return;
		}
		set_transient( $flag, 1, WEEK_IN_SECONDS );
		$order->add_order_note( $note );
	}

	/**
	 * Refund receipt (Promet Refundacija) on the order.
	 *
	 * @param WC_Order $order  Order.
	 * @param array    $refund Refund receipt from Solve.rs.
	 */
	public static function save_refund( $order, array $refund ) {
		$pfr = isset( $refund['pfr_number'] ) ? sanitize_text_field( (string) $refund['pfr_number'] ) : '';
		if ( '' === $pfr || $order->get_meta( self::META_REFUND_PFR ) === $pfr ) {
			return;
		}
		$order->update_meta_data( self::META_REFUND_PFR, $pfr );
		$order->update_meta_data( self::META_REFUND_URL, isset( $refund['verification_url'] ) ? esc_url_raw( (string) $refund['verification_url'] ) : '' );
		$order->update_meta_data( self::META_STATE, 'refunded' );
		self::note_once(
			$order,
			'refund:' . $pfr,
			/* translators: %s: fiscal refund receipt number (PFR). */
			sprintf( __( 'Fiscal refund receipt issued in Solve.rs: %s', 'solve-rs-fiskalizacija' ), $pfr )
		);
	}

	/**
	 * Solve.rs stage of the order. Cash on delivery is set to "processing" right away although
	 * nothing is paid yet, so it is still a new order; bank transfer waits in "on-hold".
	 *
	 * @param WC_Order $order Order.
	 * @return string pending|paid|shipped|completed|cancelled|refunded
	 */
	public static function stage( $order ) {
		$status = strtolower( (string) $order->get_status() );
		$stage  = 'pending';
		if ( 'processing' === $status ) {
			$stage = 'cod' === $order->get_payment_method() ? 'pending' : 'paid';
		} elseif ( in_array( $status, array( 'shipped', 'dispatched', 'poslato', 'poslata', 'sent' ), true ) ) {
			$stage = 'shipped';
		} elseif ( in_array( $status, array( 'completed', 'delivered', 'isporuceno', 'isporučeno' ), true ) ) {
			$stage = 'completed';
		} elseif ( 'failed' === $status ) {
			// 1.0.4: a failed payment is not a cancelled order (the buyer can pay again).
			$stage = 'payment_failed';
		} elseif ( in_array( $status, array( 'cancelled', 'trash' ), true ) ) {
			$stage = 'cancelled';
		} elseif ( 'refunded' === $status ) {
			$stage = 'refunded';
		}
		/**
		 * Solve.rs stage for an order (for custom order statuses).
		 *
		 * @param string   $stage pending|paid|shipped|completed|cancelled|refunded.
		 * @param WC_Order $order Order.
		 */
		$stage = (string) apply_filters( 'solve_rs_fisk_order_stage', $stage, $order );
		return in_array( $stage, array( 'pending', 'paid', 'shipped', 'completed', 'cancelled', 'refunded', 'payment_failed' ), true ) ? $stage : 'pending';
	}

	/**
	 * Buyer type chosen at checkout (1.0.4): individual or business.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null individual, business or null when not chosen.
	 */
	public static function customer_type( $order ) {
		$type = (string) $order->get_meta( Solve_Rs_Fisk_Checkout::META_TYPE );
		if ( '' === $type ) {
			$type = (string) $order->get_meta( '_wc_other/' . Solve_Rs_Fisk_Checkout::BLOCK_TYPE_FIELD );
		}
		return in_array( $type, array( 'individual', 'business' ), true ) ? $type : null;
	}

	/**
	 * Company registration number (MB): our field, then fields of other plugins.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null Eight digits or null.
	 */
	public static function mb( $order ) {
		$candidates = array(
			$order->get_meta( Solve_Rs_Fisk_Checkout::META_MB ),
			$order->get_meta( '_wc_other/' . Solve_Rs_Fisk_Checkout::BLOCK_MB_FIELD ),
		);
		foreach ( $order->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( isset( $data['key'] ) && preg_match( '/(^|_)(mb|maticni_broj|maticni|company_id|registration_number|billing_mb)$/i', (string) $data['key'] ) ) {
				$candidates[] = $data['value'];
			}
		}
		foreach ( $candidates as $value ) {
			$digits = preg_replace( '/\D/', '', is_scalar( $value ) ? (string) $value : '' );
			if ( 8 === strlen( $digits ) ) {
				return $digits;
			}
		}
		return null;
	}

	/**
	 * Company tax number (PIB) of the buyer: our checkout field, then fields of other plugins.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null Nine digits or null.
	 */
	public static function pib( $order ) {
		$candidates = array(
			$order->get_meta( Solve_Rs_Fisk_Checkout::META_PIB ),
			$order->get_meta( '_wc_other/' . Solve_Rs_Fisk_Checkout::BLOCK_FIELD ),
		);
		foreach ( $order->get_meta_data() as $meta ) {
			$data = $meta->get_data();
			if ( isset( $data['key'] ) && preg_match( '/(^|_)(pib|vat|vat_number|vat_id|tax_id|billing_pib|billing_vat|company_pib)$/i', (string) $data['key'] ) ) {
				$candidates[] = $data['value'];
			}
		}
		foreach ( $candidates as $value ) {
			$digits = preg_replace( '/\D/', '', is_scalar( $value ) ? (string) $value : '' );
			if ( 9 === strlen( $digits ) ) {
				return $digits;
			}
		}
		return null;
	}

	/**
	 * Order in the Solve.rs format (`POST /api/v1/orders`). Prices include tax: paid per line =
	 * total + total tax, price before discount = subtotal + subtotal tax.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function payload( $order ) {
		$items = array();
		foreach ( $order->get_items( 'line_item' ) as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$qty = (float) $item->get_quantity();
			if ( $qty <= 0 ) {
				continue;
			}
			$full    = (float) $item->get_subtotal() + (float) $item->get_subtotal_tax();
			$paid    = (float) $item->get_total() + (float) $item->get_total_tax();
			$product = $item->get_product();
			$items[] = array(
				'ref'        => Solve_Rs_Fisk_Catalog::ref( (int) $item->get_product_id(), (int) $item->get_variation_id() ),
				'sku'        => ( $product && $product->get_sku() ) ? substr( (string) $product->get_sku(), 0, 80 ) : null,
				'name'       => self::cut( $item->get_name(), 200 ),
				'quantity'   => $qty,
				'unit_price' => round( $full / $qty, 2 ),
				'total'      => round( $paid, 2 ),
			);
		}
		foreach ( $order->get_items( 'fee' ) as $fee ) {
			$amount = round( (float) $fee->get_total() + (float) $fee->get_total_tax(), 2 );
			// A negative fee (a discount) is not a line: the order total then is not the sum.
			if ( $amount > 0 ) {
				$items[] = array(
					'ref'        => null,
					'sku'        => null,
					'name'       => self::cut( $fee->get_name() ? $fee->get_name() : __( 'Fee', 'solve-rs-fiskalizacija' ), 200 ),
					'quantity'   => 1,
					'unit_price' => $amount,
					'total'      => $amount,
				);
			}
		}
		$shipping      = 0.0;
		$shipping_name = null;
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			$shipping += (float) $line->get_total() + (float) $line->get_total_tax();
			if ( null === $shipping_name && $line->get_method_title() ) {
				$shipping_name = self::cut( $line->get_method_title(), 200 );
			}
		}
		$total = round( (float) $order->get_total(), 2 );
		if ( ! $items ) {
			$rest    = round( $total - $shipping, 2 );
			$items[] = array(
				'ref'        => null,
				'sku'        => null,
				'name'       => __( 'Order', 'solve-rs-fiskalizacija' ),
				'quantity'   => 1,
				'unit_price' => $rest,
				'total'      => $rest,
			);
		}
		$created = $order->get_date_created();
		$name    = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		$method  = $order->get_payment_method() ? $order->get_payment_method() : $order->get_payment_method_title();
		$payload = array(
			'id'             => (string) $order->get_id(),
			'number'         => (string) $order->get_order_number(),
			'status'         => self::stage( $order ),
			'payment_method' => $method ? self::cut( $method, 60 ) : null,
			'placed_at'      => $created ? $created->format( 'c' ) : null,
			'currency'       => strtoupper( (string) $order->get_currency() ),
			'total'          => $total,
			'customer'       => array(
				'name'    => '' !== $name ? self::cut( $name, 200 ) : null,
				'email'   => $order->get_billing_email() ? $order->get_billing_email() : null,
				'phone'   => $order->get_billing_phone() ? self::cut( $order->get_billing_phone(), 60 ) : null,
				'company' => $order->get_billing_company() ? self::cut( $order->get_billing_company(), 200 ) : null,
				'pib'     => self::pib( $order ),
				'type'    => self::customer_type( $order ),
				'mb'      => self::mb( $order ),
				'address' => $order->get_billing_address_1() ? self::cut( $order->get_billing_address_1(), 300 ) : null,
				'city'    => $order->get_billing_city() ? self::cut( $order->get_billing_city(), 100 ) : null,
			),
			'items'          => $items,
			'shipping'       => $shipping > 0 ? array(
				'name'   => $shipping_name,
				'amount' => round( $shipping, 2 ),
			) : null,
			'note'           => $order->get_customer_note() ? self::cut( $order->get_customer_note(), 500 ) : null,
			// Whether WooCommerce already took the items off its stock (paid or on hold): Solve.rs then
			// counts the order in the stock it expects here, and never takes it off twice.
			'stock_reduced'  => self::stock_reduced( $order ),
		);
		$ips = (string) $order->get_meta( self::META_IPS_MODE );
		if ( in_array( $ips, array( 'proforma', 'direct' ), true ) ) {
			$payload['ips'] = $ips;
		}
		/**
		 * Order data sent to Solve.rs.
		 *
		 * @param array    $payload Order in the Solve.rs format.
		 * @param WC_Order $order   Order.
		 */
		return (array) apply_filters( 'solve_rs_fisk_order_payload', $payload, $order );
	}

	/**
	 * Whether WooCommerce has reduced the stock for this order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function stock_reduced( $order ) {
		$store = $order->get_data_store();
		if ( is_object( $store ) && method_exists( $store, 'get_stock_reduced' ) ) {
			return (bool) $store->get_stock_reduced( $order->get_id() );
		}
		return 'yes' === $order->get_meta( '_order_stock_reduced' ) || '1' === (string) $order->get_meta( '_order_stock_reduced' );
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
