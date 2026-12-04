<?php
/**
 * IPS QR payment in the block checkout (Cart and Checkout blocks).
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;

/**
 * Block checkout integration of the IPS gateway.
 */
final class Solve_Rs_Fisk_Gateway_Blocks extends AbstractPaymentMethodType {

	/**
	 * Payment method name (the gateway ID).
	 *
	 * @var string
	 */
	protected $name = 'solve_rs_ips';

	/**
	 * Gateway settings.
	 */
	public function initialize() {
		$settings       = get_option( Solve_Rs_Fisk_Ips::option_name(), array() );
		$this->settings = is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether the method is shown (the same rules as the classic checkout).
	 *
	 * @return bool
	 */
	public function is_active() {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		return isset( $gateways[ $this->name ] ) && 'yes' === $gateways[ $this->name ]->enabled && Solve_Rs_Fisk_Settings::is_configured();
	}

	/**
	 * Script that registers the method in the block checkout.
	 *
	 * @return string[]
	 */
	public function get_payment_method_script_handles() {
		wp_register_script(
			'solve-rs-fisk-ips-blocks',
			plugins_url( 'assets/js/ips-blocks.js', SOLVE_RS_FISK_FILE ),
			array( 'wc-blocks-registry', 'wc-settings', 'wp-element', 'wp-html-entities' ),
			SOLVE_RS_FISK_VERSION,
			true
		);
		return array( 'solve-rs-fisk-ips-blocks' );
	}

	/**
	 * Title and description for the script.
	 *
	 * @return array
	 */
	public function get_payment_method_data() {
		$gateways = function_exists( 'WC' ) && WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : array();
		$gateway  = isset( $gateways[ $this->name ] ) ? $gateways[ $this->name ] : null;
		return array(
			'title'       => $gateway ? $gateway->get_title() : __( 'IPS QR — pay from your banking app', 'solve-rs-fiskalizacija' ),
			'description' => $gateway ? wp_strip_all_tags( $gateway->get_description() ) : '',
			'supports'    => array( 'products' ),
		);
	}
}
