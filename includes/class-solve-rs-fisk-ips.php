<?php
/**
 * IPS QR payment: the QR code from Solve.rs on the thank-you page, on the order page and in the
 * order email, and “paid” when the payment reaches the bank statement in Solve.rs.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * IPS QR payment (with or without a pro forma invoice).
 */
final class Solve_Rs_Fisk_Ips {

	const GATEWAY    = 'solve_rs_ips';
	const ACTION     = 'solve_rs_fisk_fetch_ips';
	const META_DATA  = '_solve_ips';
	const META_FILE  = '_solve_ips_qr_file';
	const META_ERROR = '_solve_ips_error';

	/** Seconds before each new try while the QR code cannot be made yet. */
	const BACKOFF = array( 30, 120, 600, 1800 );

	/**
	 * Hooks.
	 */
	public static function init() {
		add_filter( 'woocommerce_payment_gateways', array( __CLASS__, 'register' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( __CLASS__, 'register_block' ) );
		add_action( 'woocommerce_thankyou_' . self::GATEWAY, array( __CLASS__, 'thankyou' ), 5, 1 );
		add_action( 'woocommerce_email_before_order_table', array( __CLASS__, 'email' ), 10, 4 );
		add_action( self::ACTION, array( __CLASS__, 'fetch_job' ), 10, 2 );
		add_action( 'admin_post_solve_rs_fisk_ips_qr', array( __CLASS__, 'image' ) );
		add_action( 'admin_post_nopriv_solve_rs_fisk_ips_qr', array( __CLASS__, 'image' ) );
		add_action( 'woocommerce_before_delete_order', array( __CLASS__, 'delete_file' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'delete_file_for_post' ) );
	}

	/**
	 * Adds the payment method to WooCommerce.
	 *
	 * @param string[] $gateways Gateway classes.
	 * @return string[]
	 */
	public static function register( $gateways ) {
		if ( class_exists( 'Solve_Rs_Fisk_Gateway' ) ) {
			$gateways[] = 'Solve_Rs_Fisk_Gateway';
		}
		return $gateways;
	}

	/**
	 * Block checkout: the same payment method.
	 *
	 * @param \Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry $registry Registry.
	 */
	public static function register_block( $registry ) {
		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}
		require_once SOLVE_RS_FISK_DIR . 'includes/class-solve-rs-fisk-gateway-blocks.php';
		$registry->register( new Solve_Rs_Fisk_Gateway_Blocks() );
	}

	/**
	 * Gateway option name (WooCommerce keeps the gateway settings there).
	 *
	 * @return string
	 */
	public static function option_name() {
		return 'woocommerce_' . self::GATEWAY . '_settings';
	}

	/**
	 * Whether IPS payment is turned on.
	 *
	 * @return bool
	 */
	public static function enabled() {
		$settings = get_option( self::option_name(), array() );
		return is_array( $settings ) && isset( $settings['enabled'] ) && 'yes' === $settings['enabled'];
	}

	/**
	 * Turns IPS payment on or off (the same switch as WooCommerce → Settings → Payments).
	 *
	 * @param bool $on On.
	 */
	public static function set_enabled( $on ) {
		$settings            = get_option( self::option_name(), array() );
		$settings            = is_array( $settings ) ? $settings : array();
		$settings['enabled'] = $on ? 'yes' : 'no';
		update_option( self::option_name(), $settings );
	}

	/**
	 * With a pro forma invoice (Solve.rs makes it and emails it) or with the QR code only.
	 *
	 * @return string proforma|direct
	 */
	public static function mode() {
		return 'direct' === Solve_Rs_Fisk_Settings::get( 'ips_mode' ) ? 'direct' : 'proforma';
	}

