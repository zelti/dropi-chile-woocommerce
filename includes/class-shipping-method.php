<?php
/**
 * Shipping method «Envío Dropi».
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Shipping_Method;

defined( 'ABSPATH' ) || exit;

/**
 * Shipping priced per warehouse with Dropi's quote and the zone's rules (Shipping_Quote).
 * Added in WooCommerce > Ajustes > Envío, in each zone; one rate, the sum of the packages.
 * The commune comes from the customer's address (Coverage::customer_cut()); until there is
 * one, the price is the zone's estimate.
 */
class Shipping_Method extends WC_Shipping_Method {

	const ID = 'dropi_chile';

	/**
	 * Wiilog's id in Dropi: it takes no cards on delivery.
	 */
	const WIILOG = 6;

	/**
	 * Constructor.
	 *
	 * @param int $instance_id Instance id.
	 */
	public function __construct( $instance_id = 0 ) {
		$this->id                 = self::ID;
		$this->instance_id        = absint( $instance_id );
		$this->method_title       = __( 'Envío Dropi', 'dropi-chile-woocommerce' );
		$this->method_description = __( 'Cotiza con Dropi el envío de cada bodega a la comuna del cliente y aplica lo que paga la tienda. Las bodegas propias cobran su costo fijo.', 'dropi-chile-woocommerce' );
		$this->supports           = array( 'shipping-zones', 'instance-settings', 'instance-settings-modal' );
		$this->init();
	}

