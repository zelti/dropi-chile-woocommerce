<?php
/**
 * Dropi in WooCommerce's order list: a column and a bulk action.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Column «Dropi» (state, Dropi order numbers, tracking number) and the bulk action «Enviar a
 * Dropi», which queues each order in Action Scheduler: a Dropi request takes seconds, so
 * sending many in the request would time out. Works with HPOS and with orders as posts.
 */
final class Order_List {

	const COLUMN = 'dropi_chile';
	const BULK   = 'dropi_chile_send';
	const HOOK   = 'dropi_chile_send_order_now';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		if ( ! is_admin() ) {
			return;
		}
		foreach ( array( 'woocommerce_page_wc-orders', 'edit-shop_order' ) as $screen ) {
			add_filter( "bulk_actions-{$screen}", array( __CLASS__, 'bulk_actions' ) );
			add_filter( "handle_bulk_actions-{$screen}", array( __CLASS__, 'handle_bulk' ), 10, 3 );
		}
		add_filter( 'manage_woocommerce_page_wc-orders_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_woocommerce_page_wc-orders_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_filter( 'manage_edit-shop_order_columns', array( __CLASS__, 'columns' ) );
		add_action( 'manage_shop_order_posts_custom_column', array( __CLASS__, 'column' ), 10, 2 );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'styles' ) );
	}

	/**
	 * The plugin's admin styles, on the order list only.
	 */
	public static function styles(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && in_array( $screen->id, array( 'woocommerce_page_wc-orders', 'edit-shop_order' ), true ) ) {
			wp_enqueue_style( 'dropi-chile-admin', DROPI_CHILE_URL . 'assets/css/admin.css', array(), DROPI_CHILE_VERSION . '.' . filemtime( DROPI_CHILE_DIR . 'assets/css/admin.css' ) );
		}
	}

	/**
	 * Adds «Dropi» after the status.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( $columns ) {
		$out = array();
		foreach ( (array) $columns as $key => $label ) {
			$out[ $key ] = $label;
			if ( 'order_status' === $key ) {
				$out[ self::COLUMN ] = __( 'Dropi', 'dropi-chile-woocommerce' );
			}
		}
		if ( ! isset( $out[ self::COLUMN ] ) ) {
			$out[ self::COLUMN ] = __( 'Dropi', 'dropi-chile-woocommerce' );
		}
		return $out;
	}

	/**
	 * The column: state, then one line per Dropi order (number and tracking).
	 *
	 * @param string            $column Column.
	 * @param int|WC_Order|null $order  Order (HPOS) or post id.
	 */
	public static function column( $column, $order ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$order = $order instanceof WC_Order ? $order : wc_get_order( (int) $order );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$state = (string) $order->get_meta( Orders::META_STATE );
		if ( '' === $state && ! Orders::dropi_items( $order ) ) {
			echo '<span class="dropi-chile-muted" aria-label="' . esc_attr__( 'Sin productos de Dropi', 'dropi-chile-woocommerce' ) . '">—</span>';
			return;
		}

		$labels          = array(
			''                     => array( __( 'Sin enviar', 'dropi-chile-woocommerce' ), '' ),
			Orders::STATE_SENT     => array( __( 'Enviado', 'dropi-chile-woocommerce' ), 'ok' ),
			Orders::STATE_PARTIAL  => array( __( 'Enviado en parte', 'dropi-chile-woocommerce' ), 'warn' ),
			Orders::STATE_ERROR    => array( __( 'Rechazado', 'dropi-chile-woocommerce' ), 'bad' ),
			Orders::STATE_FUNDS    => array( __( 'Falta saldo', 'dropi-chile-woocommerce' ), 'bad' ),
			Orders::STATE_UNKNOWN  => array( __( 'Revisar en Dropi', 'dropi-chile-woocommerce' ), 'bad' ),
			Orders::STATE_LOGGED   => array( __( 'Solo registro', 'dropi-chile-woocommerce' ), '' ),
			Orders::STATE_BLOCKED  => array( __( 'Falta un dato', 'dropi-chile-woocommerce' ), 'bad' ),
			Orders::STATE_NO_DROPI => array( '—', '' ),
		);
		[ $text, $tone ] = $labels[ $state ] ?? array( $state, '' );
		printf( '<span class="dropi-chile-state%s">%s</span>', $tone ? ' dropi-chile-state--' . esc_attr( $tone ) : '', esc_html( $text ) );

		foreach ( (array) $order->get_meta( Orders::META_SENT ) as $row ) {
			if ( empty( $row['id'] ) ) {
				continue;
			}
			$line = '#' . (int) $row['id'];
			if ( ! empty( $row['guide'] ) ) {
				$line .= ' · ' . (string) $row['guide'];
				if ( ! empty( $row['carrier'] ) ) {
					$line .= ' (' . (string) $row['carrier'] . ')';
				}
			}
			echo '<br><small>' . esc_html( $line ) . '</small>';
		}
	}

	/**
	 * «Enviar a Dropi» in the bulk actions, unless sending is off.
	 *
	 * @param array<string, string> $actions Actions.
	 * @return array<string, string>
	 */
	public static function bulk_actions( $actions ) {
		$mode = Settings::get( 'order_mode' );
		if ( 'off' === $mode || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return $actions;
		}
		$actions[ self::BULK ] = 'log' === $mode
			? __( 'Dropi: anotar lo que se enviaría', 'dropi-chile-woocommerce' )
			: __( 'Enviar a Dropi lo que falta', 'dropi-chile-woocommerce' );
		return $actions;
	}

	/**
	 * Queues the chosen orders. Only confirmed ones (Procesando, or already on their way with a
	 * supplier missing) with Dropi products; never one whose last send may have gone through.
	 *
	 * @param string            $redirect Where to go back.
	 * @param string            $action   Action.
	 * @param array<int, mixed> $ids      Order ids.
	 */
	public static function handle_bulk( $redirect, $action, $ids ): string {
		if ( self::BULK !== $action ) {
			return (string) $redirect;
		}
		if ( 'off' === Settings::get( 'order_mode' ) || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return (string) $redirect;
		}
		$counts  = array(
			'queued'  => 0,
			'done'    => 0,
			'status'  => 0,
			'unknown' => 0,
			'none'    => 0,
		);
		$allowed = array( 'processing', 'dropi-preparando', 'dropi-en-camino' );
		foreach ( array_slice( array_map( 'absint', (array) $ids ), 0, 200 ) as $id ) {
			$order = wc_get_order( $id );
			if ( ! $order instanceof WC_Order || ! Orders::dropi_items( $order ) ) {
				++$counts['none'];
				continue;
			}
			$state = (string) $order->get_meta( Orders::META_STATE );
			if ( Orders::STATE_SENT === $state ) {
				++$counts['done'];
			} elseif ( Orders::STATE_UNKNOWN === $state ) {
				++$counts['unknown'];
			} elseif ( ! in_array( $order->get_status(), $allowed, true ) ) {
				++$counts['status'];
			} else {
				if ( function_exists( 'as_enqueue_async_action' ) ) {
					as_enqueue_async_action( self::HOOK, array( $id ), 'dropi-chile' );
				} else {
					self::run( $id );
				}
				++$counts['queued'];
			}
		}
		return add_query_arg( array( 'dropi_chile_bulk' => implode( '-', $counts ) ), (string) $redirect );
	}

	/**
	 * Background send of one order from the bulk action (any mode but off).
	 *
	 * @param int $order_id Order id.
	 */
	public static function run( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		$mode  = Settings::get( 'order_mode' );
		if ( $order instanceof WC_Order && 'off' !== $mode ) {
			Orders::send( $order, 'log' === $mode );
		}
	}

	/**
	 * Result of the bulk action.
	 */
	public static function notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Counts to show only.
		$raw = isset( $_GET['dropi_chile_bulk'] ) ? sanitize_text_field( wp_unslash( $_GET['dropi_chile_bulk'] ) ) : '';
		if ( ! preg_match( '/^\d+-\d+-\d+-\d+-\d+$/', $raw ) ) {
			return;
		}
		[ $queued, $done, $status, $unknown, $none ] = array_map( 'intval', explode( '-', $raw ) );

		$lines = array();
		if ( $queued ) {
			/* translators: %d: number of orders. */
			$lines[] = sprintf( _n( '%d pedido en cola para Dropi: el resultado queda en sus notas en unos segundos.', '%d pedidos en cola para Dropi: el resultado queda en sus notas en unos segundos.', $queued, 'dropi-chile-woocommerce' ), $queued );
		}
		if ( $done ) {
			/* translators: %d: number of orders. */
			$lines[] = sprintf( _n( '%d ya estaba enviado.', '%d ya estaban enviados.', $done, 'dropi-chile-woocommerce' ), $done );
		}
		if ( $status ) {
			/* translators: %d: number of orders. */
			$lines[] = sprintf( _n( '%d no está en «Procesando»: confírmalo primero.', '%d no están en «Procesando»: confírmalos primero.', $status, 'dropi-chile-woocommerce' ), $status );
		}
		if ( $unknown ) {
			/* translators: %d: number of orders. */
			$lines[] = sprintf( _n( '%d quedó en «Revisar en Dropi»: puede que ya exista allá; revísalo y envíalo desde el pedido.', '%d quedaron en «Revisar en Dropi»: puede que ya existan allá; revísalos y envíalos desde cada pedido.', $unknown, 'dropi-chile-woocommerce' ), $unknown );
		}
		if ( $none ) {
			/* translators: %d: number of orders. */
			$lines[] = sprintf( _n( '%d no tiene productos de Dropi.', '%d no tienen productos de Dropi.', $none, 'dropi-chile-woocommerce' ), $none );
		}
		if ( $lines ) {
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', $queued ? 'success' : 'warning', esc_html( implode( ' ', $lines ) ) );
		}
	}
}
