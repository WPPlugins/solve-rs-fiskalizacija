<?php
/**
 * Plugin Name:          Solve.rs Fiskalizacija
 * Plugin URI:           https://solve.rs/proizvodi
 * Description:          Fiscal receipts for WooCommerce orders through the Solve.rs online cash register (Serbia). Orders are fiscalized automatically, the receipt number and verification link go to the order and to the customer, stock, prices and SKUs stay in sync with your Solve.rs warehouse, and customers can pay with an IPS QR code.
 * Version:              1.0.2
 * Requires at least:    6.4
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * Author:               Solvers HUB
 * Author URI:           https://solve.rs
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          solve-rs-fiskalizacija
 * Domain Path:          /languages
 * WC requires at least: 8.2
 * WC tested up to:      11.3
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

define( 'SOLVE_RS_FISK_VERSION', '1.0.2' );
define( 'SOLVE_RS_FISK_FILE', __FILE__ );
define( 'SOLVE_RS_FISK_DIR', plugin_dir_path( __FILE__ ) );

require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-settings.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-api.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-orders.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-webhook.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-catalog.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-checkout.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-display.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-pdf.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-ips.php';
require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-admin.php';

/**
 * WooCommerce features this plugin supports: order tables (HPOS) and the block checkout.
 */
function solve_rs_fisk_declare_compatibility() {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SOLVE_RS_FISK_FILE, true );
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', SOLVE_RS_FISK_FILE, true );
	}
}
add_action( 'before_woocommerce_init', 'solve_rs_fisk_declare_compatibility' );

/**
 * Starts the plugin once WooCommerce is loaded.
 */
function solve_rs_fisk_boot() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	if ( class_exists( 'WC_Payment_Gateway' ) ) {
		require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-gateway.php';
	}
	Solve_Rs_Fisk_Orders::init();
	Solve_Rs_Fisk_Webhook::init();
	Solve_Rs_Fisk_Catalog::init();
	Solve_Rs_Fisk_Checkout::init();
	Solve_Rs_Fisk_Display::init();
	Solve_Rs_Fisk_Pdf::init();
	Solve_Rs_Fisk_Ips::init();
	if ( is_admin() ) {
		Solve_Rs_Fisk_Admin::init();
	}
}
add_action( 'plugins_loaded', 'solve_rs_fisk_boot' );

/**
 * Settings link on the Plugins screen.
 *
 * @param string[] $links Existing links.
 * @return string[]
 */
function solve_rs_fisk_action_links( $links ) {
	$url = admin_url( 'admin.php?page=solve-rs-fiskalizacija' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'solve-rs-fiskalizacija' ) . '</a>' );
	return $links;
}
add_filter( 'plugin_action_links_' . plugin_basename( SOLVE_RS_FISK_FILE ), 'solve_rs_fisk_action_links' );
