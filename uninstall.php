<?php
/**
 * Removes the plugin settings (with the IPS payment method) and the stored receipt PDFs and IPS
 * QR codes (the receipts themselves stay in Solve.rs). Receipt numbers on orders stay: they belong
 * to the order history.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'solve_rs_fisk_settings' );
delete_option( 'woocommerce_solve_rs_ips_settings' );

if ( function_exists( 'as_unschedule_all_actions' ) ) {
	as_unschedule_all_actions( '', array(), 'solve-rs-fiskalizacija' );
}

$solve_rs_fisk_uploads = wp_upload_dir( null, false );
if ( empty( $solve_rs_fisk_uploads['error'] ) ) {
	require_once ABSPATH . 'wp-admin/includes/file.php';
	if ( WP_Filesystem() ) {
		global $wp_filesystem;
		$wp_filesystem->rmdir( trailingslashit( $solve_rs_fisk_uploads['basedir'] ) . 'solve-rs-fiskalizacija', true );
	}
}
