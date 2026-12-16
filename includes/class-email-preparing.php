<?php
/**
 * Customer e-mail «Tu pedido está en preparación».
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * «Tu pedido está en preparación».
 */
final class Email_Preparing extends Email_Status {

	/**
	 * Settings.
	 */
	public function __construct() {
		$this->id          = 'dropi_chile_preparing';
		$this->title       = __( 'Pedido en preparación (Dropi)', 'dropi-chile-woocommerce' );
		$this->description = __( 'Se envía al cliente cuando Dropi empieza a preparar el despacho.', 'dropi-chile-woocommerce' );
		add_action( 'woocommerce_order_status_processing_to_' . Tracking::PREPARING . '_notification', array( $this, 'trigger' ), 10, 2 );
		parent::__construct();
	}

	/**
	 * Default subject.
	 */
	public function get_default_subject(): string {
		return __( 'Tu pedido {order_number} está en preparación', 'dropi-chile-woocommerce' );
	}

	/**
	 * Default heading.
	 */
	public function get_default_heading(): string {
		return __( 'Estamos preparando tu pedido', 'dropi-chile-woocommerce' );
	}

	/**
	 * Text above the order.
	 */
	protected function intro(): string {
		return __( 'Tu pedido ya se está preparando para el despacho. Te avisaremos cuando vaya en camino.', 'dropi-chile-woocommerce' );
	}
}
