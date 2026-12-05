<?php
/**
 * Checkout: company tax number (PIB) for a receipt with the buyer ID, and an optional live
 * stock check in Solve.rs before the order is placed.
 *
 * @package SolveRsFiskalizacija
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checkout fields and checks (classic and block checkout).
 */
final class Solve_Rs_Fisk_Checkout {

	/** Order meta of the classic checkout field (`billing_pib`). */
	const META_PIB = '_billing_pib';

	/** Field ID in the block checkout. */
	const BLOCK_FIELD = 'solve-rs-fiskalizacija/pib';

	/** 1.0.4: buyer type (individual / company) and company registration number (MB). */
	const META_TYPE        = '_billing_customer_type';
	const META_MB          = '_billing_mb';
	const BLOCK_TYPE_FIELD = 'solve-rs-fiskalizacija/customer-type';
	const BLOCK_MB_FIELD   = 'solve-rs-fiskalizacija/mb';

	/**
	 * Hooks.
	 */
	public static function init() {
		if ( 'yes' === Solve_Rs_Fisk_Settings::get( 'pib_field' ) ) {
			add_filter( 'woocommerce_billing_fields', array( __CLASS__, 'billing_fields' ) );
			add_action( 'woocommerce_init', array( __CLASS__, 'register_block_field' ) );
			add_action( 'woocommerce_validate_additional_field', array( __CLASS__, 'validate_block_field' ), 10, 3 );
		}
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'validate_classic' ), 10, 2 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'validate_block_stock' ), 10, 1 );
	}

	/**
	 * Checksum of a Serbian tax number (PIB): 9 digits, ISO 7064 MOD 11,10.
	 *
	 * @param string $pib Tax number.
	 * @return bool
	 */
	public static function is_valid_pib( $pib ) {
		$pib = (string) $pib;
		if ( ! preg_match( '/^\d{9}$/', $pib ) ) {
			return false;
		}
		$sum = 10;
		for ( $i = 0; $i < 8; $i++ ) {
			$sum = ( $sum + (int) $pib[ $i ] ) % 10;
			$sum = ( 0 === $sum ? 10 : $sum ) * 2 % 11;
		}
		return ( 11 - $sum ) % 10 === (int) $pib[8];
	}

	/**
	 * Label of the field.
	 *
	 * @return string
	 */
	private static function label() {
		return __( 'Company tax number (PIB)', 'solve-rs-fiskalizacija' );
	}

	/**
	 * Classic checkout: PIB after the company name.
	 *
	 * @param array $fields Billing fields.
	 * @return array
	 */
	public static function billing_fields( $fields ) {
		$fields['billing_customer_type'] = array(
			'type'     => 'select',
			'label'    => __( 'I am buying as', 'solve-rs-fiskalizacija' ),
			'options'  => array(
				'individual' => __( 'Individual', 'solve-rs-fiskalizacija' ),
				'business'   => __( 'Company', 'solve-rs-fiskalizacija' ),
			),
			'required' => false,
			'class'    => array( 'form-row-wide' ),
			'priority' => 25,
			'default'  => 'individual',
		);
		$fields['billing_mb'] = array(
			'label'       => __( 'Company registration number (MB)', 'solve-rs-fiskalizacija' ),
			'description' => __( 'For companies: 8 digits.', 'solve-rs-fiskalizacija' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 36,
			'maxlength'   => 8,
		);
		$fields['billing_pib'] = array(
			'label'       => self::label(),
			'description' => __( 'For companies: the receipt then carries your tax number.', 'solve-rs-fiskalizacija' ),
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 35,
			'maxlength'   => 9,
		);
		return $fields;
	}

	/**
	 * Block checkout: the same field (WooCommerce 8.9+).
	 */
	public static function register_block_field() {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'       => self::BLOCK_TYPE_FIELD,
				'label'    => __( 'I am buying as', 'solve-rs-fiskalizacija' ),
				'location' => 'order',
				'type'     => 'select',
				'required' => false,
				'options'  => array(
					array(
						'value' => 'individual',
						'label' => __( 'Individual', 'solve-rs-fiskalizacija' ),
					),
					array(
						'value' => 'business',
						'label' => __( 'Company', 'solve-rs-fiskalizacija' ),
					),
				),
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => self::BLOCK_MB_FIELD,
				'label'      => __( 'Company registration number (MB)', 'solve-rs-fiskalizacija' ),
				'location'   => 'order',
				'type'       => 'text',
				'required'   => false,
				'attributes' => array(
					'maxLength'    => 8,
					'autocomplete' => 'off',
				),
			)
		);
		woocommerce_register_additional_checkout_field(
			array(
				'id'         => self::BLOCK_FIELD,
				'label'      => self::label(),
				'location'   => 'order',
				'type'       => 'text',
				'required'   => false,
				'attributes' => array(
					'maxLength'    => 9,
					'autocomplete' => 'off',
				),
			)
		);
	}

	/**
	 * Block checkout: PIB checksum.
	 *
	 * @param WP_Error $errors Errors.
	 * @param string   $key    Field ID.
	 * @param mixed    $value  Value.
	 */
	public static function validate_block_field( $errors, $key, $value ) {
		if ( self::BLOCK_MB_FIELD === $key && '' !== trim( (string) $value ) && ! preg_match( '/^\d{8}$/', preg_replace( '/\D/', '', (string) $value ) ) ) {
			$errors->add( 'solve_rs_invalid_mb', __( 'The company registration number (MB) has 8 digits.', 'solve-rs-fiskalizacija' ) );
			return;
		}
		if ( self::BLOCK_FIELD !== $key || '' === trim( (string) $value ) ) {
			return;
		}
		if ( ! self::is_valid_pib( preg_replace( '/\D/', '', (string) $value ) ) ) {
			$errors->add( 'solve_rs_invalid_pib', __( 'The tax number (PIB) is not valid: it has 9 digits and a control digit.', 'solve-rs-fiskalizacija' ) );
		}
	}

	/**
	 * Classic checkout: PIB checksum and stock in Solve.rs.
	 *
	 * @param array    $data   Posted data.
	 * @param WP_Error $errors Errors.
	 */
	public static function validate_classic( $data, $errors ) {
		if ( 'yes' === Solve_Rs_Fisk_Settings::get( 'pib_field' ) ) {
			$pib     = preg_replace( '/\D/', '', (string) ( isset( $data['billing_pib'] ) ? $data['billing_pib'] : '' ) );
			$mb      = preg_replace( '/\D/', '', (string) ( isset( $data['billing_mb'] ) ? $data['billing_mb'] : '' ) );
			$company = 'business' === ( isset( $data['billing_customer_type'] ) ? $data['billing_customer_type'] : '' );
			if ( ( '' !== $pib || $company ) && ! self::is_valid_pib( $pib ) ) {
				$errors->add( 'solve_rs_invalid_pib', __( 'The tax number (PIB) is not valid: it has 9 digits and a control digit.', 'solve-rs-fiskalizacija' ) );
			}
			if ( $company && empty( $data['billing_company'] ) ) {
				$errors->add( 'solve_rs_company_name', __( 'For a company, enter the company name.', 'solve-rs-fiskalizacija' ) );
			}
			if ( ( '' !== $mb || $company ) && ! preg_match( '/^\d{8}$/', $mb ) ) {
				$errors->add( 'solve_rs_invalid_mb', __( 'The company registration number (MB) has 8 digits.', 'solve-rs-fiskalizacija' ) );
			}
		}
		$missing = self::missing_stock();
		if ( $missing ) {
			$errors->add( 'solve_rs_out_of_stock', self::stock_message( $missing ) );
		}
	}

	/**
	 * Block checkout: stock in Solve.rs.
	 *
	 * @param WC_Order $order Order being placed.
	 * @throws \Automattic\WooCommerce\StoreApi\Exceptions\RouteException When there is not enough stock.
	 */
	public static function validate_block_stock( $order ) {
		// 1.0.4: a company needs the tax number (PIB) and registration number (MB).
		if ( 'yes' === Solve_Rs_Fisk_Settings::get( 'pib_field' ) && $order instanceof WC_Order && 'business' === (string) $order->get_meta( '_wc_other/' . self::BLOCK_TYPE_FIELD )
			&& class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			$pib = preg_replace( '/\D/', '', (string) $order->get_meta( '_wc_other/' . self::BLOCK_FIELD ) );
			$mb  = preg_replace( '/\D/', '', (string) $order->get_meta( '_wc_other/' . self::BLOCK_MB_FIELD ) );
			if ( ! self::is_valid_pib( $pib ) || ! preg_match( '/^\d{8}$/', $mb ) ) {
				throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'solve_rs_company_ids', esc_html__( 'For a company, enter a valid tax number (PIB, 9 digits) and registration number (MB, 8 digits).', 'solve-rs-fiskalizacija' ), 400 );
			}
		}
		$missing = self::missing_stock();
		if ( $missing && class_exists( '\Automattic\WooCommerce\StoreApi\Exceptions\RouteException' ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'solve_rs_out_of_stock', esc_html( self::stock_message( $missing ) ), 400 );
		}
	}

	/**
	 * Cart lines that Solve.rs does not have enough of. Fails open: when Solve.rs does not
	 * answer, the order goes through.
	 *
	 * @return string[] Product names.
	 */
	private static function missing_stock() {
		if ( 'yes' !== Solve_Rs_Fisk_Settings::get( 'stock_check' ) || ! Solve_Rs_Fisk_Settings::is_configured() || ! WC()->cart ) {
			return array();
		}
		$items = array();
		$names = array();
		foreach ( WC()->cart->get_cart() as $line ) {
			$product = isset( $line['data'] ) ? $line['data'] : null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$items[] = array(
				'ref'      => Solve_Rs_Fisk_Catalog::ref( (int) $line['product_id'], (int) $line['variation_id'] ),
				'sku'      => $product->get_sku() ? substr( (string) $product->get_sku(), 0, 80 ) : null,
				'name'     => wp_strip_all_tags( $product->get_name() ),
				'quantity' => (float) $line['quantity'],
			);
			$names[] = wp_strip_all_tags( $product->get_name() );
		}
		if ( ! $items ) {
			return array();
		}
		$result = Solve_Rs_Fisk_Api::request( 'POST', '/api/v1/stock/check', array( 'items' => array_slice( $items, 0, 200 ) ), 8 );
		if ( ! $result['ok'] || ! isset( $result['body']['items'] ) || ! is_array( $result['body']['items'] ) ) {
			return array();
		}
		$missing = array();
		foreach ( $result['body']['items'] as $i => $row ) {
			if ( is_array( $row ) && ! empty( $row['tracked'] ) && empty( $row['ok'] ) && isset( $names[ $i ] ) ) {
				$missing[] = $names[ $i ];
			}
		}
		return array_values( array_unique( $missing ) );
	}

	/**
	 * Message for the buyer.
	 *
	 * @param string[] $names Product names.
	 * @return string
	 */
	private static function stock_message( array $names ) {
		/* translators: %s: comma-separated product names. */
		return sprintf( __( 'Not enough in stock: %s. Lower the quantity or remove the product from the cart.', 'solve-rs-fiskalizacija' ), implode( ', ', $names ) );
	}
}
