<?php
/**
 * Tracking of the orders sent to Dropi.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Every hour (Action Scheduler), when «Seguimiento» is on, the Dropi orders of the store are
 * read again and the WooCommerce order follows them:
 *
 * - «Procesando» (confirmed) → «En preparación» → «En camino» → «Completado» (delivered).
 *   «Devuelto» when every Dropi order of it came back.
 * - The status only moves forward, and only from those statuses: an order the store changed by
 *   hand (cancelled, on hold, refunded…) is no longer touched.
 * - With several suppliers the order goes as far as the slowest of its Dropi orders.
 * - Problems (novedad, cancelled or rejected in Dropi, a status the plugin does not know) leave
 *   a note and send an e-mail to the store; they never change the order.
 * - The guide and the carrier, when Dropi gives them, are saved and shown to the customer.
 * - Each new status has its own customer e-mail (WooCommerce > Ajustes > Correos
 *   electrónicos), which can be turned off there.
 */
final class Tracking {

	const HOOK   = 'dropi_chile_track';
	const ACTION = 'dropi_chile_track_now';
	const GROUP  = 'dropi-chile';
	const LIMIT  = 100;

	const META_CHECKED = '_dropi_chile_tracked';

	// Order statuses of the plugin. Max 20 characters with the "wc-" prefix.
	const PREPARING = 'dropi-preparando';
	const SHIPPING  = 'dropi-en-camino';
	const RETURNED  = 'dropi-devuelto';

