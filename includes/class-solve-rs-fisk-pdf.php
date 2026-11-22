<?php
/**
 * Fiscal receipt PDFs: downloaded from Solve.rs as soon as a receipt arrives, kept with the order,
 * downloadable by the shop and by the customer, sent to the customer by email and attached to the
 * WooCommerce customer emails.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Receipt PDFs on the order.
 */
final class Solve_Rs_Fisk_Pdf {

	const ACTION    = 'solve_rs_fisk_fetch_pdf';
	const DIR       = 'solve-rs-fiskalizacija';
	const META_SENT = '_solve_fiscal_pdf_sent';
	const META_FAIL = '_solve_fiscal_pdf_error';
	const MAX_BYTES = 10485760;

	/** Seconds before each new try while the PDF is not ready in Solve.rs. */
	const BACKOFF = array( 30, 120, 600, 3600, 21600 );

	/**
	 * Receipt kinds: final receipt, refund, advance.
	 *
	 * @var string[]
	 */
	const KINDS = array( 'receipt', 'refund', 'advance' );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( self::ACTION, array( __CLASS__, 'fetch' ), 10, 3 );
		add_action( 'admin_post_solve_rs_fisk_pdf', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_nopriv_solve_rs_fisk_pdf', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_solve_rs_fisk_send_pdf', array( __CLASS__, 'handle_send' ) );
		add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_solve_rs_fisk_send_receipt', array( __CLASS__, 'order_action_send' ) );
		add_filter( 'woocommerce_email_attachments', array( __CLASS__, 'attach' ), 10, 3 );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'delete_files' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'delete_files_for_post' ) );
	}

	/**
	 * Order meta key with the stored file name.
	 *
	 * @param string $kind receipt|refund|advance.
	 * @return string
	 */
	public static function meta_key( $kind ) {
		return '_solve_fiscal_pdf_' . $kind;
	}

	/**
	 * Receipt number (PFR) the PDF belongs to.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind  Kind.
	 * @return string
	 */
	private static function pfr_of( $order, $kind ) {
		$keys = array(
			'receipt' => Solve_Rs_Fisk_Orders::META_PFR,
			'refund'  => Solve_Rs_Fisk_Orders::META_REFUND_PFR,
			'advance' => Solve_Rs_Fisk_Orders::META_ADVANCE_PFR,
		);
		return (string) $order->get_meta( $keys[ $kind ] );
	}

	/**
	 * Downloads the PDF in the background (a few seconds later, so Solve.rs has finished the receipt).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $kind     Kind.
	 * @param int    $attempt  Try number (0 = first).
	 * @param int    $delay    Seconds from now.
	 */
	public static function schedule( $order_id, $kind, $attempt = 0, $delay = 10 ) {
		$args = array( (int) $order_id, (string) $kind, (int) $attempt );
		if ( function_exists( 'as_schedule_single_action' ) ) {
			if ( ! as_has_scheduled_action( self::ACTION, $args, Solve_Rs_Fisk_Orders::GROUP ) ) {
				as_schedule_single_action( time() + $delay, self::ACTION, $args, Solve_Rs_Fisk_Orders::GROUP );
			}
			return;
		}
		if ( ! wp_next_scheduled( self::ACTION, $args ) ) {
			wp_schedule_single_event( time() + $delay, self::ACTION, $args );
		}
	}

	/**
	 * Background job: downloads and stores the PDF, tries again while it is not ready, and sends it
	 * to the customer when that is turned on.
	 *
	 * @param int    $order_id Order ID.
	 * @param string $kind     Kind.
	 * @param int    $attempt  Try number.
	 */
	public static function fetch( $order_id, $kind = 'receipt', $attempt = 0 ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || ! in_array( $kind, self::KINDS, true ) || '' === self::pfr_of( $order, $kind ) ) {
			return;
		}
		if ( null === self::file_path( $order, $kind ) ) {
			$result = self::pull( $order, $kind );
			if ( ! $result['ok'] ) {
				if ( $result['temporary'] && $attempt < count( self::BACKOFF ) ) {
					self::schedule( $order->get_id(), $kind, $attempt + 1, self::BACKOFF[ $attempt ] );
				} else {
					$order->update_meta_data( self::META_FAIL, $result['error'] );
					$order->save();
				}
				return;
			}
		}
		if ( 'receipt' === $kind && 'yes' === Solve_Rs_Fisk_Settings::get( 'pdf_auto_email' ) && '' === (string) $order->get_meta( self::META_SENT ) ) {
			self::send( $order );
		}
	}

	/**
	 * Downloads the PDF from Solve.rs and stores it with the order.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind  Kind.
	 * @return array{ok: bool, temporary: bool, error: string}
	 */
	public static function pull( $order, $kind ) {
		$key = (string) Solve_Rs_Fisk_Settings::get( 'api_key' );
		if ( '' === $key ) {
			return self::fail( __( 'The Solve.rs API key is not set.', 'solve-rs-fiskalizacija' ), false );
		}
		$path     = '/api/v1/orders/' . rawurlencode( (string) $order->get_id() ) . '/receipt/pdf' . ( 'receipt' === $kind ? '' : '?kind=' . rawurlencode( $kind ) );
		$response = wp_remote_get(
			Solve_Rs_Fisk_Settings::api_url() . $path,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $key,
					'Accept'        => 'application/pdf',
					'User-Agent'    => 'SolveRsFiskalizacija/' . SOLVE_RS_FISK_VERSION,
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::fail( $response->get_error_message(), true );
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = (string) wp_remote_retrieve_body( $response );
		if ( 200 !== $status || 0 !== strpos( $body, '%PDF' ) ) {
			$data  = json_decode( $body, true );
			$error = is_array( $data ) && isset( $data['error'] ) && is_string( $data['error'] )
				? $data['error']
				/* translators: %d: HTTP status code. */
				: sprintf( __( 'Solve.rs answered with HTTP %d.', 'solve-rs-fiskalizacija' ), $status );
			// 404 = the receipt is not in Solve.rs yet (the webhook can be faster than the receipt).
			return self::fail( $error, 0 === $status || 404 === $status || 429 === $status || $status >= 500 );
		}
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return self::fail( __( 'The receipt PDF is too large.', 'solve-rs-fiskalizacija' ), false );
		}
		return self::store( $order, $kind, $body );
	}

	/**
	 * Result of a failed step.
	 *
	 * @param string $error     Message.
	 * @param bool   $temporary Whether to try again later.
	 * @return array{ok: bool, temporary: bool, error: string}
	 */
	private static function fail( $error, $temporary ) {
		return array(
			'ok'        => false,
			'temporary' => (bool) $temporary,
			'error'     => (string) $error,
		);
	}

	/**
	 * WordPress file access (direct on almost every host).
	 *
	 * @return WP_Filesystem_Base|null
	 */
	private static function fs() {
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		return $wp_filesystem ? $wp_filesystem : null;
	}

	/**
	 * Folder for the PDFs: wp-content/uploads/solve-rs-fiskalizacija, closed to direct access
	 * (index.php, .htaccess); file names carry a random part.
	 *
	 * @return string|null
	 */
	public static function dir() {
		$fs      = self::fs();
		$uploads = wp_upload_dir( null, false );
		if ( ! $fs || ! empty( $uploads['error'] ) ) {
			return null;
		}
		$dir = trailingslashit( $uploads['basedir'] ) . self::DIR;
		if ( ! $fs->is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return null;
		}
		if ( ! $fs->exists( $dir . '/index.php' ) ) {
			$fs->put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n", FS_CHMOD_FILE );
		}
		if ( ! $fs->exists( $dir . '/.htaccess' ) ) {
			$fs->put_contents( $dir . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n", FS_CHMOD_FILE );
		}
		return $dir;
	}

	/**
	 * Saves the PDF and remembers it on the order (replaces an older file of the same kind).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind  Kind.
	 * @param string   $bytes PDF.
	 * @return array{ok: bool, temporary: bool, error: string}
	 */
	private static function store( $order, $kind, $bytes ) {
		$fs  = self::fs();
		$dir = self::dir();
		if ( ! $fs || ! $dir ) {
			return self::fail( __( 'The receipt PDF could not be saved: the uploads folder is not writable.', 'solve-rs-fiskalizacija' ), false );
		}
		$old  = self::file_path( $order, $kind );
		$name = sanitize_file_name( 'racun-' . $order->get_order_number() . '-' . $kind ) . '-' . wp_generate_password( 24, false ) . '.pdf';
		if ( ! $fs->put_contents( $dir . '/' . $name, $bytes, FS_CHMOD_FILE ) ) {
			return self::fail( __( 'The receipt PDF could not be saved: the uploads folder is not writable.', 'solve-rs-fiskalizacija' ), false );
		}
		if ( $old ) {
			wp_delete_file( $old );
		}
		$order->update_meta_data( self::meta_key( $kind ), $name );
		$order->delete_meta_data( self::META_FAIL );
		$order->save();
		return array(
			'ok'        => true,
			'temporary' => false,
			'error'     => '',
		);
	}

	/**
	 * Full path of the stored PDF, or null when there is none.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $kind  Kind.
	 * @return string|null
	 */
	public static function file_path( $order, $kind ) {
		if ( ! in_array( $kind, self::KINDS, true ) ) {
			return null;
		}
		$name = (string) $order->get_meta( self::meta_key( $kind ) );
		if ( '' === $name || ! preg_match( '/^[A-Za-z0-9._-]+\.pdf$/', $name ) ) {
			return null;
		}
		$uploads = wp_upload_dir( null, false );
		$path    = trailingslashit( $uploads['basedir'] ) . self::DIR . '/' . $name;
		return file_exists( $path ) ? $path : null;
	}

	/**
	 * Download link: for the shop (no key) or for the customer (with the order key, as in the
	 * WooCommerce “order received” link).
	 *
	 * @param WC_Order $order    Order.
	 * @param string   $kind     Kind.
	 * @param bool     $customer Link for the customer.
	 * @return string
	 */
	public static function url( $order, $kind = 'receipt', $customer = false ) {
		$args = array(
			'action' => 'solve_rs_fisk_pdf',
			'order'  => $order->get_id(),
			'kind'   => $kind,
		);
		if ( $customer ) {
			$args['key'] = $order->get_order_key();
		}
		return add_query_arg( $args, admin_url( 'admin-post.php' ) );
	}

	/**
	 * Streams the PDF to the shop staff or to the order's customer.
	 */
	public static function download() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only download, allowed by capability, the customer's own order or the order key.
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$kind     = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : 'receipt';
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order || ! in_array( $kind, self::KINDS, true ) ) {
			wp_die( esc_html__( 'The receipt was not found.', 'solve-rs-fiskalizacija' ), '', array( 'response' => 404 ) );
		}
		$staff = current_user_can( 'edit_shop_orders' );
		$own   = is_user_logged_in() && (int) $order->get_customer_id() === get_current_user_id();
		if ( ! $staff && ! $own && ! ( '' !== $key && hash_equals( (string) $order->get_order_key(), $key ) ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'solve-rs-fiskalizacija' ), '', array( 'response' => 403 ) );
		}
		$path = self::file_path( $order, $kind );
		if ( ! $path && $staff && '' !== self::pfr_of( $order, $kind ) ) {
			$result = self::pull( $order, $kind );
			if ( ! $result['ok'] ) {
				wp_die( esc_html( $result['error'] ), '', array( 'response' => 502 ) );
			}
			$path = self::file_path( $order, $kind );
		}
		$fs = self::fs();
		if ( ! $path || ! $fs ) {
			wp_die( esc_html__( 'The receipt PDF is not available yet. Try again in a minute.', 'solve-rs-fiskalizacija' ), '', array( 'response' => 404 ) );
		}
		$filename = sanitize_file_name( 'fiskalni-racun-' . $order->get_order_number() . ( 'receipt' === $kind ? '' : '-' . $kind ) . '.pdf' );
		nocache_headers();
		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: inline; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $fs->get_contents( $path ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PDF file.
		exit;
	}

	/**
	 * Emails the receipt PDF (and the refund receipt, if there is one) to the customer.
	 *
	 * @param WC_Order $order Order.
	 * @return array{ok: bool, error: string}
	 */
	public static function send( $order ) {
		$to  = (string) $order->get_billing_email();
		$pfr = self::pfr_of( $order, 'receipt' );
		if ( '' === $pfr ) {
			return array(
				'ok'    => false,
				'error' => __( 'The order has no fiscal receipt yet.', 'solve-rs-fiskalizacija' ),
			);
		}
		if ( ! is_email( $to ) ) {
			return array(
				'ok'    => false,
				'error' => __( 'The order has no customer email address.', 'solve-rs-fiskalizacija' ),
			);
		}
		$files = array();
		foreach ( array( 'receipt', 'refund' ) as $kind ) {
			if ( '' === self::pfr_of( $order, $kind ) ) {
				continue;
			}
			$path = self::file_path( $order, $kind );
			if ( ! $path ) {
				$result = self::pull( $order, $kind );
				if ( ! $result['ok'] ) {
					return array(
						'ok'    => false,
						'error' => $result['error'],
					);
				}
				$path = self::file_path( $order, $kind );
			}
			if ( $path ) {
				$files[] = $path;
			}
		}
		$number  = $order->get_order_number();
		$demo    = 'demo' === $order->get_meta( Solve_Rs_Fisk_Orders::META_ENV );
		$url     = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_URL );
		$site    = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		$name    = trim( (string) $order->get_billing_first_name() );
		$body    = '<p>' . esc_html( '' !== $name ? sprintf( /* translators: %s: customer first name. */ __( 'Hello %s,', 'solve-rs-fiskalizacija' ), $name ) : __( 'Hello,', 'solve-rs-fiskalizacija' ) ) . '</p>';
		$body   .= '<p>' . esc_html( sprintf( /* translators: %s: order number. */ __( 'the fiscal receipt for your order %s is attached to this email.', 'solve-rs-fiskalizacija' ), $number ) ) . '</p>';
		$body   .= '<p>' . esc_html__( 'Receipt number (PFR):', 'solve-rs-fiskalizacija' ) . ' <strong>' . esc_html( $pfr ) . '</strong></p>';
		if ( '' !== $url ) {
			$body .= '<p><a href="' . esc_url( $url ) . '">' . esc_html__( 'Check the receipt on the Tax Administration website', 'solve-rs-fiskalizacija' ) . '</a></p>';
		}
		if ( $demo ) {
			$body .= '<p><em>' . esc_html__( 'This is a test receipt (demo), not a real fiscal receipt.', 'solve-rs-fiskalizacija' ) . '</em></p>';
		}
		$mailer  = WC()->mailer();
		/* translators: 1: order number, 2: shop name. */
		$subject = sprintf( __( 'Fiscal receipt for order %1$s — %2$s', 'solve-rs-fiskalizacija' ), $number, $site );
		$message = $mailer->wrap_message( __( 'Your fiscal receipt', 'solve-rs-fiskalizacija' ), $body );
		$ok      = $mailer->send( $to, $subject, $message, "Content-Type: text/html\r\n", $files );
		if ( ! $ok ) {
			return array(
				'ok'    => false,
				'error' => __( 'The email could not be sent (check the site’s email settings).', 'solve-rs-fiskalizacija' ),
			);
		}
		$order->update_meta_data( self::META_SENT, gmdate( 'c' ) );
		/* translators: %s: customer email address. */
		$order->add_order_note( sprintf( __( 'Fiscal receipt (PDF) sent to the customer: %s', 'solve-rs-fiskalizacija' ), $to ) );
		$order->save();
		return array(
			'ok'    => true,
			'error' => '',
		);
	}

	/**
	 * “Send the fiscal receipt to the customer” in the order actions list.
	 *
	 * @param array         $actions Actions.
	 * @param WC_Order|null $order   Order.
	 * @return array
	 */
	public static function order_actions( $actions, $order = null ) {
		if ( $order instanceof WC_Order && '' !== self::pfr_of( $order, 'receipt' ) ) {
			$actions['solve_rs_fisk_send_receipt'] = __( 'Send the fiscal receipt to the customer (PDF)', 'solve-rs-fiskalizacija' );
		}
		return $actions;
	}

	/**
	 * Order action handler.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_action_send( $order ) {
		$result = self::send( $order );
		if ( ! $result['ok'] ) {
			/* translators: %s: reason. */
			$order->add_order_note( sprintf( __( 'Fiscal receipt was not sent to the customer: %s', 'solve-rs-fiskalizacija' ), $result['error'] ) );
		}
	}

	/**
	 * Button in the order box (a link — the box sits inside the order form).
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function send_url( $order ) {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action'   => 'solve_rs_fisk_send_pdf',
					'order_id' => $order->get_id(),
				),
				admin_url( 'admin-post.php' )
			),
			'solve_rs_fisk_send_pdf_' . $order->get_id()
		);
	}

	/**
	 * Handles the order box button.
	 */
	public static function handle_send() {
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0;
		check_admin_referer( 'solve_rs_fisk_send_pdf_' . $order_id );
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'solve-rs-fiskalizacija' ) );
		}
		$order = wc_get_order( $order_id );
		if ( $order instanceof WC_Order ) {
			self::order_action_send( $order );
		}
		wp_safe_redirect( $order instanceof WC_Order ? $order->get_edit_order_url() : admin_url() );
		exit;
	}

	/**
	 * Attaches the stored PDF to the WooCommerce customer emails.
	 *
	 * @param array  $attachments Files.
	 * @param string $email_id    Email ID.
	 * @param mixed  $object      Email object (the order).
	 * @return array
	 */
	public static function attach( $attachments, $email_id, $object ) {
		if ( ! $object instanceof WC_Order || 'yes' !== Solve_Rs_Fisk_Settings::get( 'pdf_attach' ) ) {
			return $attachments;
		}
		$map = array(
			'customer_completed_order'  => 'receipt',
			'customer_processing_order' => 'receipt',
			'customer_invoice'          => 'receipt',
			'customer_refunded_order'   => 'refund',
		);
		if ( isset( $map[ $email_id ] ) ) {
			$path = self::file_path( $object, $map[ $email_id ] );
			if ( $path ) {
				$attachments   = is_array( $attachments ) ? $attachments : array();
				$attachments[] = $path;
			}
		}
		return $attachments;
	}

	/**
	 * Removes the PDFs of a deleted order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function delete_files( $order_id ) {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		foreach ( self::KINDS as $kind ) {
			$path = self::file_path( $order, $kind );
			if ( $path ) {
				wp_delete_file( $path );
			}
		}
	}

	/**
	 * Classic order storage: deleting the order post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function delete_files_for_post( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::delete_files( $post_id );
		}
	}
}
