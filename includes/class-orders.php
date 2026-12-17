<?php
/**
 * Orders sent to Dropi.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Order;
use WC_Order_Item_Product;
use WC_Product;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Sends the Dropi products of an order to Dropi, one Dropi order per supplier.
 *
 * - Settings «Cuándo enviar pedidos»: off; log (writes what it would send, sends nothing);
 *   manual (button in the order); auto (when the order becomes «Procesando», in the
 *   background).
 * - Checked before sending: commune and region in Dropi, products with supplier, phone,
 *   coverage for the payment type, profit per supplier. Nothing is sent if one fails.
 * - A supplier that already has a Dropi id is never sent again; «Reintentar» sends what is
 *   missing. Creating is never repeated on its own: a timeout may still have created it.
 * - Every attempt leaves an order note; failures send an e-mail to the store.
 */
final class Orders {

	const HOOK             = 'dropi_chile_send_order';
	const META_SENT        = '_dropi_chile_orders';
	const META_ERROR       = '_dropi_chile_order_error';
	const META_STATE       = '_dropi_chile_order_state';
	const META_WEIGHT_NOTE = '_dropi_chile_weight_note';

	/**
	 * Package key of each supplier's order, from the last build().
	 *
	 * @var array<int, string>
	 */
	private static array $keys = array();
	const ACTION               = 'dropi_chile_send';
	const LOCK_PREFIX          = 'dropi_chile_lock_';

