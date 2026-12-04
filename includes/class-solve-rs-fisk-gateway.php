<?php
/**
 * Payment method “IPS QR — pay from your banking app”. The QR code is made by Solve.rs (your bank
 * account from Solve.rs, the order amount and a payment reference tied to the order), and Solve.rs
 * recognizes the payment on the bank statement.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce payment gateway (classic checkout; the block checkout uses the same gateway).
 */
class Solve_Rs_Fisk_Gateway extends WC_Payment_Gateway {

	/**
	 * Sets up the gateway.
	 */
	public function __construct() {
		$this->id                 = Solve_Rs_Fisk_Ips::GATEWAY;
		$this->has_fields         = false;
		$this->method_title       = __( 'IPS QR (Solve.rs)', 'solve-rs-fiskalizacija' );
		$this->method_description = __( 'The customer pays by scanning an IPS QR code in a banking app. Solve.rs makes the QR code for your bank account and recognizes the payment on the bank statement. Choose “with a pro forma invoice” or “QR code only” in WooCommerce → Solve.rs.', 'solve-rs-fiskalizacija' );
		$this->supports           = array( 'products' );
		$this->init_form_fields();
		$this->init_settings();
		$this->title       = (string) $this->get_option( 'title' );
		$this->description = (string) $this->get_option( 'description' );
		add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
	}

	/**
	 * Settings in WooCommerce → Settings → Payments.
	 */
	public function init_form_fields() {
		$this->form_fields = array(
			'enabled'     => array(
				'title'   => __( 'IPS payment', 'solve-rs-fiskalizacija' ),
				'type'    => 'checkbox',
				'label'   => __( 'Enable IPS payment', 'solve-rs-fiskalizacija' ),
				'default' => 'no',
			),
			'title'       => array(
				'title'   => __( 'Title', 'solve-rs-fiskalizacija' ),
				'type'    => 'text',
				'default' => __( 'IPS QR — pay from your banking app', 'solve-rs-fiskalizacija' ),
			),
			'description' => array(
				'title'   => __( 'Description', 'solve-rs-fiskalizacija' ),
				'type'    => 'textarea',
				'default' => __( 'After you place the order you get an IPS QR code: scan it in your banking app and the payment details fill in by themselves. We ship the order when the payment arrives.', 'solve-rs-fiskalizacija' ),
			),
		);
	}

	/**
	 * Offered only when the shop is connected to Solve.rs and the prices are in dinars (IPS is RSD only).
	 *
	 * @return bool
	 */
	public function is_available() {
		if ( ! parent::is_available() || ! Solve_Rs_Fisk_Settings::is_configured() || (int) Solve_Rs_Fisk_Settings::get( 'connected_at' ) <= 0 ) {
			return false;
		}
		return 'RSD' === get_woocommerce_currency();
	}

	/**
	 * The order goes to Solve.rs right away (not in the background), so the pro forma invoice or
	 * the QR code is on the thank-you page and in the order email; then it waits for the payment.
	 *
	 * @param int $order_id Order ID.
	 * @return array
	 */
	public function process_payment( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return array( 'result' => 'failure' );
		}
		$order->update_meta_data( Solve_Rs_Fisk_Orders::META_IPS_MODE, Solve_Rs_Fisk_Ips::mode() );
		$order->save();
		if ( ! Solve_Rs_Fisk_Orders::push( $order->get_id(), 0, 12 ) || ! Solve_Rs_Fisk_Ips::fetch( wc_get_order( $order->get_id() ) ) ) {
			// Solve.rs is not reachable right now: the order is retried in the background and the QR
			// code follows on the order page.
			Solve_Rs_Fisk_Ips::schedule( $order->get_id() );
		}
		$order = wc_get_order( $order->get_id() );
		$order->update_status( 'on-hold', __( 'Waiting for the IPS payment.', 'solve-rs-fiskalizacija' ) );
		if ( function_exists( 'WC' ) && WC()->cart ) {
			WC()->cart->empty_cart();
		}
		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}
}
