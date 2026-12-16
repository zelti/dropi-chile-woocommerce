<?php
/**
 * Coverage and limits in the checkout.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Cart;
use WC_Customer;
use WC_Product;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Where and how the store can deliver, from Dropi's coverage spreadsheet (data/coverage.php)
 * and the store's own choices per commune (screen «Comunas»).
 *
 * - «Despacho» is the store's: a commune can be turned off for every product. Dropi's
 *   coverage only counts when the cart has Dropi products: where no carrier arrives the
 *   order cannot be placed.
 * - Payment on delivery (gateway `cod`) is removed where the store turned it off, where no
 *   carrier collects on delivery (Dropi products), and when a supplier's package is worth
 *   more than the carriers collect per package.
 * - Weight does not stop an order: the carriers take heavier packages than their agreed
 *   rate covers and bill the excess to the store (see max_kg()).
 *
 * The commune comes from the plugin's field, or from «Ciudad», or from the filter
 * dropi_chile_customer_commune (another plugin's commune field).
 */
final class Coverage {

	const DEFAULT_MAX_KG = 3;

	/**
	 * Coverage data, once per request.
	 *
	 * @var array<string, mixed>|null
	 */
	private static ?array $data = null;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_available_payment_gateways', array( __CLASS__, 'payment_gateways' ) );
		add_action( 'woocommerce_store_api_cart_errors', array( __CLASS__, 'block_errors' ), 10, 2 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'classic_errors' ), 10, 2 );
	}

	/*
	 * Data.
	 */

	/**
	 * The coverage table: source, date, carriers and communes (see data/coverage.php).
	 *
	 * @return array{source: string, date: string, carriers: array<int, array{name?: string, cod_max: int, max_kg: float, national: bool}>, communes: array<string, string>}
	 */
	public static function data(): array {
		if ( null === self::$data ) {
			$data = require DROPI_CHILE_DIR . 'data/coverage.php';
			/**
			 * Replaces Dropi's coverage table, for example with a newer spreadsheet.
			 *
			 * @param array $data Same shape as data/coverage.php.
			 */
			$data     = (array) apply_filters( 'dropi_chile_coverage', $data );
			$carriers = (array) ( $data['carriers'] ?? array() );
			// Name, limits and whether it is used come from the store's list (Carriers): the
			// table only says where each column delivers.
			foreach ( $carriers as $column => $carrier ) {
				$own = Carriers::get( (int) ( $carrier['dropi_id'] ?? 0 ) );
				if ( $own ) {
					$carriers[ $column ] = array_merge( (array) $carrier, array_intersect_key( $own, array_flip( array( 'name', 'cod_max', 'max_kg', 'active' ) ) ) );
				} else {
					$carriers[ $column ]['active'] = empty( $carrier['dropi_id'] ); // An unknown column still counts.
				}
			}
			self::$data = array(
				'source'   => (string) ( $data['source'] ?? '' ),
				'date'     => (string) ( $data['date'] ?? '' ),
				'carriers' => $carriers,
				'communes' => (array) ( $data['communes'] ?? array() ),
			);
		}
		return self::$data;
	}

	/**
	 * Dropi's coverage of a commune.
	 *
	 * @param string $cut CUT code.
	 * @return array{carriers: int, cod_carriers: int, total: int, cod_max: int, max_kg: float}
	 */
	public static function dropi( string $cut ): array {
		$data     = self::data();
		$code     = (string) ( $data['communes'][ $cut ] ?? '' );
		$result   = array(
			'carriers'     => 0,
			'cod_carriers' => 0,
			'total'        => count( array_filter( $data['carriers'], static fn( $carrier ) => ! empty( $carrier['active'] ) ) ),
			'cod_max'      => 0,
			'max_kg'       => 0.0,
		);
		$position = 0;
		foreach ( $data['carriers'] as $carrier ) {
			$cod      = '1' === substr( $code, $position, 1 );
			$no_cod   = '1' === substr( $code, $position + 1, 1 );
			$position = $position + 2;
			if ( ( ! $cod && ! $no_cod ) || empty( $carrier['active'] ) ) {
				continue;
			}
			++$result['carriers'];
			$result['max_kg'] = max( $result['max_kg'], (float) ( $carrier['max_kg'] ?? 0 ) );
			if ( $cod ) {
				++$result['cod_carriers'];
				$result['cod_max'] = max( $result['cod_max'], (int) ( $carrier['cod_max'] ?? 0 ) );
			}
		}
		return $result;
	}

	/**
	 * Dropi ids the coverage table has a column for (others are not filtered by commune).
	 *
	 * @return int[]
	 */
	public static function table_ids(): array {
		return array_values( array_filter( array_map( static fn( $carrier ) => (int) ( $carrier['dropi_id'] ?? 0 ), self::data()['carriers'] ) ) );
	}

	/**
	 * Carriers that deliver to a commune, by their Dropi id: name, most they collect on
	 * delivery and agreed weight. Empty when the commune is not in the table (then nothing is
	 * filtered out).
	 *
	 * @param string $cut CUT code.
	 * @param bool   $cod Collecting on delivery.
	 * @return array<int, array{name: string, cod_max: int, max_kg: float}>
	 */
	public static function carriers( string $cut, bool $cod ): array {
		$data = self::data();
		$code = (string) ( $data['communes'][ $cut ] ?? '' );
		if ( '' === $code ) {
			return array();
		}
		$result   = array();
		$position = 0;
		foreach ( $data['carriers'] as $carrier ) {
			$serves   = '1' === substr( $code, $position + ( $cod ? 0 : 1 ), 1 );
			$position = $position + 2;
			$id       = (int) ( $carrier['dropi_id'] ?? 0 );
			if ( $serves && $id > 0 && ! empty( $carrier['active'] ) ) {
				$result[ $id ] = array(
					'name'    => (string) ( $carrier['name'] ?? '' ),
					'cod_max' => (int) ( $carrier['cod_max'] ?? 0 ),
					'max_kg'  => (float) ( $carrier['max_kg'] ?? 0 ),
				);
			}
		}
		return $result;
	}

	/**
	 * Weight (kg) a package to a commune can have at the agreed rate: the heaviest the carriers
	 * there take (3 kg; 10 kg with Wiilog in Santiago). It is not a limit: every carrier takes
	 * heavier packages and bills the excess afterwards («refacturación»), to the store.
	 *
	 * @param string $cut CUT code, '' when unknown.
	 */
	public static function max_kg( string $cut ): float {
		$max = '' !== $cut ? self::dropi( $cut )['max_kg'] : 0.0;
		/**
		 * Weight (kg) a package can have at the carriers' agreed rate.
		 *
		 * @param float  $max Weight in kg.
		 * @param string $cut CUT code of the commune, '' when unknown.
		 */
		return (float) apply_filters( 'dropi_chile_max_package_kg', $max > 0 ? $max : (float) self::DEFAULT_MAX_KG, $cut );
	}

	/**
	 * Short text of Dropi's coverage, for the admin.
	 *
	 * @param string $cut CUT code.
	 */
	public static function dropi_label( string $cut ): string {
		$dropi = self::dropi( $cut );
		if ( ! $dropi['carriers'] ) {
			return __( 'Sin cobertura', 'dropi-chile-woocommerce' );
		}
		if ( ! $dropi['cod_carriers'] ) {
			return __( 'Solo sin recaudo', 'dropi-chile-woocommerce' );
		}
		/* translators: 1: carriers that collect on delivery there, 2: Dropi's carriers. */
		return sprintf( __( '%1$d de %2$d con recaudo', 'dropi-chile-woocommerce' ), $dropi['cod_carriers'], $dropi['total'] );
	}

	/**
	 * The store's choice for a commune (screen «Comunas»): shipping and payment on delivery.
	 *
	 * @param string $cut CUT code.
	 * @return array{shipping: bool, cod: bool}
	 */
	public static function store_rules( string $cut ): array {
		$row = Dropi_Map::stored()[ $cut ] ?? array();
		return array(
			'shipping' => ! isset( $row['shipping'] ) || (bool) $row['shipping'],
			'cod'      => ! isset( $row['cod'] ) || (bool) $row['cod'],
		);
	}

	/*
	 * Cart.
	 */

	/**
	 * Dropi packages of the cart, one per supplier: products, worth (with taxes) and weight
	 * in kg (products without weight count 0).
	 *
	 * @param WC_Cart $cart Cart.
	 * @return array<int, array{names: string[], total: float, kg: float}>
	 */
	public static function packages( WC_Cart $cart ): array {
		$packages = array();
		$unit     = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'] ?? null;
			if ( ! $product instanceof WC_Product ) {
				continue;
			}
			$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
			if ( ! $parent instanceof WC_Product || ! $parent->get_meta( Importer::META_ID ) ) {
				continue;
			}
			$supplier = (int) $parent->get_meta( Importer::META_SUPPLIER_ID );
			$weight   = (float) $product->get_weight();

			$packages[ $supplier ]['names'][ $parent->get_id() ] = $parent->get_name();
			$packages[ $supplier ]['total']                      = ( $packages[ $supplier ]['total'] ?? 0 ) + (float) $item['line_total'] + (float) $item['line_tax'];
			$packages[ $supplier ]['kg']                         = ( $packages[ $supplier ]['kg'] ?? 0 ) + ( $weight > 0 ? (float) wc_get_weight( $weight, 'kg', $unit ) * (int) $item['quantity'] : 0 );
		}
		foreach ( $packages as &$package ) {
			$package['names'] = array_values( $package['names'] );
		}
		return $packages;
	}

	/**
	 * Commune of the delivery address (shipping, else billing), or '' when unknown.
	 *
	 * @param WC_Customer|null      $customer Customer.
	 * @param array<string, string> $posted   Classic checkout fields, when there are.
	 */
	public static function customer_cut( ?WC_Customer $customer, array $posted = array() ): string {
		if ( ! $customer ) {
			return '';
		}
		$groups = ! empty( $posted ) && empty( $posted['ship_to_different_address'] ) ? array( 'billing' ) : array( 'shipping', 'billing' );
		foreach ( $groups as $group ) {
			$state   = (string) ( $posted[ $group . '_state' ] ?? $customer->{"get_{$group}_state"}() );
			$country = (string) ( $posted[ $group . '_country' ] ?? $customer->{"get_{$group}_country"}() );
			if ( Communes::COUNTRY !== $country || ! str_starts_with( $state, 'CL-' ) ) {
				continue;
			}

			$value = '';
			if ( Communes::field_enabled() ) {
				$value = (string) ( $posted[ $group . '_' . Communes::CLASSIC_FIELD ] ?? '' );
				if ( '' === $value && class_exists( '\Automattic\WooCommerce\Blocks\Package' ) ) {
					$value = (string) Communes::checkout_fields()->get_field_from_object( Communes::block_field( $state ), $customer, $group );
				}
			}
			/**
			 * Commune of the customer's address, from another plugin's field: a CUT code or a
			 * commune name.
			 *
			 * @param string      $value    Commune found so far ('' when none).
			 * @param WC_Customer $customer Customer.
			 * @param string      $group    shipping or billing.
			 * @param string      $state    WooCommerce state code.
			 */
			$value = (string) apply_filters( 'dropi_chile_customer_commune', $value, $customer, $group, $state );
			if ( '' === $value ) {
				$value = (string) ( $posted[ $group . '_city' ] ?? $customer->{"get_{$group}_city"}() );
			}

			$cut = Communes::in_region( $state, $value ) ? $value : Communes::cut_from_name( $value, $state );
			if ( '' !== $cut ) {
				return $cut;
			}
		}
		return '';
	}

	/**
	 * What the cart and the address allow.
	 *
	 * @param WC_Cart $cart Cart.
	 * @param string  $cut  Commune ('' when unknown).
	 * @return array{errors: string[], cod: bool}
	 */
	public static function check( WC_Cart $cart, string $cut ): array {
		$errors   = array();
		$cod      = true;
		$packages = self::packages( $cart );
		$shipping = $cart->needs_shipping();

		if ( '' !== $cut && $shipping ) {
			$rules = self::store_rules( $cut );
			if ( ! $rules['shipping'] || ( $packages && ! self::dropi( $cut )['carriers'] ) ) {
				/* translators: %s: commune name. */
				$errors[] = sprintf( __( 'Por ahora no despachamos a %s.', 'dropi-chile-woocommerce' ), Communes::name( $cut ) );
			}
			if ( ! $rules['cod'] ) {
				$cod = false;
			}
		}

		if ( $packages && $shipping ) {
			$dropi   = '' !== $cut ? self::dropi( $cut ) : null;
			$cod_max = $dropi ? $dropi['cod_max'] : max( array_merge( array( 0 ), array_map( 'intval', wp_list_pluck( self::data()['carriers'], 'cod_max' ) ) ) );
			if ( $dropi && ! $dropi['cod_carriers'] ) {
				$cod = false;
			}
			$extra = (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
			foreach ( $packages as $package ) {
				if ( $package['total'] + $extra > $cod_max ) {
					$cod = false;
				}
			}
		}

		return array(
			'errors' => array_values( array_unique( $errors ) ),
			'cod'    => $cod,
		);
	}

	/*
	 * Checkout.
	 */

	/**
	 * Gateways that collect payment on delivery.
	 *
	 * @return string[]
	 */
	public static function cod_gateways(): array {
		/**
		 * Payment gateways that collect payment on delivery.
		 *
		 * @param string[] $ids Gateway ids.
		 */
		return (array) apply_filters( 'dropi_chile_cod_gateways', array( 'cod' ) );
	}

	/**
	 * Removes payment on delivery where it cannot be collected (checkout and Store API).
	 *
	 * @param array<string, \WC_Payment_Gateway> $gateways Available gateways.
	 * @return array<string, \WC_Payment_Gateway>
	 */
	public static function payment_gateways( $gateways ) {
		if ( ! is_array( $gateways ) || ( is_admin() && ! wp_doing_ajax() ) || ! WC()->cart || ! array_intersect( array_keys( $gateways ), self::cod_gateways() ) ) {
			return $gateways;
		}
		if ( ! self::check( WC()->cart, self::customer_cut( WC()->customer, self::posted() ) )['cod'] ) {
			foreach ( self::cod_gateways() as $id ) {
				unset( $gateways[ $id ] );
			}
		}
		return $gateways;
	}

	/**
	 * Fields sent by the classic checkout while it refreshes (update_order_review) or places
	 * the order. WooCommerce checks the nonce of both requests.
	 *
	 * @return array<string, string>
	 */
	private static function posted(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verifies these requests.
		$posted = array();
		if ( isset( $_POST['post_data'] ) ) {
			parse_str( sanitize_text_field( wp_unslash( $_POST['post_data'] ) ), $posted );
		} elseif ( isset( $_POST['woocommerce-process-checkout-nonce'] ) ) {
			$posted = wp_unslash( $_POST );
		}
		// phpcs:enable
		$fields = array();
		foreach ( array( 'billing', 'shipping' ) as $group ) {
			foreach ( array( 'state', 'country', 'city', Communes::CLASSIC_FIELD ) as $key ) {
				if ( isset( $posted[ $group . '_' . $key ] ) && is_string( $posted[ $group . '_' . $key ] ) ) {
					$fields[ $group . '_' . $key ] = sanitize_text_field( $posted[ $group . '_' . $key ] );
				}
			}
		}
		if ( $fields ) {
			$fields['ship_to_different_address'] = empty( $posted['ship_to_different_address'] ) ? '' : '1';
		}
		return $fields;
	}

	/**
	 * Block checkout: errors that stop the order.
	 *
	 * @param WP_Error $errors Cart errors.
	 * @param WC_Cart  $cart   Cart.
	 */
	public static function block_errors( $errors, $cart ): void {
		if ( ! $errors instanceof WP_Error || ! $cart instanceof WC_Cart ) {
			return;
		}
		foreach ( self::check( $cart, self::customer_cut( WC()->customer ) )['errors'] as $message ) {
			$errors->add( 'dropi_chile_coverage', $message );
		}
	}

	/**
	 * Classic checkout: errors that stop the order.
	 *
	 * @param array<string, mixed> $data   Posted data.
	 * @param WP_Error             $errors Errors.
	 */
	public static function classic_errors( $data, $errors ): void {
		if ( ! WC()->cart || ! $errors instanceof WP_Error ) {
			return;
		}
		$posted = array();
		foreach ( (array) $data as $key => $value ) {
			if ( is_scalar( $value ) ) {
				$posted[ $key ] = (string) $value;
			}
		}
		foreach ( self::check( WC()->cart, self::customer_cut( WC()->customer, $posted ) )['errors'] as $message ) {
			$errors->add( 'dropi_chile_coverage', $message );
		}
	}
}
