<?php
/**
 * Events from Solve.rs: receipt issued, refund, advance, pro forma, paid, stock, price and SKU,
 * “send all products”, error.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST endpoint `POST /wp-json/solve-rs/v1/webhook`, signed with HMAC-SHA256.
 */
final class Solve_Rs_Fisk_Webhook {

	/** Allowed clock difference for the signature, in seconds. */
	const TOLERANCE = 300;

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'rest_api_init', array( __CLASS__, 'register_route' ) );
	}

	/**
	 * Registers the endpoint. It is public on purpose: every request is checked with the
	 * shared secret (X-Solve-Signature) before anything is done.
	 */
	public static function register_route() {
		register_rest_route(
			'solve-rs/v1',
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'handle' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Checks `X-Solve-Signature: t=<unix>,v1=<hex>` where v1 = HMAC-SHA256(secret, "<t>.<body>").
	 *
	 * @param string $secret Webhook secret.
	 * @param string $body   Raw request body.
	 * @param string $header Signature header.
	 * @param int    $now    Current time.
	 * @return bool
	 */
	public static function verify( $secret, $body, $header, $now ) {
		if ( '' === $secret || '' === $header ) {
			return false;
		}
		$parts = array();
		foreach ( explode( ',', $header ) as $piece ) {
			$pair = explode( '=', trim( $piece ), 2 );
			if ( 2 === count( $pair ) ) {
				$parts[ $pair[0] ] = $pair[1];
			}
		}
		if ( empty( $parts['t'] ) || empty( $parts['v1'] ) || ! ctype_digit( $parts['t'] ) ) {
			return false;
		}
		if ( abs( $now - (int) $parts['t'] ) > self::TOLERANCE ) {
			return false;
		}
		$expected = hash_hmac( 'sha256', $parts['t'] . '.' . $body, $secret );
		return hash_equals( $expected, (string) $parts['v1'] );
	}

	/**
	 * Handles one event.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function handle( WP_REST_Request $request ) {
		$body   = (string) $request->get_body();
		$secret = (string) Solve_Rs_Fisk_Settings::get( 'webhook_secret' );
		if ( ! self::verify( $secret, $body, (string) $request->get_header( 'x_solve_signature' ), time() ) ) {
			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'invalid_signature',
				),
				401
			);
		}
		$delivery = sanitize_text_field( (string) $request->get_header( 'x_solve_delivery' ) );
		if ( '' !== $delivery ) {
			$seen = 'solve_rs_fisk_dlv_' . md5( $delivery );
			if ( get_transient( $seen ) ) {
				return new WP_REST_Response( array( 'ok' => true ), 200 );
			}
			set_transient( $seen, 1, DAY_IN_SECONDS );
		}
		$event = json_decode( $body, true );
		if ( ! is_array( $event ) || empty( $event['event'] ) ) {
			return new WP_REST_Response(
				array(
					'ok'    => false,
					'error' => 'invalid_body',
				),
				400
			);
		}
		$data = isset( $event['data'] ) && is_array( $event['data'] ) ? $event['data'] : array();
		switch ( (string) $event['event'] ) {
			case 'stock.changed':
				$updated = Solve_Rs_Fisk_Catalog::apply_stock( isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array() );
				return new WP_REST_Response(
					array(
						'ok'      => true,
						'updated' => $updated,
					),
					200
				);
			case 'product.changed':
				$result = Solve_Rs_Fisk_Catalog::apply_product( isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : array() );
				return new WP_REST_Response(
					array(
						'ok'      => true,
						'updated' => $result['updated'],
						'errors'  => $result['errors'],
					),
					200
				);
			case 'catalog.sync':
				Solve_Rs_Fisk_Catalog::queue_all( isset( $data['request_id'] ) ? (string) $data['request_id'] : '' );
				return new WP_REST_Response(
					array(
						'ok'      => true,
						'queued'  => true,
						'version' => SOLVE_RS_FISK_VERSION,
					),
					200
				);
			case 'webhook.test':
				return new WP_REST_Response(
					array(
						'ok'      => true,
						'version' => SOLVE_RS_FISK_VERSION,
					),
					200
				);
		}
		$order = self::order_for( $data );
		if ( ! $order ) {
			// Not an order of this shop (deleted or from another site): answer 2xx so it is not retried.
			return new WP_REST_Response(
				array(
					'ok'      => true,
					'ignored' => true,
				),
				200
			);
		}
		switch ( (string) $event['event'] ) {
			case 'receipt.issued':
				if ( isset( $data['receipt'] ) && is_array( $data['receipt'] ) ) {
					Solve_Rs_Fisk_Orders::save_receipt( $order, $data['receipt'] );
					Solve_Rs_Fisk_Pdf::schedule( $order->get_id(), 'receipt' );
				}
				break;
			case 'receipt.refunded':
				if ( isset( $data['receipt'] ) && is_array( $data['receipt'] ) ) {
					Solve_Rs_Fisk_Orders::save_refund( $order, $data['receipt'] );
					Solve_Rs_Fisk_Pdf::schedule( $order->get_id(), 'refund' );
				}
				break;
			case 'advance.issued':
				self::save_advance( $order, isset( $data['receipt'] ) && is_array( $data['receipt'] ) ? $data['receipt'] : array() );
				Solve_Rs_Fisk_Pdf::schedule( $order->get_id(), 'advance' );
				break;
			case 'proforma.created':
				Solve_Rs_Fisk_Orders::save_proforma( $order, isset( $data['proforma'] ) && is_array( $data['proforma'] ) ? $data['proforma'] : array() );
				break;
			case 'order.paid':
				Solve_Rs_Fisk_Ips::paid( $order );
				break;
			case 'order.cancelled':
				// 1.0.3: Solve.rs cancelled an unpaid order (pro forma not paid N days after its due date).
				// Only an order still waiting for payment is cancelled; WooCommerce puts the stock back.
				if ( $order->has_status( array( 'pending', 'on-hold' ) ) && ! $order->is_paid() ) {
					$order->update_status(
						'cancelled',
						__( 'Solve.rs cancelled the order: the pro forma invoice was not paid on time.', 'solve-rs-fiskalizacija' )
					);
				}
				break;
			case 'order.failed':
				$error = isset( $data['error'] ) ? sanitize_text_field( (string) $data['error'] ) : '';
				$order->update_meta_data( Solve_Rs_Fisk_Orders::META_STATE, 'failed' );
				$order->update_meta_data( Solve_Rs_Fisk_Orders::META_ERROR, $error );
				$order->add_order_note(
					/* translators: %s: error message from Solve.rs. */
					sprintf( __( 'Solve.rs could not issue the fiscal receipt: %s', 'solve-rs-fiskalizacija' ), $error )
				);
				break;
		}
		$order->save();
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Order named in the event (`data.order.id` is the WooCommerce order ID).
	 *
	 * @param array $data Event data.
	 * @return WC_Order|null
	 */
	private static function order_for( array $data ) {
		$id = isset( $data['order']['id'] ) ? (string) $data['order']['id'] : '';
		if ( '' === $id || ! ctype_digit( $id ) ) {
			return null;
		}
		$order = wc_get_order( (int) $id );
		return ( $order instanceof WC_Order && ! $order instanceof WC_Order_Refund ) ? $order : null;
	}

	/**
	 * Advance receipt (Avans Prodaja) for an order paid before shipping.
	 *
	 * @param WC_Order $order   Order.
	 * @param array    $receipt Receipt.
	 */
	private static function save_advance( $order, array $receipt ) {
		$pfr = isset( $receipt['pfr_number'] ) ? sanitize_text_field( (string) $receipt['pfr_number'] ) : '';
		if ( '' === $pfr || $order->get_meta( Solve_Rs_Fisk_Orders::META_ADVANCE_PFR ) === $pfr ) {
			return;
		}
		$order->update_meta_data( Solve_Rs_Fisk_Orders::META_ADVANCE_PFR, $pfr );
		$order->update_meta_data( Solve_Rs_Fisk_Orders::META_ADVANCE_URL, isset( $receipt['verification_url'] ) ? esc_url_raw( (string) $receipt['verification_url'] ) : '' );
		$order->update_meta_data( Solve_Rs_Fisk_Orders::META_STATE, 'advance' );
		Solve_Rs_Fisk_Orders::note_once(
			$order,
			'advance:' . $pfr,
			/* translators: %s: fiscal receipt number (PFR). */
			sprintf( __( 'Advance fiscal receipt issued in Solve.rs: %s. The final receipt follows when the order is shipped.', 'solve-rs-fiskalizacija' ), $pfr )
		);
	}
}