	// Stages of a Dropi order.
	const STAGE_WAITING   = 'waiting';
	const STAGE_PREPARING = 'preparing';
	const STAGE_SHIPPING  = 'shipping';
	const STAGE_DELIVERED = 'delivered';
	const STAGE_RETURNED  = 'returned';
	const STAGE_PROBLEM   = 'problem';
	const STAGE_CANCELLED = 'cancelled';
	const STAGE_UNKNOWN   = 'unknown';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_filter( 'woocommerce_register_shop_order_post_statuses', array( __CLASS__, 'register' ) );
		add_filter( 'wc_order_statuses', array( __CLASS__, 'add_to_list' ) );
		add_filter( 'woocommerce_order_is_paid_statuses', array( __CLASS__, 'paid' ) );
		add_filter( 'woocommerce_email_classes', array( __CLASS__, 'emails' ) );
		add_filter( 'woocommerce_email_actions', array( __CLASS__, 'email_actions' ) );
		add_action( 'woocommerce_order_details_after_order_table', array( __CLASS__, 'customer_details' ) );

		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );

		if ( is_admin() ) {
			add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ), 20, 2 );
			add_action( 'woocommerce_order_action_' . self::ACTION, array( __CLASS__, 'order_action' ) );
		}
	}

	/*
	 * Order statuses.
	 */

	/**
	 * Plugin statuses and their labels (filter dropi_chile_order_statuses for other names).
	 *
	 * @return array<string, string>
	 */
	public static function statuses(): array {
		return (array) apply_filters(
			'dropi_chile_order_statuses',
			array(
				self::PREPARING => __( 'En preparación', 'dropi-chile-woocommerce' ),
				self::SHIPPING  => __( 'En camino', 'dropi-chile-woocommerce' ),
				self::RETURNED  => __( 'Devuelto', 'dropi-chile-woocommerce' ),
			)
		);
	}

	/**
	 * Registers the statuses (also used by the order tables, HPOS).
	 *
	 * @param array<string, array<string, mixed>> $statuses Statuses.
	 * @return array<string, array<string, mixed>>
	 */
	public static function register( $statuses ) {
		$counts = array(
			/* translators: %s: number of orders. */
			self::PREPARING => _n_noop( 'En preparación <span class="count">(%s)</span>', 'En preparación <span class="count">(%s)</span>', 'dropi-chile-woocommerce' ),
			/* translators: %s: number of orders. */
			self::SHIPPING  => _n_noop( 'En camino <span class="count">(%s)</span>', 'En camino <span class="count">(%s)</span>', 'dropi-chile-woocommerce' ),
			/* translators: %s: number of orders. */
			self::RETURNED  => _n_noop( 'Devuelto <span class="count">(%s)</span>', 'Devueltos <span class="count">(%s)</span>', 'dropi-chile-woocommerce' ),
		);
		foreach ( self::statuses() as $slug => $label ) {
			$statuses[ 'wc-' . $slug ] = array(
				'label'                     => $label,
				'public'                    => false,
				'exclude_from_search'       => false,
				'show_in_admin_all_list'    => true,
				'show_in_admin_status_list' => true,
				'label_count'               => $counts[ $slug ] ?? $counts[ self::PREPARING ],
			);
		}
		return $statuses;
	}

	/**
	 * Adds the statuses to WooCommerce's list, after «Procesando».
	 *
	 * @param array<string, string> $statuses Statuses.
	 * @return array<string, string>
	 */
	public static function add_to_list( $statuses ) {
		$ours = array();
		foreach ( self::statuses() as $slug => $label ) {
			$ours[ 'wc-' . $slug ] = $label;
		}
		$list = array();
		foreach ( $statuses as $key => $label ) {
			$list[ $key ] = $label;
			if ( 'wc-processing' === $key ) {
				$list += $ours;
			}
		}
		return $list + $ours;
	}

	/**
	 * «En preparación» and «En camino» count as paid, like «Procesando» before them.
	 *
	 * @param string[] $statuses Statuses.
	 * @return string[]
	 */
	public static function paid( $statuses ) {
		return array_values( array_unique( array_merge( (array) $statuses, array( self::PREPARING, self::SHIPPING ) ) ) );
	}

	/*
	 * E-mails.
	 */

	/**
	 * Customer e-mails for «En preparación» and «En camino».
	 *
	 * @param array<string, \WC_Email> $emails E-mails.
	 * @return array<string, \WC_Email>
	 */
	public static function emails( $emails ) {
		require_once DROPI_CHILE_DIR . 'includes/class-email-status.php';
		require_once DROPI_CHILE_DIR . 'includes/class-email-preparing.php';
		require_once DROPI_CHILE_DIR . 'includes/class-email-shipping.php';
		$emails['DropiChile_Email_Preparing'] = new Email_Preparing();
		$emails['DropiChile_Email_Shipping']  = new Email_Shipping();
		return $emails;
	}

	/**
	 * Status changes that send e-mails (WooCommerce only fires *_notification for these).
	 *
	 * @param string[] $actions Actions.
	 * @return string[]
	 */
	public static function email_actions( $actions ) {
		foreach ( array( 'processing', self::PREPARING ) as $from ) {
			foreach ( array( self::PREPARING, self::SHIPPING ) as $to ) {
				if ( $from !== $to ) {
					$actions[] = "woocommerce_order_status_{$from}_to_{$to}";
				}
			}
		}
		return $actions;
	}

	/**
	 * Guide and carrier in «Mi cuenta» and on the thank-you page.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function customer_details( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$lines = self::shipment_lines( $order );
		if ( ! $lines ) {
			return;
		}
		echo '<section class="dropi-chile-tracking"><h2>' . esc_html__( 'Despacho', 'dropi-chile-woocommerce' ) . '</h2><ul>';
		foreach ( $lines as $line ) {
			echo '<li>' . esc_html( $line ) . '</li>';
		}
		echo '</ul></section>';
	}

	/**
	 * «Guía 123 (Carrier)» for each Dropi order that has a guide.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public static function shipment_lines( WC_Order $order ): array {
		$lines = array();
		foreach ( (array) $order->get_meta( Orders::META_SENT ) as $row ) {
			$guide = (string) ( $row['guide'] ?? '' );
			if ( '' === $guide ) {
				continue;
			}
			$carrier = (string) ( $row['carrier'] ?? '' );
			$carrier = strtoupper( $carrier ) === $carrier ? ucwords( strtolower( $carrier ) ) : $carrier; // «STARKEN» → «Starken».
			$lines[] = '' !== $carrier
				/* translators: 1: guide number, 2: carrier. */
				? sprintf( __( 'Número de seguimiento %1$s (%2$s)', 'dropi-chile-woocommerce' ), $guide, $carrier )
				/* translators: %s: guide number. */
				: sprintf( __( 'Número de seguimiento %s', 'dropi-chile-woocommerce' ), $guide );
		}
		return array_values( array_unique( $lines ) );
	}

	/*
	 * Schedule.
	 */

	/**
	 * Schedules the hourly run once.
	 */
	public static function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			return;
		}
		as_schedule_recurring_action( time() + 10 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK, array(), self::GROUP );
	}

	/**
	 * Removes the scheduled run (plugin deactivation).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * WooCommerce statuses the plugin still moves, slug => how far along it is.
	 *
	 * @return array<string, int>
	 */
	private static function tracked(): array {
		return array(
			'processing'    => 0,
			self::PREPARING => 1,
			self::SHIPPING  => 2,
		);
	}

	/**
	 * Hourly run: the orders sent to Dropi that are not finished, least recently checked first.
	 */
	public static function run(): void {
		if ( ! Settings::get( 'tracking' ) || '' === Settings::token() ) {
			return;
		}
		$orders = wc_get_orders(
			array(
				'status'     => array_keys( self::tracked() ),
				'limit'      => -1,
				'return'     => 'ids',
				'meta_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Few orders, once an hour.
					array(
						'key'     => Orders::META_STATE,
						'value'   => array( Orders::STATE_SENT, Orders::STATE_PARTIAL ),
						'compare' => 'IN',
					),
				),
			)
		);
		$queue  = array();
		foreach ( $orders as $id ) {
			$order = wc_get_order( $id );
			if ( $order instanceof WC_Order ) {
				$queue[ $id ] = array( (int) $order->get_meta( self::META_CHECKED ), $order );
			}
		}
		uasort(
			$queue,
			static function ( $a, $b ) {
				return $a[0] <=> $b[0];
			}
		);
		foreach ( array_slice( $queue, 0, self::LIMIT, true ) as $item ) {
			self::check( $item[1] );
		}
	}

	/**
	 * «Dropi: consultar el estado» in the order's actions.
	 *
	 * @param array<string, string> $actions Actions.
	 * @param WC_Order|null         $order   Order.
	 * @return array<string, string>
	 */
	public static function order_actions( $actions, $order = null ) {
		if ( $order instanceof WC_Order && ! array_filter( array_column( (array) $order->get_meta( Orders::META_SENT ), 'id' ) ) ) {
			return $actions;
		}
		$actions[ self::ACTION ] = __( 'Dropi: consultar el estado ahora', 'dropi-chile-woocommerce' );
		return $actions;
	}

	/**
	 * Runs the action chosen in the order screen (also with «Seguimiento» off: it is a manual
	 * check, but the status only changes when «Seguimiento» is on).
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_action( $order ): void {
		if ( $order instanceof WC_Order && current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			self::check( $order, true );
		}
	}

	/*
	 * Checking an order.
	 */

	/**
	 * Reads the order's Dropi orders and moves the WooCommerce order forward.
	 *
	 * @param WC_Order $order  Order.
	 * @param bool     $manual From the order screen: always leaves a note.
	 * @return string Stage of the order, or '' when nothing could be read.
	 */
	public static function check( WC_Order $order, bool $manual = false ): string {
		$sent     = (array) $order->get_meta( Orders::META_SENT );
		$stages   = array();
		$problems = array();
		$read     = false;

		foreach ( $sent as $supplier => $row ) {
			$dropi_id = (int) ( $row['id'] ?? 0 );
			if ( ! $dropi_id ) {
				continue;
			}
			$data = self::fetch( $dropi_id );
			if ( is_wp_error( $data ) ) {
				Logger::warning( sprintf( 'Seguimiento, pedido %d: Dropi %d no se pudo leer. %s', $order->get_id(), $dropi_id, $data->get_error_message() ) );
				if ( $manual ) {
					/* translators: 1: Dropi order id, 2: error. */
					$order->add_order_note( sprintf( __( 'Dropi: no se pudo consultar el pedido #%1$d. %2$s', 'dropi-chile-woocommerce' ), $dropi_id, $data->get_error_message() ) );
				}
				continue;
			}
			$read   = true;
			$status = $data['status'];
			$stage  = self::stage( $status );
			$old    = (string) ( $row['status'] ?? '' );

			if ( $status !== $old ) {
				/* translators: 1: Dropi order id, 2: Dropi status. */
				$order->add_order_note( sprintf( __( 'Dropi: el pedido #%1$d pasó a «%2$s».', 'dropi-chile-woocommerce' ), $dropi_id, '' !== $status ? $status : '?' ) );
				if ( in_array( $stage, array( self::STAGE_PROBLEM, self::STAGE_CANCELLED, self::STAGE_RETURNED, self::STAGE_UNKNOWN ), true ) ) {
					$problems[] = sprintf(
						/* translators: 1: Dropi order id, 2: Dropi status. */
						__( 'El pedido #%1$d de Dropi está en «%2$s».', 'dropi-chile-woocommerce' ),
						$dropi_id,
						'' !== $status ? $status : __( 'sin estado', 'dropi-chile-woocommerce' )
					) . ( '' !== ( $data['detail'] ?? '' ) ? ' ' . sprintf(
						/* translators: %s: incidence reported by the carrier. */
						__( 'Novedad: %s', 'dropi-chile-woocommerce' ),
						$data['detail']
					) : '' );
				}
			} elseif ( $manual ) {
				/* translators: 1: Dropi order id, 2: Dropi status. */
				$order->add_order_note( sprintf( __( 'Dropi: el pedido #%1$d sigue en «%2$s».', 'dropi-chile-woocommerce' ), $dropi_id, $status ) );
			}

			$sent[ $supplier ]['status'] = $status;
			foreach ( array( 'guide', 'carrier' ) as $key ) {
				if ( '' !== $data[ $key ] ) {
					$sent[ $supplier ][ $key ] = $data[ $key ];
				}
			}
			$stages[] = $stage;
		}

		$order->update_meta_data( Orders::META_SENT, $sent );
		$order->update_meta_data( self::META_CHECKED, time() );
		$order->save();

		if ( $problems ) {
			self::notify( $order, $problems );
		}
		if ( ! $read ) {
			return '';
		}

		$stage = self::overall( $stages );
		if ( Settings::get( 'tracking' ) ) {
			self::move( $order, $stage );
		}
		return $stage;
	}

	/**
	 * Reads one Dropi order (GET orders/myorders/{id}): status, guide, carrier and the latest
	 * incidence ('' when Dropi does not give them).
	 *
	 * @param int $dropi_id Dropi order id.
	 * @return array{status: string, guide: string, carrier: string, detail: string}|WP_Error
	 */
	public static function fetch( int $dropi_id ) {
		$response = Api::request( 'GET', 'orders/myorders/' . $dropi_id );
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		// Documented answer: {isSuccess, status (HTTP code), objects: {the order}}.
		$data = is_array( $response['objects'] ?? null ) ? $response['objects'] : array();
		if ( isset( $data[0] ) && is_array( $data[0] ) ) {
			$data = $data[0];
		}

		$result = array(
			// Not "state": in a Dropi order it is the region.
			'status'  => self::first( $data, array( 'status' ) ),
			'guide'   => self::first( $data, array( 'shipping_guide', 'guide' ) ),
			'carrier' => self::first( $data, array( 'shipping_company', 'distribution_company.name', 'distributionCompany.name' ) ),
			'detail'  => self::incidence( $data ),
		);
		if ( '' === $result['status'] ) {
			// The answer's shape, without values, to adjust the keys above.
			Logger::warning( sprintf( 'Seguimiento: Dropi %d no trae estado. Claves: %s', $dropi_id, implode( ', ', array_keys( $data ) ) ) );
		}
		return (array) apply_filters( 'dropi_chile_tracking_data', $result, $data, $dropi_id );
	}

	/**
	 * Text of the latest incidence (novedad) in the order's history, if Dropi gives one.
	 *
	 * @param array<string, mixed> $data Dropi order.
	 */
	private static function incidence( array $data ): string {
		$history = is_array( $data['history'] ?? null ) ? $data['history'] : array();
		foreach ( array_reverse( $history ) as $entry ) {
			$text = is_array( $entry ) ? self::first( $entry, array( 'novedad_servientrega', 'novedad', 'incidence' ) ) : '';
			if ( '' !== $text ) {
				return $text;
			}
		}
		return self::first( $data, array( 'novedad_servientrega' ) );
	}

	/**
	 * First non-empty text among some keys ("a.b" reads $data['a']['b']).
	 *
	 * @param array<string, mixed> $data Data.
	 * @param string[]             $keys Keys.
	 */
	private static function first( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			$value = $data;
			foreach ( explode( '.', $key ) as $part ) {
				$value = is_array( $value ) && isset( $value[ $part ] ) ? $value[ $part ] : null;
			}
			if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
				return sanitize_text_field( (string) $value );
			}
		}
		return '';
	}

	/**
	 * Stage of a Dropi status. Dropi and each carrier have their own names, so it goes by words
	 * (filter dropi_chile_tracking_stage for one the plugin gets wrong).
	 *
	 * @param string $status Dropi status.
	 */
	public static function stage( string $status ): string {
		$text = strtoupper( remove_accents( str_replace( array( '_', '-' ), ' ', $status ) ) );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
		$has  = static function ( string ...$words ) use ( $text ): bool {
			foreach ( $words as $word ) {
				if ( preg_match( '/\b' . preg_quote( $word, '/' ) . '/', $text ) ) {
					return true;
				}
			}
			return false;
		};

		if ( '' === $text ) {
			$stage = self::STAGE_UNKNOWN;
		} elseif ( $has( 'DEVOLUCION', 'DEVUELT', 'DEV ' ) ) {
			$stage = self::STAGE_RETURNED;
		} elseif ( $has( 'CANCELAD', 'RECHAZAD', 'ANULAD' ) ) {
			$stage = self::STAGE_CANCELLED;
		} elseif ( $has( 'NO ENTREGADO', 'SINIESTRO', 'INCAUTADO', 'INDEMNIZ', 'COMPENSACION', 'EXTRAVI', 'PERDID' ) || ( $has( 'NOVEDAD' ) && ! $has( 'SOLUCIONAD' ) ) ) {
			$stage = self::STAGE_PROBLEM;
		} elseif ( $has( 'ENTREGADO A TRANSPORTADORA', 'ENTREGADA A CONEXIONES' ) ) {
			$stage = self::STAGE_SHIPPING;
		} elseif ( $has( 'ENTREGADO', 'ENTREGADA', 'ENTREGA EXITOSA', 'ENTREGA VERIFICADA', 'ENTREGA DIGITALIZADA', 'DESPACHO EFECTIVO' ) || 'ENTREGA' === $text ) {
			$stage = self::STAGE_DELIVERED;
		} elseif ( $has( 'TRANSITO', 'TRANSPORTE', 'REPARTO', 'RUTA', 'CAMINO', 'DISTRIBUCION', 'DESPACHAD', 'TERMINAL', 'DESTINO', 'OFICINA', 'TRASLADO', 'VIAJANDO', 'SOLUCIONAD', 'INTENTO', 'REEXPEDICION', 'REDIRECCIONAD' ) ) {
			$stage = self::STAGE_SHIPPING;
		} elseif ( $has( 'GUIA', 'GENERADA', 'PREPARAD', 'ALISTAMIENTO', 'BODEGA', 'RECOGID', 'RECIBIDO', 'RECOLECCION', 'PROCESAMIENTO', 'EN PROCESO', 'ADMITID', 'INGRES', 'AGENDAD', 'PRODUCIDA' ) ) {
			$stage = self::STAGE_PREPARING;
		} elseif ( $has( 'PENDIENTE', 'CONFIRMAD' ) ) {
			$stage = self::STAGE_WAITING;
		} else {
			$stage = self::STAGE_UNKNOWN;
		}
		return (string) apply_filters( 'dropi_chile_tracking_stage', $stage, $status );
	}

	/**
	 * Stage of the whole order: the slowest of its Dropi orders. Cancelled ones do not count;
	 * «returned» only when all came back. Problems and unknown statuses stop it where it is.
	 *
	 * @param string[] $stages Stages of its Dropi orders.
	 */
	public static function overall( array $stages ): string {
		$stages = array_values( array_diff( $stages, array( self::STAGE_CANCELLED ) ) );
		if ( ! $stages ) {
			return self::STAGE_CANCELLED;
		}
		if ( array_intersect( $stages, array( self::STAGE_PROBLEM, self::STAGE_UNKNOWN ) ) ) {
			return self::STAGE_PROBLEM;
		}
		if ( ! array_diff( $stages, array( self::STAGE_RETURNED ) ) ) {
			return self::STAGE_RETURNED;
		}
		$order = array( self::STAGE_WAITING, self::STAGE_PREPARING, self::STAGE_SHIPPING, self::STAGE_DELIVERED );
		$min   = count( $order ) - 1;
		foreach ( $stages as $stage ) {
			$position = array_search( $stage, $order, true );
			if ( false !== $position ) {
				$min = min( $min, (int) $position );
			}
		}
		return $order[ $min ];
	}

	/**
	 * Moves the WooCommerce order to the stage's status, forward only.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $stage Stage.
	 */
	private static function move( WC_Order $order, string $stage ): void {
		$targets = array(
			self::STAGE_PREPARING => array( self::PREPARING, 1 ),
			self::STAGE_SHIPPING  => array( self::SHIPPING, 2 ),
			self::STAGE_DELIVERED => array( 'completed', 3 ),
			self::STAGE_RETURNED  => array( self::RETURNED, 4 ),
		);
		$tracked = self::tracked();
		$current = $order->get_status();
		if ( ! isset( $targets[ $stage ], $tracked[ $current ] ) || $targets[ $stage ][1] <= $tracked[ $current ] ) {
			return;
		}
		$order->update_status( $targets[ $stage ][0], __( 'Dropi:', 'dropi-chile-woocommerce' ) );
		Logger::info( sprintf( 'Seguimiento, pedido %d: %s → %s.', $order->get_id(), $current, $targets[ $stage ][0] ) );
	}

	/**
	 * E-mail to the store about Dropi orders that need a look.
	 *
	 * @param WC_Order $order    Order.
	 * @param string[] $problems What happened.
	 */
	private static function notify( WC_Order $order, array $problems ): void {
		wp_mail(
			Settings::notify_email(),
			sprintf(
				/* translators: 1: site name, 2: order number. */
				__( '[%1$s] Dropi: revisa el pedido %2$s', 'dropi-chile-woocommerce' ),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				$order->get_order_number()
			),
			implode( "\n", $problems ) . "\n\n"
				. __( 'Si es una novedad, tienes 72 horas hábiles para ingresar una solución en Dropi; si no, el paquete vuelve al proveedor.', 'dropi-chile-woocommerce' ) . "\n\n"
				. $order->get_edit_order_url() . "\n"
		);
	}
}
