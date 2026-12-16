<?php
/**
 * Customer e-mail: the order is being prepared or is on its way (HTML).
 *
 * A theme can override it by copying it to yourtheme/woocommerce/emails/order-status.php.
 *
 * @package DropiChile
 *
 * @var WC_Order $order
 * @var string   $email_heading
 * @var string   $intro
 * @var string[] $shipment
 * @var string   $additional_content
 * @var bool     $sent_to_admin
 * @var bool     $plain_text
 * @var WC_Email $email
 */

defined( 'ABSPATH' ) || exit;

do_action( 'woocommerce_email_header', $email_heading, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
?>
<p>
<?php
if ( $order->get_billing_first_name() ) {
	/* translators: %s: customer first name. */
	printf( esc_html__( 'Hola, %s:', 'dropi-chile-woocommerce' ), esc_html( $order->get_billing_first_name() ) );
} else {
	esc_html_e( 'Hola:', 'dropi-chile-woocommerce' );
}
?>
</p>
<p><?php echo esc_html( $intro ); ?></p>
<?php foreach ( $shipment as $dropi_chile_line ) : ?>
<p><strong><?php echo esc_html( $dropi_chile_line ); ?></strong></p>
<?php endforeach; ?>
<?php
do_action( 'woocommerce_email_order_details', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
do_action( 'woocommerce_email_customer_details', $order, $sent_to_admin, $plain_text, $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.

if ( $additional_content ) {
	echo wp_kses_post( wpautop( wptexturize( $additional_content ) ) );
}

do_action( 'woocommerce_email_footer', $email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's hook.
