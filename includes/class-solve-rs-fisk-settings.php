<?php
/**
 * Plugin settings (one option) and the Solve.rs address.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings stored in the `solve_rs_fisk_settings` option.
 */
final class Solve_Rs_Fisk_Settings {

	const OPTION = 'solve_rs_fisk_settings';

	/**
	 * Default values.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults() {
		return array(
			'api_key'         => '',
			'webhook_secret'  => '',
			'pib_field'       => 'yes',
			'stock_check'     => 'no',
			'pdf_attach'      => 'yes',
			'pdf_auto_email'  => 'no',
			'ips_mode'        => 'proforma',
			'catalog_sent_at' => 0,
			'connected_at'    => 0,
			'checked_at'      => 0,
			'shop'            => array(),
			'last_error'      => '',
		);
	}

	/**
	 * All settings merged with defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $saved ) ? $saved : array(), self::defaults() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Saves a partial update.
	 *
	 * @param array<string, mixed> $patch Changed values.
	 */
	public static function update( array $patch ) {
		$all = array_merge( self::all(), $patch );
		if ( false === get_option( self::OPTION, false ) ) {
			add_option( self::OPTION, $all, '', false );
			return;
		}
		update_option( self::OPTION, $all, false );
	}

	/**
	 * Solve.rs address. Can be changed with the SOLVE_RS_FISK_API_URL constant or the
	 * `solve_rs_fisk_api_url` filter (for a test server).
	 *
	 * @return string
	 */
	public static function api_url() {
		$url = defined( 'SOLVE_RS_FISK_API_URL' ) ? (string) constant( 'SOLVE_RS_FISK_API_URL' ) : 'https://invoice.solve.rs';
		return untrailingslashit( (string) apply_filters( 'solve_rs_fisk_api_url', $url ) );
	}

	/**
	 * Whether the key and the webhook secret are set.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		return '' !== (string) self::get( 'api_key' ) && '' !== (string) self::get( 'webhook_secret' );
	}

	/**
	 * Address where Solve.rs sends events (receipt issued, refund, stock…).
	 *
	 * @return string
	 */
	public static function webhook_url() {
		return rest_url( 'solve-rs/v1/webhook' );
	}
}
