<?php
/**
 * What the customer sees: the fiscal receipt link on the order page and in emails, the pro forma
 * invoice for a bank transfer and the IPS QR code (Solve_Rs_Fisk_Ips).
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Customer-facing receipt information.
 */
final class Solve_Rs_Fisk_Display {

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'order_details' ), 20, 1 );
		add_action( 'woocommerce_email_after_order_table', array( __CLASS__, 'email' ), 20, 4 );
	}

	/**
	 * Receipt data of an order that can be shown to the customer.
	 *
	 * @param WC_Order $order Order.
	 * @return array{pfr: string, url: string, demo: bool, refund: string, refund_url: string, proforma: string, proforma_url: string}
	 */
	public static function data( $order ) {
		return array(
			'pfr'          => (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_PFR ),
			'url'          => (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_URL ),
			'demo'         => 'demo' === $order->get_meta( Solve_Rs_Fisk_Orders::META_ENV ),
			'refund'       => (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_REFUND_PFR ),
			'refund_url'   => (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_REFUND_URL ),
			'proforma'     => (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_PROFORMA ),
			'proforma_url' => (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_PROFORMA_URL ),
		);
	}

	/**
	 * Thank-you page and My account → order.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_details( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		// IPS payment: the QR code (on the thank-you page it is at the top, see Solve_Rs_Fisk_Ips::thankyou()).
		$ips = Solve_Rs_Fisk_Ips::GATEWAY === $order->get_payment_method();
		if ( $ips && ! is_order_received_page() ) {
			Solve_Rs_Fisk_Ips::render( $order );
		}
		$d = self::data( $order );
		if ( '' === $d['pfr'] && ( '' === $d['proforma'] || $ips ) ) {
			return;
		}
		echo '<section class="solve-rs-fiscal" style="margin:1.5em 0">';
		echo '<h2>' . esc_html__( 'Fiscal receipt', 'solve-rs-fiskalizacija' ) . '</h2>';
		if ( '' !== $d['pfr'] ) {
			echo '<p>' . esc_html__( 'Receipt number (PFR):', 'solve-rs-fiskalizacija' ) . ' <strong>' . esc_html( $d['pfr'] ) . '</strong>';
			if ( $d['demo'] ) {
				echo ' (' . esc_html__( 'test receipt', 'solve-rs-fiskalizacija' ) . ')';
			}
			echo '</p>';
			if ( '' !== $d['url'] ) {
				echo '<p><a href="' . esc_url( $d['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Check the receipt on the Tax Administration website', 'solve-rs-fiskalizacija' ) . '</a></p>';
			}
			if ( null !== Solve_Rs_Fisk_Pdf::file_path( $order, 'receipt' ) ) {
				echo '<p><a href="' . esc_url( Solve_Rs_Fisk_Pdf::url( $order, 'receipt', true ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Download the receipt (PDF)', 'solve-rs-fiskalizacija' ) . '</a></p>';
			}
			if ( '' !== $d['refund'] && '' !== $d['refund_url'] ) {
				echo '<p><a href="' . esc_url( $d['refund_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Refund receipt', 'solve-rs-fiskalizacija' ) . '</a></p>';
			}
		} elseif ( '' !== $d['proforma_url'] && ! $order->is_paid() && ! $ips ) {
			echo '<p>' . esc_html__( 'Pay by bank transfer using the pro forma invoice; it has an IPS QR code for your banking app.', 'solve-rs-fiskalizacija' ) . '</p>';
			echo '<p><a href="' . esc_url( $d['proforma_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html(
				/* translators: %s: pro forma invoice number. */
				sprintf( __( 'Open pro forma invoice %s', 'solve-rs-fiskalizacija' ), $d['proforma'] )
			) . '</a></p>';
		}
		echo '</section>';
	}

	/**
	 * Customer emails (completed order, invoice…).
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to the shop.
	 * @param bool     $plain_text    Plain-text email.
	 * @param WC_Email $email         Email object.
	 */
	public static function email( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		unset( $email );
		if ( $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}
		$d = self::data( $order );
		if ( '' === $d['pfr'] || '' === $d['url'] ) {
			return;
		}
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Fiscal receipt', 'solve-rs-fiskalizacija' ) . ': ' . esc_html( $d['pfr'] ) . "\n" . esc_url( $d['url'] ) . "\n";
			return;
		}
		echo '<p style="margin:0 0 16px">' . esc_html__( 'Fiscal receipt', 'solve-rs-fiskalizacija' ) . ': <strong>' . esc_html( $d['pfr'] ) . '</strong> · <a href="' . esc_url( $d['url'] ) . '">' . esc_html__( 'Check the receipt on the Tax Administration website', 'solve-rs-fiskalizacija' ) . '</a></p>';
	}
}