	// Order states in the plugin (META_STATE).
	const STATE_SENT     = 'sent';
	const STATE_PARTIAL  = 'partial';
	const STATE_ERROR    = 'error';
	const STATE_FUNDS    = 'funds';
	const STATE_UNKNOWN  = 'unknown';
	const STATE_LOGGED   = 'logged';
	const STATE_BLOCKED  = 'blocked';
	const STATE_NO_DROPI = 'none';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'on_processing' ) );
		add_action( 'woocommerce_order_status_processing', array( __CLASS__, 'weight_note' ), 5 );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( 'woocommerce_order_status_cancelled', array( __CLASS__, 'on_cancelled' ) );

		if ( is_admin() ) {
			add_filter( 'woocommerce_order_actions', array( __CLASS__, 'order_actions' ), 10, 2 );
			add_action( 'woocommerce_order_action_' . self::ACTION, array( __CLASS__, 'order_action' ) );
			add_action( 'add_meta_boxes', array( __CLASS__, 'meta_box' ) );
		}
	}

	/*
	 * Triggers.
	 */

	/**
	 * «Procesando»: queues the order in modes log and auto.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_processing( $order_id ): void {
		$mode = Settings::get( 'order_mode' );
		if ( ! in_array( $mode, array( 'log', 'auto' ), true ) ) {
			return;
		}
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || ! self::dropi_items( $order ) ) {
			return;
		}
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array( (int) $order_id ), 'dropi-chile' );
		} else {
			self::run( (int) $order_id );
		}
	}

	/**
	 * «Cancelado»: cancels in Dropi the orders that still wait for confirmation there
	 * (PENDIENTE CONFIRMACION), so the wallet gets the shipping back. Any other state is left
	 * alone with a note: the supplier may already be preparing it.
	 *
	 * @param int $order_id Order id.
	 */
	public static function on_cancelled( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$sent = (array) $order->get_meta( self::META_SENT );
		foreach ( $sent as $supplier => $entry ) {
			$dropi_id = (int) ( $entry['id'] ?? 0 );
			if ( $dropi_id <= 0 || 'CANCELADO' === ( $entry['status'] ?? '' ) ) {
				continue;
			}
			$current = Api::request( 'GET', 'orders/myorders/' . $dropi_id );
			$status  = is_wp_error( $current ) ? '' : (string) ( $current['objects']['status'] ?? '' );
			if ( 'CANCELADO' === $status ) {
				$sent[ $supplier ]['status'] = 'CANCELADO';
				/* translators: %d: Dropi order id. */
				$order->add_order_note( sprintf( __( 'Dropi: el pedido #%d ya estaba cancelado allá.', 'dropi-chile-woocommerce' ), $dropi_id ) );
				continue;
			}
			if ( 'PENDIENTE CONFIRMACION' !== $status ) {
				$order->add_order_note(
					'' === $status
						/* translators: %d: Dropi order id. */
						? sprintf( __( 'Dropi: no se pudo revisar el pedido #%d para cancelarlo. Cancélalo en el panel de Dropi si corresponde.', 'dropi-chile-woocommerce' ), $dropi_id )
						/* translators: 1: Dropi order id, 2: its status in Dropi. */
						: sprintf( __( 'Dropi: el pedido #%1$d está en «%2$s», no se canceló allá. Revísalo en el panel de Dropi.', 'dropi-chile-woocommerce' ), $dropi_id, $status )
				);
				continue;
			}
			$result = Api::cancel_order( $dropi_id );
			if ( is_wp_error( $result ) ) {
				/* translators: 1: Dropi order id, 2: error. */
				$order->add_order_note( sprintf( __( 'Dropi: no se pudo cancelar el pedido #%1$d (%2$s). Cancélalo en el panel de Dropi.', 'dropi-chile-woocommerce' ), $dropi_id, $result->get_error_message() ) );
				continue;
			}
			$sent[ $supplier ]['status'] = 'CANCELADO';
			/* translators: %d: Dropi order id. */
			$order->add_order_note( sprintf( __( 'Dropi: pedido #%d cancelado; el envío vuelve a la wallet.', 'dropi-chile-woocommerce' ), $dropi_id ) );
			Logger::info( sprintf( 'Pedido %d: cancelado en Dropi (#%d).', $order->get_id(), $dropi_id ) );
		}
		$order->update_meta_data( self::META_SENT, $sent );
		$order->save();
	}

	/**
	 * Note on the order, once, when a supplier's package weighs more than the carriers'
	 * agreed rate covers: Dropi may bill the excess.
	 *
	 * @param int $order_id Order id.
	 */
	public static function weight_note( $order_id ): void {
		$order = wc_get_order( $order_id );
		if ( ! $order instanceof WC_Order || $order->get_meta( self::META_WEIGHT_NOTE ) ) {
			return;
		}
		$lines = self::heavy_packages( $order );
		if ( ! $lines ) {
			return;
		}
		$order->add_order_note( implode( ' ', $lines ) );
		$order->update_meta_data( self::META_WEIGHT_NOTE, '1' );
		$order->save_meta_data();
	}

	/**
	 * Packages heavier than the carriers' agreed rate to the order's commune, as warnings.
	 *
	 * @param WC_Order $order Order.
	 * @return string[]
	 */
	public static function heavy_packages( WC_Order $order ): array {
		$destination = Dropi_Map::order_destination( $order );
		$max         = Coverage::max_kg( is_wp_error( $destination ) ? '' : (string) $destination['cut'] );
		$unit        = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		$lines       = array();
		foreach ( self::dropi_items( $order ) as $supplier => $items ) {
			$kg = 0.0;
			foreach ( $items as $line ) {
				$weight = (float) $line['product']->get_weight();
				$kg    += $weight > 0 ? (float) wc_get_weight( $weight, 'kg', $unit ) * (int) $line['item']->get_quantity() : 0.0;
			}
			if ( $kg > $max ) {
				$lines[] = sprintf(
					/* translators: 1: supplier id, 2: weight in kg, 3: agreed weight in kg. */
					__( 'Dropi: el paquete del proveedor %1$d pesa %2$s kg, sobre los %3$s kg que cubre la tarifa a esta comuna. El courier puede cobrar el exceso.', 'dropi-chile-woocommerce' ),
					$supplier,
					number_format_i18n( $kg, 2 ),
					number_format_i18n( $max )
				);
			}
		}
		return $lines;
	}

	/**
	 * Background run: sends (auto) or writes what it would send (log).
	 *
	 * @param int $order_id Order id.
	 */
	public static function run( $order_id ): void {
		$order = wc_get_order( (int) $order_id );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$mode = Settings::get( 'order_mode' );
		if ( 'auto' === $mode ) {
			self::send( $order );
		} elseif ( 'log' === $mode ) {
			self::send( $order, true );
		}
	}

	/**
	 * «Enviar a Dropi» in the order's actions.
	 *
	 * @param array<string, string> $actions Actions.
	 * @param WC_Order|null         $order   Order (WooCommerce 8.x+).
	 * @return array<string, string>
	 */
	public static function order_actions( $actions, $order = null ) {
		if ( $order instanceof WC_Order && ! self::dropi_items( $order ) ) {
			return $actions;
		}
		$mode = Settings::get( 'order_mode' );
		if ( 'off' === $mode ) {
			return $actions;
		}
		$actions[ self::ACTION ] = 'log' === $mode
			? __( 'Dropi: anotar lo que se enviaría (solo registro)', 'dropi-chile-woocommerce' )
			: __( 'Dropi: enviar lo que falta', 'dropi-chile-woocommerce' );
		return $actions;
	}

	/**
	 * Runs the action chosen in the order screen.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function order_action( $order ): void {
		if ( ! $order instanceof WC_Order || ! current_user_can( 'manage_woocommerce' ) ) { // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return;
		}
		$mode = Settings::get( 'order_mode' );
		if ( 'off' !== $mode ) {
			self::send( $order, 'log' === $mode );
		}
	}

	/*
	 * Sending.
	 */

	/**
	 * Dropi items of an order, by supplier.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, array<int, array{item: WC_Order_Item_Product, product: WC_Product, parent: WC_Product}>>
	 */
	public static function dropi_items( WC_Order $order ): array {
		$suppliers = array();
		foreach ( $order->get_items() as $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$product = $item->get_product();
			$parent  = $item->get_product_id() ? wc_get_product( $item->get_product_id() ) : null;
			if ( ! $product instanceof WC_Product || ! $parent instanceof WC_Product || ! $parent->get_meta( Importer::META_ID ) ) {
				continue;
			}
			$suppliers[ (int) $parent->get_meta( Importer::META_SUPPLIER_ID ) ][] = array(
				'item'    => $item,
				'product' => $product,
				'parent'  => $parent,
			);
		}
		return $suppliers;
	}

	/**
	 * Whether the order is paid on delivery.
	 *
	 * @param WC_Order $order Order.
	 */
	public static function is_cod( WC_Order $order ): bool {
		return in_array( $order->get_payment_method(), Coverage::cod_gateways(), true );
	}

	/**
	 * A Chilean phone as 9 digits (912345678), or '' when it is not one.
	 *
	 * @param string $phone Phone as typed.
	 */
	public static function phone( string $phone ): string {
		$digits = (string) preg_replace( '/\D+/', '', $phone );
		if ( 11 === strlen( $digits ) && str_starts_with( $digits, '56' ) ) {
			$digits = substr( $digits, 2 );
		}
		return 9 === strlen( $digits ) ? $digits : '';
	}

	/**
	 * Dropi orders of the order, one per supplier.
	 *
	 * @param WC_Order $order Order.
	 * @return array<int, array<string, mixed>|WP_Error> Supplier id => Dropi order, or the reason it cannot be sent.
	 */
	public static function build( WC_Order $order ): array {
		$suppliers = self::dropi_items( $order );
		if ( ! $suppliers ) {
			return array();
		}

		$destination = Dropi_Map::order_destination( $order );
		if ( is_wp_error( $destination ) ) {
			return array_fill_keys( array_keys( $suppliers ), $destination );
		}

		$cod      = self::is_cod( $order );
		$coverage = Coverage::dropi( $destination['cut'] );
		if ( ! $coverage['carriers'] || ( $cod && ! $coverage['cod_carriers'] ) ) {
			$error = new WP_Error(
				'dropi_chile_no_coverage',
				sprintf(
					/* translators: %s: commune name. */
					$cod ? __( 'Dropi: ningún courier cobra al recibir en %s.', 'dropi-chile-woocommerce' ) : __( 'Dropi: ningún courier llega a %s.', 'dropi-chile-woocommerce' ),
					Communes::name( $destination['cut'] )
				)
			);
			return array_fill_keys( array_keys( $suppliers ), $error );
		}

		$group = $order->has_shipping_address() ? 'shipping' : 'billing';
		$phone = self::phone( (string) ( $order->get_shipping_phone() ? $order->get_shipping_phone() : $order->get_billing_phone() ) );
		if ( '' === $phone ) {
			$error = new WP_Error( 'dropi_chile_phone', __( 'Dropi: el teléfono no es un número chileno de 9 dígitos.', 'dropi-chile-woocommerce' ) );
			return array_fill_keys( array_keys( $suppliers ), $error );
		}

		// Shipping and fees the customer paid, split among suppliers by their worth.
		$worth = array();
		foreach ( $suppliers as $supplier => $lines ) {
			$worth[ $supplier ] = 0.0;
			foreach ( $lines as $line ) {
				$worth[ $supplier ] += (float) $line['item']->get_total() + (float) $line['item']->get_total_tax();
			}
		}
		$extra     = (float) $order->get_shipping_total() + (float) $order->get_shipping_tax() + (float) $order->get_total_fees();
		$all_worth = array_sum( $worth );

		/**
		 * Notes for the courier, e.g. from another plugin's delivery notes field.
		 *
		 * @param string   $notes Customer's note.
		 * @param WC_Order $order Order.
		 */
		$notes = (string) apply_filters( 'dropi_chile_order_notes', (string) $order->get_customer_note(), $order );

		$carriers = self::carriers( $order );

		$orders = array();
		foreach ( $suppliers as $supplier => $lines ) {
			if ( $supplier <= 0 ) {
				$orders[ $supplier ] = new WP_Error( 'dropi_chile_no_supplier', __( 'Dropi: hay productos sin proveedor; vuelve a importarlos.', 'dropi-chile-woocommerce' ) );
				continue;
			}

			$share    = $all_worth > 0 ? $extra * $worth[ $supplier ] / $all_worth : 0.0;
			$total    = $worth[ $supplier ] + $share;
			$cost     = 0.0;
			$products = array();
			$details  = array();
			foreach ( $lines as $line ) {
				$item     = $line['item'];
				$product  = $line['product'];
				$quantity = max( 1, (int) $item->get_quantity() );
				$paid     = (float) $item->get_total() + (float) $item->get_total_tax();
				$paid    += $worth[ $supplier ] > 0 ? $share * $paid / $worth[ $supplier ] : 0.0;
				$cost    += (float) $product->get_meta( Importer::META_COST ) * $quantity;

				$entry = array(
					'id'       => (int) $line['parent']->get_meta( Importer::META_ID ),
					'name'     => $item->get_name(),
					'type'     => $product->is_type( 'variation' ) ? 'VARIABLE' : 'SIMPLE',
					'quantity' => $quantity,
					'price'    => round( $paid / $quantity, wc_get_price_decimals() ),
					'user_id'  => $supplier,
				);
				if ( $product->is_type( 'variation' ) ) {
					$variation_id = (int) $product->get_meta( Importer::META_VARIATION_ID );
					if ( $variation_id <= 0 ) {
						$orders[ $supplier ] = new WP_Error( 'dropi_chile_no_variation', __( 'Dropi: una variación no tiene id de Dropi; vuelve a importar el producto.', 'dropi-chile-woocommerce' ) );
						continue 2;
					}
					$entry['variation_id'] = $variation_id;
					$details[]             = $quantity . ' x ' . $item->get_name();
				}
				$products[] = $entry;
			}

			$profit = $total - $cost - Pricing::shipping();
			if ( $profit <= 0 ) {
				$orders[ $supplier ] = new WP_Error(
					'dropi_chile_no_profit',
					sprintf(
						/* translators: 1: supplier id, 2: what the customer pays, 3: cost plus estimated shipping. */
						__( 'Dropi: el pedido del proveedor %1$d no deja ganancia (cobrado $%2$s, costo y despacho $%3$s).', 'dropi-chile-woocommerce' ),
						$supplier,
						number_format_i18n( $total ),
						number_format_i18n( $cost + Pricing::shipping() )
					)
				);
				continue;
			}

			$address = trim( $order->{"get_{$group}_address_1"}() . ' ' . $order->{"get_{$group}_address_2"}() );
			$note    = trim( $notes . ( $details ? ' -- ' . implode( ' -- ', $details ) : '' ) );

			$orders[ $supplier ] = array(
				'total_order'                 => round( $total, wc_get_price_decimals() ),
				'notes'                       => $note,
				'name'                        => $order->{"get_{$group}_first_name"}(),
				'surname'                     => $order->{"get_{$group}_last_name"}(),
				'dir'                         => $address,
				'country'                     => 'CL',
				'state'                       => $destination['state'],
				'city'                        => $destination['city'],
				'phone'                       => $phone,
				'client_email'                => $order->get_billing_email(),
				'payment_method_id'           => 1,
				'status'                      => Settings::get( 'initial_status' ),
				'type'                        => 'FINAL_ORDER',
				'rate_type'                   => $cod ? 'CON RECAUDO' : 'SIN RECAUDO',
				'products'                    => $products,
				'calculate_costs_and_shiping' => true,
				'supplier_id'                 => $supplier,
				'shop_order_id'               => $order->get_id(),
			);
			// The carrier quoted at checkout; without it Dropi uses Blue Express.
			$key                     = Shipping_Quote::source( $lines[0]['product'] )['key'];
			self::$keys[ $supplier ] = $key;
			if ( ! empty( $carriers[ $key ] ) ) {
				$orders[ $supplier ]['distributionCompany'] = array( 'id' => (int) $carriers[ $key ] );
			}

			/**
			 * The order as it is sent to Dropi, one per supplier.
			 *
			 * @param array    $payload  Dropi order.
			 * @param WC_Order $order    Order.
			 * @param int      $supplier Supplier id.
			 */
			$orders[ $supplier ] = (array) apply_filters( 'dropi_chile_order_payload', $orders[ $supplier ], $order, $supplier );
		}

		return $orders;
	}

	/**
	 * Carrier chosen for each warehouse at checkout (shipping lines of «Envío Dropi»).
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, int> Package key => Dropi carrier id.
	 */
	public static function carriers( WC_Order $order ): array {
		return self::line_map( $order, Shipping_Quote::META_CARRIERS );
	}

	/**
	 * What each warehouse's shipment was quoted to cost the store at checkout.
	 *
	 * @param WC_Order $order Order.
	 * @return array<string, int> Package key => CLP.
	 */
	public static function quoted( WC_Order $order ): array {
		return self::line_map( $order, Shipping_Quote::META_QUOTED );
	}

	/**
	 * A JSON key => int meta of the shipping lines, merged.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $meta  Meta key.
	 * @return array<string, int>
	 */
	private static function line_map( WC_Order $order, string $meta ): array {
		$carriers = array();
		foreach ( $order->get_items( 'shipping' ) as $line ) {
			$chosen = json_decode( (string) $line->get_meta( $meta ), true );
			foreach ( is_array( $chosen ) ? $chosen : array() as $key => $id ) {
				if ( (int) $id > 0 ) {
					$carriers[ (string) $key ] = (int) $id;
				}
			}
		}
		return $carriers;
	}

	/**
	 * Sends what is missing (or, with $dry, writes what it would send).
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $dry   Only write it down.
	 * @return string Plugin state of the order (STATE_*).
	 */
	public static function send( WC_Order $order, bool $dry = false ): string {
		$lock = self::LOCK_PREFIX . $order->get_id();
		// add_option() fails when the option exists: only one request sends an order at a time.
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( (int) get_option( $lock ) > time() - 5 * MINUTE_IN_SECONDS ) {
				$order->add_order_note( __( 'Dropi: ya se está enviando este pedido; no se envió de nuevo.', 'dropi-chile-woocommerce' ) );
				return (string) $order->get_meta( self::META_STATE );
			}
			update_option( $lock, time(), false ); // A stale lock from a request that died.
		}

		try {
			return self::send_locked( $order, $dry );
		} finally {
			delete_option( $lock );
		}
	}

	/**
	 * See send().
	 *
	 * @param WC_Order $order Order.
	 * @param bool     $dry   Only write it down.
	 */
	private static function send_locked( WC_Order $order, bool $dry ): string {
		$order = wc_get_order( $order->get_id() ); // Fresh meta.
		$sent  = (array) $order->get_meta( self::META_SENT );
		$built = self::build( $order );
		if ( ! $built ) {
			$order->update_meta_data( self::META_STATE, self::STATE_NO_DROPI );
			$order->save();
			return self::STATE_NO_DROPI;
		}

		// Nothing is sent while something blocks it: every supplier or none.
		$blocking = array_filter( $built, 'is_wp_error' );
		if ( $blocking ) {
			$messages = array_unique( array_map( static fn( WP_Error $error ) => $error->get_error_message(), $blocking ) );
			/* translators: %s: reasons. */
			$text = sprintf( __( 'Dropi: no enviado. %s', 'dropi-chile-woocommerce' ), implode( ' ', $messages ) );
			return self::fail( $order, self::STATE_BLOCKED, $text, ! $dry );
		}

		$states = array();
		foreach ( $built as $supplier => $payload ) {
			if ( ! empty( $sent[ $supplier ]['id'] ) ) {
				$states[] = self::STATE_SENT;
				continue;
			}
			$summary = sprintf(
				/* translators: 1: supplier id, 2: units (e.g. «2 unidades»), 3: total, 4: CON/SIN RECAUDO, 5: commune in Dropi, 6: region code, 7: Dropi status. */
				__( 'proveedor %1$d, %2$s, $%3$s, %4$s, %5$s (%6$s), estado %7$s', 'dropi-chile-woocommerce' ),
				$supplier,
				self::units( (int) array_sum( wp_list_pluck( $payload['products'], 'quantity' ) ) ),
				number_format_i18n( $payload['total_order'] ),
				$payload['rate_type'],
				$payload['city'],
				$payload['state'],
				$payload['status']
			);
			if ( ! empty( $payload['distributionCompany']['id'] ) ) {
				/* translators: %s: carrier. */
				$summary .= ', ' . sprintf( __( 'courier %s', 'dropi-chile-woocommerce' ), Carriers::name( (int) $payload['distributionCompany']['id'] ) );
			}

			if ( $dry ) {
				/* translators: %s: summary. */
				$order->add_order_note( sprintf( __( 'Dropi (solo registro, no se envió): %s.', 'dropi-chile-woocommerce' ), $summary ) );
				Logger::info( sprintf( 'Pedido %d, solo registro.', $order->get_id() ), array( 'dropi_order' => self::without_customer( $payload ) ) );
				$states[] = self::STATE_LOGGED;
				continue;
			}

			$result = Api::create_order( $payload );
			if ( is_wp_error( $result ) ) {
				$state    = self::error_state( $result );
				$states[] = $state;
				Logger::error( sprintf( 'Pedido %d, proveedor %d: %s', $order->get_id(), $supplier, $result->get_error_message() ), array( 'dropi_order' => self::without_customer( $payload ) ) );
				$text = self::STATE_UNKNOWN === $state
					/* translators: 1: summary, 2: error. */
					? sprintf( __( 'Dropi: no se sabe si se creó (%1$s). %2$s Revisa en Dropi antes de reintentar.', 'dropi-chile-woocommerce' ), $summary, $result->get_error_message() )
					/* translators: 1: summary, 2: error. */
					: sprintf( __( 'Dropi: no enviado (%1$s). %2$s', 'dropi-chile-woocommerce' ), $summary, $result->get_error_message() );
				$order->add_order_note( $text );
				$order->update_meta_data( self::META_ERROR, $text );
				continue;
			}

			$dropi_id          = (int) ( $result['id'] ?? 0 );
			$sent[ $supplier ] = array(
				'id'     => $dropi_id,
				'status' => (string) ( $result['status'] ?? $payload['status'] ),
				'type'   => $payload['rate_type'],
				'total'  => $payload['total_order'],
				'date'   => time(),
			);
			$order->update_meta_data( self::META_SENT, $sent );
			$order->save_meta_data(); // Right away: a later failure must not lose this id.
			/* translators: 1: Dropi order id, 2: summary. */
			$order->add_order_note( sprintf( __( 'Dropi: pedido %1$s creado (%2$s).', 'dropi-chile-woocommerce' ), $dropi_id ? '#' . $dropi_id : __( 'sin id', 'dropi-chile-woocommerce' ), $summary ) );
			Logger::info( sprintf( 'Pedido %d, proveedor %d: creado en Dropi con id %d.', $order->get_id(), $supplier, $dropi_id ) );
			if ( $dropi_id ) {
				self::record_shipping( $order, $supplier, $dropi_id, $result, (int) ( self::quoted( $order )[ self::$keys[ $supplier ] ?? '' ] ?? 0 ) );
			}
			$states[] = self::STATE_SENT;
		}

		$state = self::overall( $states );
		$order->update_meta_data( self::META_STATE, $state );
		if ( in_array( $state, array( self::STATE_SENT, self::STATE_LOGGED ), true ) ) {
			$order->delete_meta_data( self::META_ERROR );
		}
		$order->save();

		if ( ! in_array( $state, array( self::STATE_SENT, self::STATE_LOGGED ), true ) ) {
			self::notify( $order, (string) $order->get_meta( self::META_ERROR ) );
		}
		return $state;
	}

	/**
	 * Writes down what Dropi charged the wallet for the shipment (`shipping_amount`, with the
	 * overweight when Dropi knows the product's weight) next to what was quoted at checkout,
	 * and leaves a note when it is more. Dropi's API does not quote overweight (tried on
	 * 2026-12-17): these notes are how the store learns each courier's charge per kg.
	 *
	 * @param WC_Order             $order    Order.
	 * @param int                  $supplier Supplier id.
	 * @param int                  $dropi_id Dropi order id.
	 * @param array<string, mixed> $created  Response of the creation.
	 * @param int                  $quoted   Quoted cost for the store (0: unknown).
	 */
	private static function record_shipping( WC_Order $order, int $supplier, int $dropi_id, array $created, int $quoted ): void {
		$amount = $created['shipping_amount'] ?? null;
		if ( null === $amount ) {
			$read   = Api::request( 'GET', 'orders/myorders/' . $dropi_id );
			$amount = is_wp_error( $read ) ? null : ( $read['shipping_amount'] ?? null );
		}
		if ( ! is_numeric( $amount ) ) {
			return;
		}
		$charged = (int) round( (float) $amount );
		$sent    = (array) $order->get_meta( self::META_SENT );
		if ( isset( $sent[ $supplier ] ) ) {
			$sent[ $supplier ]['shipping'] = $charged;
			$sent[ $supplier ]['quoted']   = $quoted;
			$order->update_meta_data( self::META_SENT, $sent );
			$order->save_meta_data();
		}
		if ( $quoted > 0 && $charged > $quoted ) {
			$order->add_order_note(
				sprintf(
					/* translators: 1: Dropi order id, 2: amount charged, 3: amount quoted, 4: difference, 5: package weight in kg. */
					__( 'Dropi: el envío del pedido #%1$d costó $%2$s y se cotizó en $%3$s ($%4$s más; paquete de %5$s kg). Si es por sobrepeso, ajusta «Por kg extra» del courier en Ajustes > Envíos.', 'dropi-chile-woocommerce' ),
					$dropi_id,
					number_format_i18n( $charged ),
					number_format_i18n( $quoted ),
					number_format_i18n( $charged - $quoted ),
					wc_format_localized_decimal( (string) self::package_kg( $order, self::$keys[ $supplier ] ?? '' ) )
				)
			);
		} else {
			/* translators: 1: Dropi order id, 2: amount charged. */
			$order->add_order_note( sprintf( __( 'Dropi: el envío del pedido #%1$d costó $%2$s.', 'dropi-chile-woocommerce' ), $dropi_id, number_format_i18n( $charged ) ) );
		}
	}

	/**
	 * Weight of one warehouse's package in an order, as the store entered it.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $key   Package key.
	 */
	private static function package_kg( WC_Order $order, string $key ): float {
		$kg = 0.0;
		foreach ( $order->get_items() as $item ) {
			$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
			if ( $product && Shipping_Quote::source( $product )['key'] === $key ) {
				$kg += (float) wc_get_weight( (float) $product->get_weight(), 'kg' ) * $item->get_quantity();
			}
		}
		return round( $kg, 2 );
	}

	/**
	 * «1 unidad», «2 unidades».
	 *
	 * @param int $count Units.
	 */
	private static function units( int $count ): string {
		/* translators: %d: number of units. */
		return sprintf( _n( '%d unidad', '%d unidades', $count, 'dropi-chile-woocommerce' ), $count );
	}

	/**
	 * Plugin state for an API error.
	 *
	 * @param WP_Error $error Error.
	 */
	private static function error_state( WP_Error $error ): string {
		if ( in_array( $error->get_error_code(), array( 'dropi_chile_network', 'dropi_chile_server', 'dropi_chile_bad_response' ), true ) ) {
			return self::STATE_UNKNOWN; // Dropi may have created it.
		}
		if ( preg_match( '/saldo|wallet|fondos|insuficiente/i', $error->get_error_message() ) ) {
			return self::STATE_FUNDS;
		}
		return self::STATE_ERROR;
	}

	/**
	 * One state from the suppliers' states, the worst first.
	 *
	 * @param string[] $states States.
	 */
	private static function overall( array $states ): string {
		foreach ( array( self::STATE_UNKNOWN, self::STATE_FUNDS, self::STATE_ERROR ) as $bad ) {
			if ( in_array( $bad, $states, true ) ) {
				return in_array( self::STATE_SENT, $states, true ) ? self::STATE_PARTIAL : $bad;
			}
		}
		return in_array( self::STATE_LOGGED, $states, true ) ? self::STATE_LOGGED : self::STATE_SENT;
	}

	/**
	 * Notes a failure, saves the state and tells the store.
	 *
	 * @param WC_Order $order  Order.
	 * @param string   $state  State.
	 * @param string   $text   Message.
	 * @param bool     $notify Send the e-mail.
	 */
	private static function fail( WC_Order $order, string $state, string $text, bool $notify ): string {
		$order->add_order_note( $text );
		$order->update_meta_data( self::META_STATE, $state );
		$order->update_meta_data( self::META_ERROR, $text );
		$order->save();
		Logger::warning( sprintf( 'Pedido %d: %s', $order->get_id(), $text ) );
		if ( $notify ) {
			self::notify( $order, $text );
		}
		return $state;
	}

	/**
	 * E-mail to the store about an order that was not sent.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $text  What happened.
	 */
	private static function notify( WC_Order $order, string $text ): void {
		wp_mail(
			Settings::notify_email(),
			sprintf(
				/* translators: 1: site name, 2: order number. */
				__( '[%1$s] Dropi: el pedido %2$s no se envió', 'dropi-chile-woocommerce' ),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				$order->get_order_number()
			),
			$text . "\n\n" . $order->get_edit_order_url() . "\n"
		);
	}

	/**
	 * A Dropi order without the customer's personal data, for the log.
	 *
	 * @param array<string, mixed> $payload Dropi order.
	 * @return array<string, mixed>
	 */
	private static function without_customer( array $payload ): array {
		foreach ( array( 'name', 'surname', 'dir', 'phone', 'client_email', 'notes' ) as $key ) {
			if ( isset( $payload[ $key ] ) ) {
				$payload[ $key ] = '[cliente]';
			}
		}
		return $payload;
	}

	/*
	 * Order screen.
	 */

	/**
	 * Box «Dropi» in the order screen (classic and HPOS).
	 */
	public static function meta_box(): void {
		$screens = array( 'shop_order' );
		if ( function_exists( 'wc_get_page_screen_id' ) ) {
			$screens[] = wc_get_page_screen_id( 'shop-order' );
		}
		foreach ( array_unique( $screens ) as $screen ) {
			add_meta_box( 'dropi-chile-order', __( 'Dropi', 'dropi-chile-woocommerce' ), array( __CLASS__, 'render_box' ), $screen, 'side', 'default' );
		}
	}

	/**
	 * Contents of the box.
	 *
	 * @param \WP_Post|WC_Order $post_or_order Order or its post.
	 */
	public static function render_box( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID ?? 0 );
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$suppliers = self::dropi_items( $order );
		if ( ! $suppliers ) {
			echo '<p>' . esc_html__( 'Este pedido no tiene productos de Dropi.', 'dropi-chile-woocommerce' ) . '</p>';
			return;
		}

		$labels = array(
			self::STATE_SENT    => __( 'Enviado a Dropi', 'dropi-chile-woocommerce' ),
			self::STATE_PARTIAL => __( 'Enviado en parte: falta un proveedor', 'dropi-chile-woocommerce' ),
			self::STATE_ERROR   => __( 'No enviado: Dropi lo rechazó', 'dropi-chile-woocommerce' ),
			self::STATE_FUNDS   => __( 'Dropi: falta saldo', 'dropi-chile-woocommerce' ),
			self::STATE_UNKNOWN => __( 'No se sabe si se creó: revisa en Dropi', 'dropi-chile-woocommerce' ),
			self::STATE_LOGGED  => __( 'Solo registro: no se envió', 'dropi-chile-woocommerce' ),
			self::STATE_BLOCKED => __( 'No enviado: falta un dato', 'dropi-chile-woocommerce' ),
		);
		$state  = (string) $order->get_meta( self::META_STATE );
		echo '<p><strong>' . esc_html( $labels[ $state ] ?? __( 'Todavía no se envía', 'dropi-chile-woocommerce' ) ) . '</strong></p>';

		$error = (string) $order->get_meta( self::META_ERROR );
		if ( '' !== $error && ! in_array( $state, array( self::STATE_SENT, self::STATE_LOGGED ), true ) ) {
			echo '<p class="dropi-chile-warning">' . esc_html( $error ) . '</p>';
		}

		$sent = (array) $order->get_meta( self::META_SENT );
		echo '<ul>';
		foreach ( array_keys( $suppliers ) as $supplier ) {
			$row = $sent[ $supplier ] ?? null;
			echo '<li>' . esc_html(
				$row
					/* translators: 1: supplier id, 2: Dropi order id, 3: CON/SIN RECAUDO. */
					? sprintf( __( 'Proveedor %1$d: pedido #%2$d en Dropi, %3$s.', 'dropi-chile-woocommerce' ), $supplier, (int) $row['id'], (string) $row['type'] )
					/* translators: %d: supplier id. */
					: sprintf( __( 'Proveedor %d: sin enviar.', 'dropi-chile-woocommerce' ), $supplier )
			) . '</li>';
		}
		echo '</ul>';

		foreach ( self::heavy_packages( $order ) as $line ) {
			echo '<p class="dropi-chile-warning">' . esc_html( $line ) . '</p>';
		}

		if ( 'off' === Settings::get( 'order_mode' ) ) {
			echo '<p class="description">' . esc_html__( 'El envío de pedidos está desactivado en WooCommerce > Dropi Chile > Ajustes.', 'dropi-chile-woocommerce' ) . '</p>';
		} else {
			echo '<p class="description">' . esc_html__( 'Para enviar o reintentar, elige la acción «Dropi» en «Acciones del pedido» y pulsa «Actualizar». Solo se envía lo que falta.', 'dropi-chile-woocommerce' ) . '</p>';
		}
	}
}
