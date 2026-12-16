<?php
/**
 * Customer e-mail «Tu pedido va en camino».
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * «Tu pedido va en camino».
 */
final class Email_Shipping extends Email_Status {

	/**
	 * Settings.
	 */
	public function __construct() {
		$this->id          = 'dropi_chile_shipping';
		$this->title       = __( 'Pedido en camino (Dropi)', 'dropi-chile-woocommerce' );
		$this->description = __( 'Se envía al cliente cuando la transportadora recibe el pedido.', 'dropi-chile-woocommerce' );
		add_action( 'woocommerce_order_status_processing_to_' . Tracking::SHIPPING . '_notification', array( $this, 'trigger' ), 10, 2 );
		add_action( 'woocommerce_order_status_' . Tracking::PREPARING . '_to_' . Tracking::SHIPPING . '_notification', array( $this, 'trigger' ), 10, 2 );
		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject(): string {
		return __( 'Tu pedido {order_number} va en camino', 'dropi-chile-woocommerce' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading(): string {
		return __( 'Tu pedido va en camino', 'dropi-chile-woocommerce' );
	}

	/**
	 * Text above the order.
	 */
	protected function intro(): string {
		return __( 'La transportadora ya tiene tu pedido y va camino a tu dirección.', 'dropi-chile-woocommerce' );
	}
}