	/**
	 * Settings.
	 */
	private function init(): void {
		$this->instance_form_fields = array(
			'title'      => array(
				'title'   => __( 'Nombre', 'dropi-chile-woocommerce' ),
				'type'    => 'text',
				'default' => __( 'Envío a domicilio', 'dropi-chile-woocommerce' ),
			),
			'subsidy'    => array(
				'title'             => __( 'La tienda paga de cada paquete', 'dropi-chile-woocommerce' ),
				'type'              => 'number',
				'default'           => '0',
				'description'       => __( 'Pesos que se descuentan del envío de cada bodega (sale de tu margen). 0: el cliente paga todo.', 'dropi-chile-woocommerce' ),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
			'free_from'  => array(
				'title'             => __( 'Envío gratis desde', 'dropi-chile-woocommerce' ),
				'type'              => 'number',
				'default'           => '0',
				'description'       => __( 'Monto del carrito (con IVA) desde el que el envío es gratis. 0: nunca.', 'dropi-chile-woocommerce' ),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
			'per_kg'     => array(
				'title'             => __( 'Recargo por kilo extra', 'dropi-chile-woocommerce' ),
				'type'              => 'number',
				'default'           => '0',
				'description'       => __( 'Pesos por cada kilo sobre lo que cubre la tarifa de la transportadora en la comuna (3 kg; 10 kg con Wiilog). Las transportadoras cobran el exceso aparte.', 'dropi-chile-woocommerce' ),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
			'cod'        => array(
				'title'       => __( 'Cotizar como', 'dropi-chile-woocommerce' ),
				'type'        => 'select',
				'default'     => 'cod',
				'options'     => array(
					'cod'    => __( 'Pago al recibir (más caro)', 'dropi-chile-woocommerce' ),
					'online' => __( 'Pagado en línea', 'dropi-chile-woocommerce' ),
				),
				'description' => __( 'El envío se calcula antes de elegir cómo pagar. Con pago al recibir Dropi cobra unos $1.700 más.', 'dropi-chile-woocommerce' ),
				'desc_tip'    => true,
			),
			'carriers'   => array(
				'title'       => __( 'Transportadora', 'dropi-chile-woocommerce' ),
				'type'        => 'select',
				'default'     => 'choose',
				'options'     => array(
					'choose'   => __( 'El cliente elige (la más barata viene marcada)', 'dropi-chile-woocommerce' ),
					'cheapest' => __( 'Siempre la más barata', 'dropi-chile-woocommerce' ),
				),
				'description' => __( 'Con «Envío por bodega» activo, cada envío de Dropi muestra una opción por transportadora que llega a la comuna. La elegida se manda a Dropi con el pedido.', 'dropi-chile-woocommerce' ),
				'desc_tip'    => true,
			),
			'fallback'   => array(
				'title'             => __( 'Si Dropi no responde', 'dropi-chile-woocommerce' ),
				'type'              => 'number',
				'default'           => (string) Settings::get( 'shipping_estimate' ),
				'description'       => __( 'Costo de un paquete de Dropi cuando no se puede cotizar (antes de que el cliente elija comuna, o si Dropi falla).', 'dropi-chile-woocommerce' ),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
			'store_cost' => array(
				'title'             => __( 'Productos sin bodega', 'dropi-chile-woocommerce' ),
				'type'              => 'number',
				'default'           => '0',
				'description'       => __( 'Costo del paquete de los productos que no son de Dropi y no tienen bodega.', 'dropi-chile-woocommerce' ),
				'desc_tip'          => true,
				'custom_attributes' => array(
					'min'  => '0',
					'step' => '1',
				),
			),
		);
		$this->title                = (string) $this->get_option( 'title' );
		if ( '' === trim( $this->title ) ) {
			$this->title = __( 'Envío a domicilio', 'dropi-chile-woocommerce' );
		}
	}

	/**
	 * The zone's rules for Shipping_Quote.
	 *
	 * @return array<string, mixed>
	 */
	public function rules(): array {
		return array(
			'subsidy'    => absint( $this->get_option( 'subsidy' ) ),
			'free_from'  => absint( $this->get_option( 'free_from' ) ),
			'per_kg'     => absint( $this->get_option( 'per_kg' ) ),
			'fallback'   => absint( $this->get_option( 'fallback' ) ),
			'store_cost' => absint( $this->get_option( 'store_cost' ) ),
			'cod'        => 'online' !== $this->get_option( 'cod' ),
			'choose'     => 'cheapest' !== $this->get_option( 'carriers' ),
		);
	}

	/**
	 * The rate for a package.
	 *
	 * @param array<string, mixed> $package Package.
	 */
	public function calculate_shipping( $package = array() ): void {
		$items    = array();
		$subtotal = 0.0;
		foreach ( (array) ( $package['contents'] ?? array() ) as $line ) {
			if ( empty( $line['data'] ) || ! $line['data'] instanceof \WC_Product || ! $line['data']->needs_shipping() ) {
				continue;
			}
			$value     = (float) ( $line['line_total'] ?? 0 ) + (float) ( $line['line_tax'] ?? 0 );
			$subtotal += $value;
			$items[]   = array(
				'product' => $line['data'],
				'qty'     => (int) ( $line['quantity'] ?? 1 ),
				'value'   => $value,
			);
		}
		if ( ! $items ) {
			return;
		}

		// With one package per warehouse (Shipping_Packages) «free from» still looks at the whole cart.
		if ( isset( $package['cart_subtotal'] ) ) {
			$subtotal = max( $subtotal, (float) $package['cart_subtotal'] );
		}
		$cut   = function_exists( 'WC' ) && WC()->customer ? Coverage::customer_cut( WC()->customer ) : '';
		$price = Shipping_Quote::price( $items, $cut, $this->rules(), $subtotal );

		$origins = array_unique( array_filter( array_column( $price['packages'], 'origin' ) ) );
		$meta    = array();
		if ( $origins ) {
			$meta[ __( 'Se despacha desde', 'dropi-chile-woocommerce' ) ] = implode( ', ', $origins );
		}
		if ( count( $price['packages'] ) > 1 ) {
			$meta[ __( 'Paquetes', 'dropi-chile-woocommerce' ) ] = (string) count( $price['packages'] );
		}

		// One package of Dropi (one shipment per warehouse): one rate per carrier.
		$only = 1 === count( $price['packages'] ) ? $price['packages'][0] : null;
		if ( $only && $only['dropi'] && count( $only['options'] ) > 1 && $this->rules()['choose'] && ! $price['free'] && isset( $package['dropi_chile_key'] ) ) {
			foreach ( $only['options'] as $carrier => $option ) {
				$this->add_rate(
					array(
						'id'        => $this->get_rate_id( (string) $carrier ),
						'label'     => $this->carrier_label( (int) $carrier, $option['name'] ),
						'cost'      => $option['paid'],
						'taxes'     => false,
						'package'   => $package,
						'meta_data' => $meta + self::carrier_meta( array( $only['key'] => (int) $carrier ), $option['name'] ),
					)
				);
			}
			return;
		}

		$chosen = array();
		$names  = array();
		foreach ( $price['packages'] as $one ) {
			if ( $one['carrier'] ) {
				$chosen[ $one['key'] ] = (int) $one['carrier'];
				$names[]               = $one['options'][ $one['carrier'] ]['name'];
			}
		}
		$this->add_rate(
			array(
				'id'        => $this->get_rate_id(),
				'label'     => $this->title,
				'cost'      => $price['total'],
				'taxes'     => false, // Prices include VAT; WooCommerce would add 19 % on top.
				'package'   => $package,
				'meta_data' => $meta + self::carrier_meta( $chosen, implode( ', ', array_unique( $names ) ) ),
			)
		);
	}

	/**
	 * Name of a carrier's rate, with what the customer should know.
	 *
	 * @param int    $carrier Dropi id.
	 * @param string $name    Name.
	 */
	private function carrier_label( int $carrier, string $name ): string {
		if ( self::WIILOG === $carrier && $this->rules()['cod'] ) {
			/* translators: %s: carrier. */
			return sprintf( __( '%s (al recibir, solo efectivo o transferencia)', 'dropi-chile-woocommerce' ), $name );
		}
		return $name;
	}

	/**
	 * Rate meta: the carrier of each warehouse (hidden, read when the order goes to Dropi)
	 * and its name for the order screen.
	 *
	 * @param array<string, int> $chosen Package key => Dropi carrier id.
	 * @param string             $names  Names.
	 * @return array<string, string>
	 */
	private static function carrier_meta( array $chosen, string $names ): array {
		if ( ! $chosen ) {
			return array();
		}
		return array(
			Shipping_Quote::META_CARRIERS => (string) wp_json_encode( $chosen ),
			__( 'Transportadora', 'dropi-chile-woocommerce' ) => $names,
		);
	}
}
