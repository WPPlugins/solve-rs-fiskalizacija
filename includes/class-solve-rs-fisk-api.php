<?php
/**
 * HTTP calls to the Solve.rs API.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Small client for `https://invoice.solve.rs/api/v1/…`.
 */
final class Solve_Rs_Fisk_Api {

	/**
	 * Sends a request and decodes the JSON answer.
	 *
	 * @param string     $method HTTP method.
	 * @param string     $path   Path starting with /api/v1/.
	 * @param array|null $body   JSON body.
	 * @param int        $timeout Seconds.
	 * @return array{ok: bool, status: int, body: array|null, error: string}
	 */
	public static function request( $method, $path, $body = null, $timeout = 20 ) {
		$key = (string) Solve_Rs_Fisk_Settings::get( 'api_key' );
		if ( '' === $key ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'body'   => null,
				'error'  => __( 'The Solve.rs API key is not set.', 'solve-rs-fiskalizacija' ),
			);
		}
		$args = array(
			'method'  => $method,
			'timeout' => $timeout,
			'headers' => array(
				'Authorization' => 'Bearer ' . $key,
				'Accept'        => 'application/json',
				'User-Agent'    => 'SolveRsFiskalizacija/' . SOLVE_RS_FISK_VERSION,
			),
		);
		if ( null !== $body ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $body );
		}
		$response = wp_remote_request( Solve_Rs_Fisk_Settings::api_url() . $path, $args );
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'     => false,
				'status' => 0,
				'body'   => null,
				'error'  => $response->get_error_message(),
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$data   = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$data   = is_array( $data ) ? $data : null;
		$ok     = $status >= 200 && $status < 300;
		$error  = '';
		if ( ! $ok ) {
			$error = ( $data && isset( $data['error'] ) && is_string( $data['error'] ) )
				? $data['error']
				/* translators: %d: HTTP status code. */
				: sprintf( __( 'Solve.rs answered with HTTP %d.', 'solve-rs-fiskalizacija' ), $status );
		}
		return array(
			'ok'     => $ok,
			'status' => $status,
			'body'   => $data,
			'error'  => $error,
		);
	}

	/**
	 * Whether a failed call should be tried again later (no answer, server error, rate limit).
	 *
	 * @param array $result Result of request().
	 * @return bool
	 */
	public static function is_temporary( array $result ) {
		return 0 === $result['status'] || 429 === $result['status'] || $result['status'] >= 500;
	}
}