	/**
	 * Gets the QR code and payment details of the order from Solve.rs and keeps them on the order.
	 *
	 * @param WC_Order $order Order.
	 * @return bool
	 */
	public static function fetch( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return false;
		}
		$path   = '/api/v1/orders/' . rawurlencode( (string) $order->get_id() ) . '/ips';
		$result = Solve_Rs_Fisk_Api::request( 'GET', $path, null, 10 );
		if ( ! $result['ok'] || ! isset( $result['body']['ips'] ) || ! is_array( $result['body']['ips'] ) ) {
			$order->update_meta_data( self::META_ERROR, sanitize_text_field( (string) $result['error'] ) );
			$order->save();
			return false;
		}
		$ips  = $result['body']['ips'];
		$text = function ( $value ) {
			return is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		};
		$data = array(
			'mode'         => isset( $ips['mode'] ) && 'direct' === $ips['mode'] ? 'direct' : 'proforma',
			'recipient'    => isset( $ips['recipient']['name'] ) ? $text( $ips['recipient']['name'] ) : '',
			'account'      => isset( $ips['recipient']['account'] ) ? $text( $ips['recipient']['account'] ) : '',
			'amount'       => isset( $ips['amount'] ) && is_numeric( $ips['amount'] ) ? (float) $ips['amount'] : 0.0,
			'payment_code' => isset( $ips['payment_code'] ) ? $text( $ips['payment_code'] ) : '',
			'purpose'      => isset( $ips['purpose'] ) ? $text( $ips['purpose'] ) : '',
			'reference'    => isset( $ips['reference']['display'] ) ? $text( $ips['reference']['display'] ) : '',
		);
		if ( ! empty( $ips['proforma'] ) && is_array( $ips['proforma'] ) ) {
			Solve_Rs_Fisk_Orders::save_proforma( $order, $ips['proforma'] );
		}
		$order->update_meta_data( self::META_DATA, $data );
		$order->delete_meta_data( self::META_ERROR );
		$png = Solve_Rs_Fisk_Api::download( $path . '?format=png', 'image/png', 10 );
		if ( $png['ok'] && 0 === strpos( $png['body'], "\x89PNG" ) && strlen( $png['body'] ) < 512000 ) {
			self::store( $order, $png['body'] );
		}
		$order->save();
		return true;
	}

	/**
	 * Tries again in the background (the order may not have reached Solve.rs yet).
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Try number (0 = first).
	 */
	public static function schedule( $order_id, $attempt = 0 ) {
		$attempt = (int) $attempt;
		if ( $attempt >= count( self::BACKOFF ) || ! function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$args = array(
			'order_id' => (int) $order_id,
			'attempt'  => $attempt,
		);
		if ( ! as_has_scheduled_action( self::ACTION, $args, Solve_Rs_Fisk_Orders::GROUP ) ) {
			as_schedule_single_action( time() + self::BACKOFF[ $attempt ], self::ACTION, $args, Solve_Rs_Fisk_Orders::GROUP );
		}
	}

	/**
	 * Background job.
	 *
	 * @param int $order_id Order ID.
	 * @param int $attempt  Try number.
	 */
	public static function fetch_job( $order_id, $attempt = 0 ) {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order || $order->is_paid() || self::data( $order ) ) {
			return;
		}
		if ( ! self::fetch( $order ) ) {
			self::schedule( $order->get_id(), (int) $attempt + 1 );
		}
	}

	/**
	 * Payment details kept on the order (empty when there are none yet).
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	public static function data( $order ) {
		$data = $order->get_meta( self::META_DATA );
		return is_array( $data ) && ! empty( $data['account'] ) ? $data : array();
	}

	/**
	 * Saves the QR code picture next to the receipt PDFs (closed folder, random file name).
	 *
	 * @param WC_Order $order Order.
	 * @param string   $png   PNG bytes.
	 */
	private static function store( $order, $png ) {
		$fs  = Solve_Rs_Fisk_Pdf::fs();
		$dir = Solve_Rs_Fisk_Pdf::dir();
		if ( ! $fs || ! $dir ) {
			return;
		}
		$old  = self::file_path( $order );
		$name = sanitize_file_name( 'ips-' . $order->get_order_number() ) . '-' . wp_generate_password( 24, false ) . '.png';
		if ( ! $fs->put_contents( $dir . '/' . $name, $png, FS_CHMOD_FILE ) ) {
			return;
		}
		if ( $old ) {
			wp_delete_file( $old );
		}
		$order->update_meta_data( self::META_FILE, $name );
	}

	/**
	 * Full path of the QR code picture, or null.
	 *
	 * @param WC_Order $order Order.
	 * @return string|null
	 */
	public static function file_path( $order ) {
		$name = (string) $order->get_meta( self::META_FILE );
		if ( '' === $name || ! preg_match( '/^[A-Za-z0-9._-]+\.png$/', $name ) ) {
			return null;
		}
		$uploads = wp_upload_dir( null, false );
		$path    = trailingslashit( $uploads['basedir'] ) . Solve_Rs_Fisk_Pdf::DIR . '/' . $name;
		return file_exists( $path ) ? $path : null;
	}

	/**
	 * Address of the QR code picture for the customer (with the order key, like the order link).
	 *
	 * @param WC_Order $order Order.
	 * @return string
	 */
	public static function image_url( $order ) {
		return add_query_arg(
			array(
				'action' => 'solve_rs_fisk_ips_qr',
				'order'  => $order->get_id(),
				'key'    => $order->get_order_key(),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Streams the QR code picture to the shop staff or to the order's customer.
	 */
	public static function image() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only picture, allowed by capability, the customer's own order or the order key.
		$order_id = isset( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		$key      = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$order = $order_id ? wc_get_order( $order_id ) : null;
		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'The QR code was not found.', 'solve-rs-fiskalizacija' ), '', array( 'response' => 404 ) );
		}
		$staff = current_user_can( 'edit_shop_orders' );
		$own   = is_user_logged_in() && (int) $order->get_customer_id() === get_current_user_id();
		if ( ! $staff && ! $own && ! ( '' !== $key && hash_equals( (string) $order->get_order_key(), $key ) ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'solve-rs-fiskalizacija' ), '', array( 'response' => 403 ) );
		}
		$path = self::file_path( $order );
		$fs   = Solve_Rs_Fisk_Pdf::fs();
		if ( ! $path || ! $fs ) {
			wp_die( esc_html__( 'The QR code was not found.', 'solve-rs-fiskalizacija' ), '', array( 'response' => 404 ) );
		}
		nocache_headers();
		header( 'Content-Type: image/png' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $fs->get_contents( $path ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary PNG file.
		exit;
	}

	/**
	 * Thank-you page of an IPS order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function thankyou( $order_id ) {
		$order = wc_get_order( (int) $order_id );
		if ( $order instanceof WC_Order ) {
			self::render( $order );
		}
	}

	/**
	 * Order email to the customer (on hold / new order): the QR code and payment details.
	 *
	 * @param WC_Order $order         Order.
	 * @param bool     $sent_to_admin Whether the email goes to the shop.
	 * @param bool     $plain_text    Plain-text email.
	 * @param WC_Email $email         Email object.
	 */
	public static function email( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		unset( $email );
		if ( $sent_to_admin || ! $order instanceof WC_Order || self::GATEWAY !== $order->get_payment_method() || $order->is_paid() ) {
			return;
		}
		self::render( $order, (bool) $plain_text, true );
	}

	/**
	 * The QR code and payment details for the customer.
	 *
	 * @param WC_Order $order      Order.
	 * @param bool     $plain_text Plain-text email.
	 * @param bool     $in_email   In an email (no “refresh the page”).
	 */
	public static function render( $order, $plain_text = false, $in_email = false ) {
		if ( self::GATEWAY !== $order->get_payment_method() || $order->is_paid() || in_array( $order->get_status(), array( 'cancelled', 'refunded', 'failed' ), true ) ) {
			return;
		}
		$d            = self::data( $order );
		$proforma     = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_PROFORMA );
		$proforma_url = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_PROFORMA_URL );
		$has_image    = null !== self::file_path( $order );
		$rows         = $d ? array(
			__( 'Recipient', 'solve-rs-fiskalizacija' )         => $d['recipient'],
			__( 'Account', 'solve-rs-fiskalizacija' )           => $d['account'],
			__( 'Amount', 'solve-rs-fiskalizacija' )            => number_format( (float) $d['amount'], 2, ',', '.' ) . ' RSD',
			__( 'Payment reference', 'solve-rs-fiskalizacija' ) => $d['reference'],
			__( 'Purpose', 'solve-rs-fiskalizacija' )           => $d['purpose'],
		) : array();
		$intro = __( 'Scan the QR code in your banking app (IPS Skeniraj): the amount, account and payment reference fill in by themselves. We ship the order when the payment arrives.', 'solve-rs-fiskalizacija' );
		if ( $plain_text ) {
			echo "\n" . esc_html__( 'Pay with IPS QR', 'solve-rs-fiskalizacija' ) . "\n" . esc_html( $intro ) . "\n";
			foreach ( $rows as $label => $value ) {
				echo esc_html( $label ) . ': ' . esc_html( $value ) . "\n";
			}
			if ( '' !== $proforma_url ) {
				/* translators: %s: pro forma invoice number. */
				echo esc_html( sprintf( __( 'Pro forma invoice %s', 'solve-rs-fiskalizacija' ), $proforma ) ) . ': ' . esc_url( $proforma_url ) . "\n";
			}
			if ( $has_image ) {
				echo esc_html__( 'QR code', 'solve-rs-fiskalizacija' ) . ': ' . esc_url( self::image_url( $order ) ) . "\n";
			}
			echo "\n";
			return;
		}
		echo '<section class="solve-rs-ips" style="margin:0 0 1.5em">';
		echo '<h2>' . esc_html__( 'Pay with IPS QR', 'solve-rs-fiskalizacija' ) . '</h2>';
		if ( ! $d ) {
			if ( '' !== $proforma_url ) {
				echo '<p><a href="' . esc_url( $proforma_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html(
					/* translators: %s: pro forma invoice number. */
					sprintf( __( 'Open pro forma invoice %s — it has the IPS QR code', 'solve-rs-fiskalizacija' ), $proforma )
				) . '</a></p>';
			} elseif ( $in_email ) {
				echo '<p>' . esc_html__( 'The IPS QR code for the payment is on your order page:', 'solve-rs-fiskalizacija' ) . ' <a href="' . esc_url( $order->get_view_order_url() ) . '">' . esc_html__( 'Open the order', 'solve-rs-fiskalizacija' ) . '</a></p>';
			} else {
				echo '<p>' . esc_html__( 'The IPS QR code is being prepared. Refresh this page in a minute.', 'solve-rs-fiskalizacija' ) . '</p>';
			}
			echo '</section>';
			return;
		}
		echo '<p>' . esc_html( $intro ) . '</p>';
		if ( $has_image ) {
			echo '<p><img src="' . esc_url( self::image_url( $order ) ) . '" alt="' . esc_attr__( 'IPS QR code', 'solve-rs-fiskalizacija' ) . '" width="220" height="220" style="display:block;width:220px;height:220px;max-width:100%;image-rendering:pixelated" /></p>';
		}
		echo '<table class="woocommerce-table shop_table" style="margin:0 0 1em"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row" style="text-align:left">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table>';
		if ( '' !== $proforma_url ) {
			echo '<p><a href="' . esc_url( $proforma_url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html(
				/* translators: %s: pro forma invoice number. */
				sprintf( __( 'Open pro forma invoice %s', 'solve-rs-fiskalizacija' ), $proforma )
			) . '</a></p>';
		}
		echo '</section>';
	}

	/**
	 * Solve.rs saw the payment on the bank statement (`order.paid`): an IPS order becomes paid.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function paid( $order ) {
		if ( self::GATEWAY !== $order->get_payment_method() ) {
			Solve_Rs_Fisk_Orders::note_once( $order, 'paid', __( 'Solve.rs: the payment for this order arrived on the bank statement.', 'solve-rs-fiskalizacija' ) );
			return;
		}
		if ( $order->is_paid() ) {
			return;
		}
		$order->add_order_note( __( 'The IPS payment arrived on the bank statement in Solve.rs.', 'solve-rs-fiskalizacija' ) );
		$order->payment_complete();
	}

	/**
	 * Removes the QR code picture of a deleted order.
	 *
	 * @param int $order_id Order ID.
	 */
	public static function delete_file( $order_id ) {
		$order = wc_get_order( $order_id );
		$path  = $order instanceof WC_Order ? self::file_path( $order ) : null;
		if ( $path ) {
			wp_delete_file( $path );
		}
	}

	/**
	 * Classic order storage: deleting the order post.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function delete_file_for_post( $post_id ) {
		if ( 'shop_order' === get_post_type( $post_id ) ) {
			self::delete_file( $post_id );
		}
	}
}
