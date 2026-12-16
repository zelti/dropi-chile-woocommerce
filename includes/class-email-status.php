<?php
/**
 * Base of the customer e-mails for the Dropi tracking statuses.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Email;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Shared parts: one template for both, with the guide when Dropi gave it. Each one is turned
 * on or off in WooCommerce > Ajustes > Correos electrónicos.
 */
abstract class Email_Status extends WC_Email {

	/**
	 * Default text above the order (the store can change it as «Contenido adicional»).
	 */
	abstract protected function intro(): string;

	/**
	 * Common settings.
	 */
	public function __construct() {
		$this->customer_email = true;
		$this->template_base  = DROPI_CHILE_DIR . 'templates/';
		$this->template_html  = 'emails/order-status.php';
		$this->template_plain = 'emails/plain/order-status.php';
		$this->placeholders   = array(
			'{order_date}'   => '',
			'{order_number}' => '',
		);
		parent::__construct();
	}

	/**
	 * Sends it.
	 *
	 * @param int           $order_id Order id.
	 * @param WC_Order|bool $order    Order.
	 */
	public function trigger( $order_id, $order = false ): void {
		$this->setup_locale();
		if ( $order_id && ! $order instanceof WC_Order ) {
			$order = wc_get_order( $order_id );
		}
		if ( $order instanceof WC_Order ) {
			$this->object                         = $order;
			$this->recipient                      = $order->get_billing_email();
			$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
			$this->placeholders['{order_number}'] = $order->get_order_number();
		}
		if ( $this->is_enabled() && $this->get_recipient() ) {
			$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
		}
		$this->restore_locale();
	}

	/**
	 * HTML body.
	 */
	public function get_content_html(): string {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain body.
	 */
	public function get_content_plain(): string {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}

	/**
	 * Template variables.
	 *
	 * @param bool $plain_text Plain text.
	 * @return array<string, mixed>
	 */
	private function template_args( bool $plain_text ): array {
		return array(
			'order'              => $this->object,
			'email_heading'      => $this->get_heading(),
			'intro'              => $this->intro(),
			'shipment'           => $this->object instanceof WC_Order ? Tracking::shipment_lines( $this->object ) : array(),
			'additional_content' => $this->get_additional_content(),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}
}
