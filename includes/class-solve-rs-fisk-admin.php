<?php
/**
 * Admin: settings page (WooCommerce → Solve.rs) and the Solve.rs box on the order.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings page, connection to Solve.rs and the order box.
 */
final class Solve_Rs_Fisk_Admin {

	/**
	 * Buttons in the narrow order box (side column): the label wraps to more lines and the button
	 * stays inside the box (a WordPress button is single-line with a fixed height by default).
	 */
	const BOX_BUTTON_STYLE = 'display:block;width:100%;box-sizing:border-box;white-space:normal;height:auto;min-height:30px;line-height:1.4;padding:6px 10px;text-align:center';

	const PAGE = 'solve-rs-fiskalizacija';
	const CAP  = 'manage_woocommerce';

	/**
	 * Hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_post_solve_rs_fisk_save', array( __CLASS__, 'handle_save' ) );
		add_action( 'admin_post_solve_rs_fisk_check', array( __CLASS__, 'handle_check' ) );
		add_action( 'admin_post_solve_rs_fisk_catalog', array( __CLASS__, 'handle_catalog' ) );
		add_action( 'admin_post_solve_rs_fisk_disconnect', array( __CLASS__, 'handle_disconnect' ) );
		add_action( 'admin_post_solve_rs_fisk_resend', array( __CLASS__, 'handle_resend' ) );
		add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		add_action( 'admin_notices', array( __CLASS__, 'setup_notice' ) );
	}

	/**
	 * WooCommerce → Solve.rs.
	 */
	public static function menu() {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Solve.rs Fiskalizacija', 'solve-rs-fiskalizacija' ),
			__( 'Solve.rs', 'solve-rs-fiskalizacija' ),
			self::CAP,
			self::PAGE,
			array( __CLASS__, 'render_page' )
		);
		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'help_tabs' ) );
		}
	}

	/**
	 * Solve.rs web app address (for links to its screens).
	 *
	 * @param string $path Path with query, e.g. "/prodavnice".
	 * @return string
	 */
	private static function app_url( $path = '' ) {
		$url = (string) apply_filters( 'solve_rs_fisk_app_url', 'https://invoice.solve.rs' );
		return untrailingslashit( $url ) . $path;
	}

	/**
	 * “Help” tabs on the settings screen: connecting, how receipts are issued, troubleshooting.
	 */
	public static function help_tabs() {
		$screen = get_current_screen();
		if ( ! $screen ) {
			return;
		}
		$tabs = array(
			'solve-rs-connect'  => array(
				__( 'Connecting', 'solve-rs-fiskalizacija' ),
				array(
					__( 'You need a Solve.rs account with the Web shop module. No account yet? Request access at solve.rs.', 'solve-rs-fiskalizacija' ),
					__( 'In Solve.rs open Web shop → Shops → “Connect a shop”, choose “WooCommerce — Solve.rs plugin”, type a name and save.', 'solve-rs-fiskalizacija' ),
					__( 'Solve.rs shows the API key and the webhook secret only once. Paste both on this page and click “Save and connect”. If you lose them, make new ones on the shop card in Solve.rs.', 'solve-rs-fiskalizacija' ),
					__( 'Only orders made after connecting are sent, so older orders are not fiscalized twice.', 'solve-rs-fiskalizacija' ),
				),
			),
			'solve-rs-receipts' => array(
				__( 'How receipts are issued', 'solve-rs-fiskalizacija' ),
				array(
					__( 'Every order is sent to Solve.rs when it is placed and whenever its status changes.', 'solve-rs-fiskalizacija' ),
					__( 'Solve.rs issues the receipt when the order reaches the status you choose there (paid, shipped or completed) — automatically or with one click on “Fiscalize”.', 'solve-rs-fiskalizacija' ),
					__( 'The receipt number and the verification link are saved in the “Fiscal receipt (Solve.rs)” box on the order, on the customer’s order page and in the customer emails. A cancelled or refunded order gets a refund receipt.', 'solve-rs-fiskalizacija' ),
					__( 'The PDF of every receipt is downloaded and kept with the order. “Send the fiscal receipt to the customer” in the box on the order (or in the order actions) emails it to the customer; the customer can also download it from the order page.', 'solve-rs-fiskalizacija' ),
				),
			),
			'solve-rs-problems' => array(
				__( 'Troubleshooting', 'solve-rs-fiskalizacija' ),
				array(
					__( 'Orders do not appear in Solve.rs: click “Check the connection”. Orders are sent in the background and retried automatically when Solve.rs cannot be reached.', 'solve-rs-fiskalizacija' ),
					__( 'The receipt number does not come back to the order: the site must use https, and a security plugin or firewall must allow requests to /wp-json/solve-rs/v1/webhook. “Check the connection” sets the webhook address again.', 'solve-rs-fiskalizacija' ),
					__( 'The product name on the receipt is the one from the site, not from the warehouse: the product is not linked yet — link it in Solve.rs → Web shop → Products.', 'solve-rs-fiskalizacija' ),
				),
			),
		);
		foreach ( $tabs as $id => $tab ) {
			$html = '<ul>';
			foreach ( $tab[1] as $line ) {
				$html .= '<li>' . esc_html( $line ) . '</li>';
			}
			$html .= '</ul>';
			$screen->add_help_tab(
				array(
					'id'      => $id,
					'title'   => $tab[0],
					'content' => $html,
				)
			);
		}
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'More help', 'solve-rs-fiskalizacija' ) . '</strong></p>' .
			'<p><a href="' . esc_url( self::app_url( '/prodavnice?prikaz=uputstvo#wordpress' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Step-by-step guide in Solve.rs', 'solve-rs-fiskalizacija' ) . '</a></p>' .
			'<p><a href="' . esc_url( self::app_url( '/pomoc' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Solve.rs Help', 'solve-rs-fiskalizacija' ) . '</a></p>'
		);
	}

	/**
	 * Reminder on the dashboard and plugins screen until the shop is connected.
	 */
	public static function setup_notice() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || ! in_array( $screen->id, array( 'dashboard', 'plugins' ), true ) || ! current_user_can( self::CAP ) || Solve_Rs_Fisk_Settings::is_configured() ) {
			return;
		}
		echo '<div class="notice notice-info"><p>' . esc_html__( 'Solve.rs Fiskalizacija: connect your shop to issue fiscal receipts for orders.', 'solve-rs-fiskalizacija' ) . ' <a href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Connect', 'solve-rs-fiskalizacija' ) . '</a></p></div>';
	}

	/**
	 * Settings page address.
	 *
	 * @param array $args Query arguments.
	 * @return string
	 */
	private static function page_url( array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Message shown once after a form is sent.
	 *
	 * @param string $type    success|error|info.
	 * @param string $message Text.
	 */
	private static function flash( $type, $message ) {
		set_transient(
			'solve_rs_fisk_flash_' . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Checks the capability and the nonce of a form.
	 *
	 * @param string $action Nonce action.
	 */
	private static function guard( $action ) {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'solve-rs-fiskalizacija' ) );
		}
		check_admin_referer( $action );
	}

	/**
	 * Checks the key with Solve.rs and registers the webhook address of this site.
	 *
	 * @return array{ok: bool, error: string}
	 */
	public static function connect() {
		$check = Solve_Rs_Fisk_Api::request( 'GET', '/api/v1/webhook', null, 15 );
		Solve_Rs_Fisk_Settings::update( array( 'checked_at' => time() ) );
		if ( ! $check['ok'] ) {
			Solve_Rs_Fisk_Settings::update(
				array(
					'shop'       => array(),
					'last_error' => $check['error'],
				)
			);
			return array(
				'ok'    => false,
				'error' => $check['error'],
			);
		}
		$set  = Solve_Rs_Fisk_Api::request( 'PUT', '/api/v1/webhook', array( 'url' => Solve_Rs_Fisk_Settings::webhook_url() ), 15 );
		$shop = ( $set['ok'] && isset( $set['body']['shop'] ) ) ? $set['body']['shop'] : ( isset( $check['body']['shop'] ) ? $check['body']['shop'] : array() );
		Solve_Rs_Fisk_Settings::update(
			array(
				'shop'         => is_array( $shop ) ? $shop : array(),
				'last_error'   => $set['ok'] ? '' : $set['error'],
				'connected_at' => (int) Solve_Rs_Fisk_Settings::get( 'connected_at' ) > 0 ? (int) Solve_Rs_Fisk_Settings::get( 'connected_at' ) : time(),
			)
		);
		return array(
			'ok'    => $set['ok'],
			'error' => $set['error'],
		);
	}

	/**
	 * Shop options (mode, stock, advance…) are changed in Solve.rs: read them again when the
	 * settings page is opened, at most every five minutes.
	 */
	private static function refresh() {
		if ( ! Solve_Rs_Fisk_Settings::is_configured() || time() - (int) Solve_Rs_Fisk_Settings::get( 'checked_at' ) < 300 ) {
			return;
		}
		$check = Solve_Rs_Fisk_Api::request( 'GET', '/api/v1/webhook', null, 8 );
		$patch = array( 'checked_at' => time() );
		if ( $check['ok'] && isset( $check['body']['shop'] ) && is_array( $check['body']['shop'] ) ) {
			$patch['shop']       = $check['body']['shop'];
			$patch['last_error'] = '';
			if ( empty( $check['body']['shop']['webhook_url'] ) || Solve_Rs_Fisk_Settings::webhook_url() !== $check['body']['shop']['webhook_url'] ) {
				$patch['last_error'] = __( 'Solve.rs does not have this site’s webhook address. Click “Check the connection” to set it again.', 'solve-rs-fiskalizacija' );
			}
		} elseif ( Solve_Rs_Fisk_Api::is_temporary( $check ) ) {
			return;
		} else {
			$patch['last_error'] = $check['error'];
		}
		Solve_Rs_Fisk_Settings::update( $patch );
	}

	/**
	 * Save key, secret and options, then connect.
	 */
	public static function handle_save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'solve-rs-fiskalizacija' ) );
		}
		check_admin_referer( 'solve_rs_fisk_save' );
		$key    = isset( $_POST['api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) : '';
		$secret = isset( $_POST['webhook_secret'] ) ? sanitize_text_field( wp_unslash( $_POST['webhook_secret'] ) ) : '';
		$patch  = array(
			'pib_field'      => empty( $_POST['pib_field'] ) ? 'no' : 'yes',
			'stock_check'    => empty( $_POST['stock_check'] ) ? 'no' : 'yes',
			'pdf_attach'     => empty( $_POST['pdf_attach'] ) ? 'no' : 'yes',
			'pdf_auto_email' => empty( $_POST['pdf_auto_email'] ) ? 'no' : 'yes',
			'ips_mode'       => isset( $_POST['ips_mode'] ) && 'direct' === sanitize_key( wp_unslash( $_POST['ips_mode'] ) ) ? 'direct' : 'proforma',
		);
		Solve_Rs_Fisk_Ips::set_enabled( ! empty( $_POST['ips_enabled'] ) );
		if ( '' !== $key ) {
			$patch['api_key'] = $key;
		}
		if ( '' !== $secret ) {
			$patch['webhook_secret'] = $secret;
		}
		Solve_Rs_Fisk_Settings::update( $patch );
		if ( ! Solve_Rs_Fisk_Settings::is_configured() ) {
			self::flash( 'error', __( 'Paste both the API key and the webhook secret from Solve.rs.', 'solve-rs-fiskalizacija' ) );
		} else {
			$result = self::connect();
			self::flash(
				$result['ok'] ? 'success' : 'error',
				$result['ok'] ? __( 'Saved. The shop is connected to Solve.rs.', 'solve-rs-fiskalizacija' ) : $result['error']
			);
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Check the connection again.
	 */
	public static function handle_check() {
		self::guard( 'solve_rs_fisk_check' );
		$result = self::connect();
		self::flash( $result['ok'] ? 'success' : 'error', $result['ok'] ? __( 'The connection works.', 'solve-rs-fiskalizacija' ) : $result['error'] );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Send all products to Solve.rs.
	 */
	public static function handle_catalog() {
		self::guard( 'solve_rs_fisk_catalog' );
		Solve_Rs_Fisk_Catalog::queue_all();
		self::flash( 'success', __( 'Products are being sent to Solve.rs in the background. Link them with the warehouse in Solve.rs → Web shop → Products.', 'solve-rs-fiskalizacija' ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Disconnect: Solve.rs stops sending events here and the key is removed from this site.
	 */
	public static function handle_disconnect() {
		self::guard( 'solve_rs_fisk_disconnect' );
		if ( Solve_Rs_Fisk_Settings::is_configured() ) {
			Solve_Rs_Fisk_Api::request( 'PUT', '/api/v1/webhook', array( 'url' => null ), 15 );
		}
		Solve_Rs_Fisk_Settings::update(
			array(
				'api_key'        => '',
				'webhook_secret' => '',
				'shop'           => array(),
				'last_error'     => '',
			)
		);
		self::flash( 'success', __( 'Disconnected. Orders are no longer sent to Solve.rs.', 'solve-rs-fiskalizacija' ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Send one order again (from the order box).
	 */
	public static function handle_resend() {
		self::guard( 'solve_rs_fisk_resend' );
		$order_id = isset( $_GET['order_id'] ) ? absint( $_GET['order_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- checked in guard() above.
		Solve_Rs_Fisk_Orders::push( $order_id, 0 );
		$order = wc_get_order( $order_id );
		wp_safe_redirect( $order ? $order->get_edit_order_url() : admin_url() );
		exit;
	}

	/**
	 * Labels for Solve.rs values.
	 *
	 * @return array<string, array<string, string>>
	 */
	private static function labels() {
		return array(
			'state'   => array(
				'waiting'   => __( 'Waiting for the order status', 'solve-rs-fiskalizacija' ),
				'ready'     => __( 'Ready to fiscalize in Solve.rs', 'solve-rs-fiskalizacija' ),
				'advance'   => __( 'Advance receipt issued', 'solve-rs-fiskalizacija' ),
				'issued'    => __( 'Receipt issued', 'solve-rs-fiskalizacija' ),
				'failed'    => __( 'Error', 'solve-rs-fiskalizacija' ),
				'skipped'   => __( 'Skipped', 'solve-rs-fiskalizacija' ),
				'cancelled' => __( 'Cancelled', 'solve-rs-fiskalizacija' ),
				'refunded'  => __( 'Refunded', 'solve-rs-fiskalizacija' ),
			),
			'trigger' => array(
				'paid'      => __( 'when paid', 'solve-rs-fiskalizacija' ),
				'shipped'   => __( 'when shipped', 'solve-rs-fiskalizacija' ),
				'completed' => __( 'when completed', 'solve-rs-fiskalizacija' ),
			),
		);
	}

	/**
	 * Settings page.
	 */
	public static function render_page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		self::refresh();
		$s      = Solve_Rs_Fisk_Settings::all();
		$shop   = is_array( $s['shop'] ) ? $s['shop'] : array();
		$labels = self::labels();
		$flash  = get_transient( 'solve_rs_fisk_flash_' . get_current_user_id() );
		delete_transient( 'solve_rs_fisk_flash_' . get_current_user_id() );
		$https = 0 === strpos( Solve_Rs_Fisk_Settings::webhook_url(), 'https://' );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Solve.rs Fiskalizacija', 'solve-rs-fiskalizacija' ); ?></h1>
			<p><?php esc_html_e( 'Fiscal receipts for your orders from the Solve.rs online cash register. The receipt number and the verification link are saved on the order and shown to the customer.', 'solve-rs-fiskalizacija' ); ?></p>

			<?php if ( is_array( $flash ) && ! empty( $flash['message'] ) ) : ?>
				<div class="notice notice-<?php echo esc_attr( 'error' === $flash['type'] ? 'error' : 'success' ); ?> is-dismissible"><p><?php echo esc_html( $flash['message'] ); ?></p></div>
			<?php endif; ?>

			<?php if ( ! $https ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'This site does not use https. Solve.rs sends receipt numbers and stock only to an https address, so orders will be sent but receipts will not come back to the order.', 'solve-rs-fiskalizacija' ); ?></p></div>
			<?php endif; ?>

			<div class="card" style="max-width:760px">
				<h2><?php esc_html_e( 'Connection', 'solve-rs-fiskalizacija' ); ?></h2>
				<?php if ( ! empty( $shop['name'] ) && Solve_Rs_Fisk_Settings::is_configured() ) : ?>
					<p>
						<?php
						printf(
							/* translators: %s: shop name in Solve.rs. */
							esc_html__( 'Connected to the shop “%s” in Solve.rs.', 'solve-rs-fiskalizacija' ),
							esc_html( (string) $shop['name'] )
						);
						?>
					</p>
					<ul style="list-style:disc;padding-left:20px">
						<li>
							<?php
							$trigger = isset( $shop['trigger_stage'], $labels['trigger'][ $shop['trigger_stage'] ] ) ? $labels['trigger'][ $shop['trigger_stage'] ] : '';
							if ( isset( $shop['mode'] ) && 'manual' === $shop['mode'] ) {
								/* translators: %s: when, e.g. "when paid". */
								printf( esc_html__( 'Receipts are issued with one click in Solve.rs, %s.', 'solve-rs-fiskalizacija' ), esc_html( $trigger ) );
							} else {
								/* translators: %s: when, e.g. "when paid". */
								printf( esc_html__( 'Receipts are issued automatically, %s.', 'solve-rs-fiskalizacija' ), esc_html( $trigger ) );
							}
							?>
						</li>
						<li><?php echo ! empty( $shop['stock_sync'] ) ? esc_html__( 'Stock follows the Solve.rs warehouse.', 'solve-rs-fiskalizacija' ) : esc_html__( 'Stock is not synced (turn it on in Solve.rs).', 'solve-rs-fiskalizacija' ); ?></li>
						<?php if ( ! empty( $shop['advance'] ) ) : ?>
							<li><?php esc_html_e( 'Orders paid before shipping get an advance receipt.', 'solve-rs-fiskalizacija' ); ?></li>
						<?php endif; ?>
						<?php if ( ! empty( $shop['proforma'] ) ) : ?>
							<li><?php esc_html_e( 'Bank transfer orders get a pro forma invoice with an IPS QR code.', 'solve-rs-fiskalizacija' ); ?></li>
						<?php endif; ?>
						<?php if ( ! empty( $shop['site_sync'] ) ) : ?>
							<li><?php esc_html_e( 'Two-way sync: stock, prices and SKUs you change here are sent to Solve.rs, and changes made in Solve.rs come back here. The site is the main source.', 'solve-rs-fiskalizacija' ); ?></li>
						<?php endif; ?>
						<?php if ( Solve_Rs_Fisk_Ips::enabled() ) : ?>
							<li><?php echo 'direct' === Solve_Rs_Fisk_Ips::mode() ? esc_html__( 'IPS payment is on: the customer gets an IPS QR code on the thank-you page and in the order email.', 'solve-rs-fiskalizacija' ) : esc_html__( 'IPS payment is on: the customer gets a pro forma invoice with an IPS QR code.', 'solve-rs-fiskalizacija' ); ?></li>
						<?php endif; ?>
						<?php if ( ! empty( $shop['paused'] ) ) : ?>
							<li><strong><?php esc_html_e( 'The shop is paused in Solve.rs.', 'solve-rs-fiskalizacija' ); ?></strong></li>
						<?php endif; ?>
					</ul>
					<p class="description"><?php esc_html_e( 'These options are changed in Solve.rs → Web shop → Shops.', 'solve-rs-fiskalizacija' ); ?></p>
					<h3><?php esc_html_e( 'Next steps', 'solve-rs-fiskalizacija' ); ?></h3>
					<ol>
						<li><?php esc_html_e( 'Choose when the receipt is issued — when the order is paid, shipped or completed, automatically or with one click — on the shop card in Solve.rs → Web shop → Shops.', 'solve-rs-fiskalizacija' ); ?></li>
						<li><?php esc_html_e( 'Optional: click “Send products to Solve.rs” below and link them with the warehouse in Solve.rs → Web shop → Products. Then the receipt uses the warehouse product, and stock can follow the warehouse.', 'solve-rs-fiskalizacija' ); ?></li>
						<li><?php esc_html_e( 'Place a test order: it appears in Solve.rs → Web shop → Orders. After the receipt is issued, the order here shows the receipt number and the verification link in the “Fiscal receipt (Solve.rs)” box.', 'solve-rs-fiskalizacija' ); ?></li>
					</ol>
					<p><a class="button" href="<?php echo esc_url( self::app_url( '/prodavnice?prikaz=prodavnice' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open the shop in Solve.rs', 'solve-rs-fiskalizacija' ); ?></a></p>
				<?php else : ?>
					<p><?php esc_html_e( 'Connecting takes three steps:', 'solve-rs-fiskalizacija' ); ?></p>
					<ol>
						<li>
							<strong><?php esc_html_e( 'Open Solve.rs.', 'solve-rs-fiskalizacija' ); ?></strong>
							<?php esc_html_e( 'Go to Web shop → Shops and click “Connect a shop”.', 'solve-rs-fiskalizacija' ); ?>
							<br /><a class="button button-primary" style="margin:6px 0" href="<?php echo esc_url( self::app_url( '/prodavnice?prikaz=prodavnice' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Solve.rs', 'solve-rs-fiskalizacija' ); ?></a>
							<br /><span class="description"><?php esc_html_e( 'You need a Solve.rs account with the Web shop module. No account yet? Request access at solve.rs.', 'solve-rs-fiskalizacija' ); ?></span>
						</li>
						<li>
							<strong><?php esc_html_e( 'Choose “WooCommerce — Solve.rs plugin”.', 'solve-rs-fiskalizacija' ); ?></strong>
							<?php esc_html_e( 'Type a name (for example the site address — it is printed on the receipt) and save. Solve.rs shows the API key and the webhook secret only once — copy both.', 'solve-rs-fiskalizacija' ); ?>
						</li>
						<li>
							<strong><?php esc_html_e( 'Paste them below and click “Save and connect”.', 'solve-rs-fiskalizacija' ); ?></strong>
							<?php esc_html_e( 'The webhook address is set in Solve.rs automatically. When this box says “Connected to the shop …”, you are done.', 'solve-rs-fiskalizacija' ); ?>
						</li>
					</ol>
					<p class="description"><?php esc_html_e( 'Only orders made after connecting are sent, so older orders are not fiscalized twice. More help: the “Help” tab at the top right of this page.', 'solve-rs-fiskalizacija' ); ?></p>
				<?php endif; ?>
				<?php if ( '' !== (string) $s['last_error'] ) : ?>
					<p style="color:#b32d2e"><?php echo esc_html( (string) $s['last_error'] ); ?></p>
				<?php endif; ?>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="solve_rs_fisk_save" />
				<?php wp_nonce_field( 'solve_rs_fisk_save' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="solve-rs-api-key"><?php esc_html_e( 'API key', 'solve-rs-fiskalizacija' ); ?></label></th>
						<td>
							<input type="password" id="solve-rs-api-key" name="api_key" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( '' !== $s['api_key'] ? substr( (string) $s['api_key'], 0, 10 ) . '…' : 'kasa_…' ); ?>" />
							<?php if ( '' !== $s['api_key'] ) : ?>
								<p class="description"><?php esc_html_e( 'Saved. Leave empty to keep it.', 'solve-rs-fiskalizacija' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="solve-rs-secret"><?php esc_html_e( 'Webhook secret', 'solve-rs-fiskalizacija' ); ?></label></th>
						<td>
							<input type="password" id="solve-rs-secret" name="webhook_secret" class="regular-text" autocomplete="off" placeholder="<?php echo esc_attr( '' !== $s['webhook_secret'] ? 'whsec_…' : '' ); ?>" />
							<?php if ( '' !== $s['webhook_secret'] ) : ?>
								<p class="description"><?php esc_html_e( 'Saved. Leave empty to keep it.', 'solve-rs-fiskalizacija' ); ?></p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Checkout', 'solve-rs-fiskalizacija' ); ?></th>
						<td>
							<label><input type="checkbox" name="pib_field" value="1" <?php checked( 'yes', $s['pib_field'] ); ?> /> <?php esc_html_e( 'Company tax number (PIB) field, so companies get a receipt with their tax number', 'solve-rs-fiskalizacija' ); ?></label><br />
							<label><input type="checkbox" name="stock_check" value="1" <?php checked( 'yes', $s['stock_check'] ); ?> /> <?php esc_html_e( 'Check stock in Solve.rs before the order is placed (for products linked with the warehouse)', 'solve-rs-fiskalizacija' ); ?></label>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'IPS payment', 'solve-rs-fiskalizacija' ); ?></th>
						<td>
							<label><input type="checkbox" name="ips_enabled" value="1" <?php checked( Solve_Rs_Fisk_Ips::enabled() ); ?> /> <?php esc_html_e( 'Enable IPS payment', 'solve-rs-fiskalizacija' ); ?></label>
							<p class="description"><?php esc_html_e( 'A payment method at checkout: the customer scans an IPS QR code in a banking app. The money goes to your bank account from Solve.rs (company settings), and when the payment reaches the bank statement in Solve.rs, the order becomes paid and gets its fiscal receipt. Prices must be in dinars (RSD).', 'solve-rs-fiskalizacija' ); ?></p>
							<fieldset style="margin-top:6px">
								<label><input type="radio" name="ips_mode" value="proforma" <?php checked( 'proforma', Solve_Rs_Fisk_Ips::mode() ); ?> /> <?php esc_html_e( 'With a pro forma invoice — Solve.rs makes a pro forma invoice with the IPS QR code and emails it to the customer', 'solve-rs-fiskalizacija' ); ?></label><br />
								<label><input type="radio" name="ips_mode" value="direct" <?php checked( 'direct', Solve_Rs_Fisk_Ips::mode() ); ?> /> <?php esc_html_e( 'QR code only — on the thank-you page and in the order email, with a payment reference tied to the order', 'solve-rs-fiskalizacija' ); ?></label>
							</fieldset>
							<p class="description"><?php esc_html_e( 'The title and description at checkout are changed in WooCommerce → Settings → Payments → IPS QR (Solve.rs).', 'solve-rs-fiskalizacija' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Receipt PDF', 'solve-rs-fiskalizacija' ); ?></th>
						<td>
							<p class="description" style="margin-top:0"><?php esc_html_e( 'The PDF of every fiscal receipt is downloaded from Solve.rs and kept with the order: you and the customer can open it, and you can send it from the order (“Send the fiscal receipt to the customer”).', 'solve-rs-fiskalizacija' ); ?></p>
							<label><input type="checkbox" name="pdf_attach" value="1" <?php checked( 'yes', $s['pdf_attach'] ); ?> /> <?php esc_html_e( 'Attach the receipt PDF to the WooCommerce emails to the customer (when it is already here)', 'solve-rs-fiskalizacija' ); ?></label><br />
							<label><input type="checkbox" name="pdf_auto_email" value="1" <?php checked( 'yes', $s['pdf_auto_email'] ); ?> /> <?php esc_html_e( 'Email the receipt PDF to the customer as soon as the receipt is issued', 'solve-rs-fiskalizacija' ); ?></label>
							<p class="description"><?php esc_html_e( 'Leave the last option off if Solve.rs already emails the receipt to the customer (shop card in Solve.rs), so the customer does not get it twice.', 'solve-rs-fiskalizacija' ); ?></p>
						</td>
					</tr>
					<tr>
						<th scope="row"><?php esc_html_e( 'Webhook address', 'solve-rs-fiskalizacija' ); ?></th>
						<td><code><?php echo esc_html( Solve_Rs_Fisk_Settings::webhook_url() ); ?></code><p class="description"><?php esc_html_e( 'Solve.rs sends receipt numbers, refunds and stock here. It is set automatically when you save.', 'solve-rs-fiskalizacija' ); ?></p></td>
					</tr>
				</table>
				<?php submit_button( __( 'Save and connect', 'solve-rs-fiskalizacija' ) ); ?>
			</form>

			<?php if ( Solve_Rs_Fisk_Settings::is_configured() ) : ?>
				<h2><?php esc_html_e( 'Tools', 'solve-rs-fiskalizacija' ); ?></h2>
				<p>
					<?php self::button( 'solve_rs_fisk_check', __( 'Check the connection', 'solve-rs-fiskalizacija' ) ); ?>
					<?php self::button( 'solve_rs_fisk_catalog', __( 'Send products to Solve.rs', 'solve-rs-fiskalizacija' ) ); ?>
					<?php self::button( 'solve_rs_fisk_disconnect', __( 'Disconnect', 'solve-rs-fiskalizacija' ), true ); ?>
				</p>
				<p class="description"><?php esc_html_e( 'Products are sent so they can be linked with the warehouse in Solve.rs; then the receipt uses the warehouse product and stock follows sales. Saved products and the products of every new order are sent by themselves; the “Sync” button in Solve.rs does the same as this button.', 'solve-rs-fiskalizacija' ); ?></p>
				<?php if ( (int) $s['catalog_sent_at'] > 0 ) : ?>
					<p class="description">
						<?php
						/* translators: %s: date and time. */
						echo esc_html( sprintf( __( 'All products last sent: %s', 'solve-rs-fiskalizacija' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $s['catalog_sent_at'] ) ) );
						?>
					</p>
				<?php endif; ?>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Small form with one button.
	 *
	 * @param string $action Admin-post action.
	 * @param string $label  Button text.
	 * @param bool   $danger Red button.
	 */
	private static function button( $action, $label, $danger = false ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:8px">
			<input type="hidden" name="action" value="<?php echo esc_attr( $action ); ?>" />
			<?php wp_nonce_field( $action ); ?>
			<button type="submit" class="button<?php echo $danger ? ' button-link-delete' : ''; ?>"><?php echo esc_html( $label ); ?></button>
		</form>
		<?php
	}

	/**
	 * Solve.rs box on the order screen (classic orders and HPOS).
	 */
	public static function meta_box() {
		$screen = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		add_meta_box( 'solve-rs-fiscal', __( 'Fiscal receipt (Solve.rs)', 'solve-rs-fiskalizacija' ), array( __CLASS__, 'render_meta_box' ), $screen, 'side', 'high' );
	}

	/**
	 * Order box content.
	 *
	 * @param WP_Post|WC_Order $post_or_order Order or its post.
	 */
	public static function render_meta_box( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$labels = self::labels();
		$d      = Solve_Rs_Fisk_Display::data( $order );
		$state  = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_STATE );
		$error  = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_ERROR );
		$sync   = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_SYNC_ERROR );
		$adv    = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_ADVANCE_PFR );
		$advurl = (string) $order->get_meta( Solve_Rs_Fisk_Orders::META_ADVANCE_URL );

		if ( ! Solve_Rs_Fisk_Orders::should_sync( $order ) && '' === $d['pfr'] ) {
			echo '<p>' . esc_html__( 'This order is not sent to Solve.rs (made before the shop was connected, or the plugin is not connected).', 'solve-rs-fiskalizacija' ) . '</p>';
			return;
		}
		if ( '' !== $state && isset( $labels['state'][ $state ] ) ) {
			echo '<p><strong>' . esc_html( $labels['state'][ $state ] ) . '</strong></p>';
		} elseif ( '' === $d['pfr'] ) {
			echo '<p>' . esc_html__( 'Not sent to Solve.rs yet.', 'solve-rs-fiskalizacija' ) . '</p>';
		}
		if ( '' !== $d['pfr'] ) {
			echo '<p>' . esc_html__( 'Receipt (PFR):', 'solve-rs-fiskalizacija' ) . '<br /><code>' . esc_html( $d['pfr'] ) . '</code>';
			if ( $d['demo'] ) {
				echo ' <span style="color:#996800">' . esc_html__( 'Demo — not a real receipt', 'solve-rs-fiskalizacija' ) . '</span>';
			}
			echo '</p>';
			if ( '' !== $d['url'] ) {
				echo '<p><a href="' . esc_url( $d['url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Check on the Tax Administration website', 'solve-rs-fiskalizacija' ) . '</a></p>';
			}
			$has_pdf = null !== Solve_Rs_Fisk_Pdf::file_path( $order, 'receipt' );
			echo '<p><a href="' . esc_url( Solve_Rs_Fisk_Pdf::url( $order, 'receipt' ) ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $has_pdf ? __( 'Open the receipt PDF', 'solve-rs-fiskalizacija' ) : __( 'Get the receipt PDF from Solve.rs', 'solve-rs-fiskalizacija' ) ) . '</a></p>';
			echo '<p><a class="button button-primary" style="' . esc_attr( self::BOX_BUTTON_STYLE ) . '" href="' . esc_url( Solve_Rs_Fisk_Pdf::send_url( $order ) ) . '">' . esc_html__( 'Send the fiscal receipt to the customer', 'solve-rs-fiskalizacija' ) . '</a></p>';
			$sent = (string) $order->get_meta( Solve_Rs_Fisk_Pdf::META_SENT );
			if ( '' !== $sent ) {
				/* translators: %s: date and time. */
				echo '<p class="description">' . esc_html( sprintf( __( 'Sent to the customer: %s', 'solve-rs-fiskalizacija' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $sent ) ) ) ) . '</p>';
			}
			$pdf_error = (string) $order->get_meta( Solve_Rs_Fisk_Pdf::META_FAIL );
			if ( '' !== $pdf_error && ! $has_pdf ) {
				/* translators: %s: error message. */
				echo '<p style="color:#b32d2e">' . esc_html( sprintf( __( 'Receipt PDF: %s', 'solve-rs-fiskalizacija' ), $pdf_error ) ) . '</p>';
			}
		}
		if ( '' !== $adv ) {
			echo '<p>' . esc_html__( 'Advance receipt:', 'solve-rs-fiskalizacija' ) . ' ';
			echo '' !== $advurl ? '<a href="' . esc_url( $advurl ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $adv ) . '</a>' : esc_html( $adv );
			echo ' · <a href="' . esc_url( Solve_Rs_Fisk_Pdf::url( $order, 'advance' ) ) . '" target="_blank" rel="noopener noreferrer">PDF</a>';
			echo '</p>';
		}
		if ( '' !== $d['refund'] ) {
			echo '<p>' . esc_html__( 'Refund receipt:', 'solve-rs-fiskalizacija' ) . ' ';
			echo '' !== $d['refund_url'] ? '<a href="' . esc_url( $d['refund_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $d['refund'] ) . '</a>' : esc_html( $d['refund'] );
			echo ' · <a href="' . esc_url( Solve_Rs_Fisk_Pdf::url( $order, 'refund' ) ) . '" target="_blank" rel="noopener noreferrer">PDF</a>';
			echo '</p>';
		}
		$ips = Solve_Rs_Fisk_Ips::data( $order );
		if ( $ips && ! empty( $ips['reference'] ) ) {
			echo '<p>' . esc_html__( 'IPS payment reference:', 'solve-rs-fiskalizacija' ) . '<br /><code>' . esc_html( $ips['reference'] ) . '</code></p>';
		}
		if ( '' !== $d['proforma'] ) {
			echo '<p>' . esc_html__( 'Pro forma invoice:', 'solve-rs-fiskalizacija' ) . ' ';
			echo '' !== $d['proforma_url'] ? '<a href="' . esc_url( $d['proforma_url'] ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $d['proforma'] ) . '</a>' : esc_html( $d['proforma'] );
			echo '</p>';
		}
		if ( '' !== $error ) {
			echo '<p style="color:#b32d2e">' . esc_html( $error ) . '</p>';
		}
		if ( '' !== $sync ) {
			/* translators: %s: error message. */
			echo '<p style="color:#b32d2e">' . esc_html( sprintf( __( 'Not delivered to Solve.rs: %s', 'solve-rs-fiskalizacija' ), $sync ) ) . '</p>';
		}
		if ( Solve_Rs_Fisk_Settings::is_configured() ) {
			$url = wp_nonce_url(
				add_query_arg(
					array(
						'action'   => 'solve_rs_fisk_resend',
						'order_id' => $order->get_id(),
					),
					admin_url( 'admin-post.php' )
				),
				'solve_rs_fisk_resend'
			);
			echo '<p><a class="button" style="' . esc_attr( self::BOX_BUTTON_STYLE ) . '" href="' . esc_url( $url ) . '">' . esc_html__( 'Send to Solve.rs again', 'solve-rs-fiskalizacija' ) . '</a></p>';
		}
	}
}
