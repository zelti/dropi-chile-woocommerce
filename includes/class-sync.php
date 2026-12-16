<?php
/**
 * Hourly stock and cost check.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Every hour (Action Scheduler) the imported products are read again from Dropi, in batches.
 *
 * - Stock is updated. At 0 the product is out of stock; it is never hidden or deleted.
 * - The sale price never changes. A new cost is saved and reported (e-mail and the product's
 *   log); when the margin falls below the minimum the product is marked for review.
 * - A product Dropi no longer offers is set out of stock, marked for review and reported.
 * - Network or server errors change nothing: the next run tries again.
 */
final class Sync {

	const HOOK        = 'dropi_chile_sync';
	const BATCH_HOOK  = 'dropi_chile_sync_batch';
	const REPORT_HOOK = 'dropi_chile_sync_report';
	const GROUP       = 'dropi-chile';
	const BATCH_SIZE  = 20;

	const META_REVIEW  = '_dropi_chile_review';
	const META_MISSING = '_dropi_chile_missing';
	const REPORT       = 'dropi_chile_sync_report';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'init', array( __CLASS__, 'schedule' ) );
		add_action( self::HOOK, array( __CLASS__, 'run' ) );
		add_action( self::BATCH_HOOK, array( __CLASS__, 'run_batch' ) );
		add_action( self::REPORT_HOOK, array( __CLASS__, 'send_report' ) );
		add_action( 'woocommerce_after_product_object_save', array( __CLASS__, 'clear_review' ) );

		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'review_notice' ) );
			add_action( 'pre_get_posts', array( __CLASS__, 'review_filter' ) );
		}
	}

	/**
	 * Notice on the products list, the Dropi Chile page and the dashboard when products
	 * need review.
	 */
	public static function review_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'edit-product', 'woocommerce_page_dropi-chile', 'dashboard' ), true ) || ! current_user_can( 'manage_woocommerce' ) ) {  // phpcs:ignore WordPress.WP.Capabilities.Unknown -- WooCommerce's capability.
			return;
		}
		$count = self::review_count();
		if ( ! $count ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%1$s <a href="%2$s">%3$s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of products. */
					_n( '%d producto de Dropi necesita revisión: subió su costo o ya no está en Dropi.', '%d productos de Dropi necesitan revisión: subió su costo o ya no están en Dropi.', $count, 'dropi-chile-woocommerce' ),
					$count
				)
			),
			esc_url( admin_url( 'edit.php?post_type=product&dropi_chile_review=1' ) ),
			esc_html__( 'Ver cuáles', 'dropi-chile-woocommerce' )
		);
	}

	/**
	 * Products list filtered to the ones marked for review (?dropi_chile_review=1).
	 *
	 * @param \WP_Query $query Query.
	 */
	public static function review_filter( $query ): void {
		if ( ! $query->is_main_query() || 'product' !== $query->get( 'post_type' ) || empty( $_GET['dropi_chile_review'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- List filter.
			return;
		}
		$meta   = (array) $query->get( 'meta_query' );
		$meta[] = array(
			'key'     => self::META_REVIEW,
			'compare' => 'EXISTS',
		);
		$query->set( 'meta_query', $meta );
	}

	/**
	 * Schedules the hourly run once.
	 */
	public static function schedule(): void {
		if ( ! function_exists( 'as_has_scheduled_action' ) || as_has_scheduled_action( self::HOOK, array(), self::GROUP ) ) {
			return;
		}
		as_schedule_recurring_action( time() + 5 * MINUTE_IN_SECONDS, HOUR_IN_SECONDS, self::HOOK, array(), self::GROUP );
	}

	/**
	 * Removes the scheduled actions (plugin deactivation).
	 */
	public static function unschedule(): void {
		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			as_unschedule_all_actions( self::HOOK, array(), self::GROUP );
			as_unschedule_all_actions( self::BATCH_HOOK, null, self::GROUP );
			as_unschedule_all_actions( self::REPORT_HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Queues a run now («Sincronizar ahora»).
	 */
	public static function run_now(): void {
		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::HOOK, array(), self::GROUP );
		}
	}

	/**
	 * Splits the imported products into batches, and queues the report after them.
	 */
	public static function run(): void {
		if ( '' === Settings::token() ) {
			return;
		}
		Carriers::sync(); // Once a week.

		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
				'meta_key'       => Importer::META_ID, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Hourly, in the background.
				'meta_compare'   => 'EXISTS',
			)
		);

		foreach ( array_chunk( array_map( 'intval', $ids ), self::BATCH_SIZE ) as $batch ) {
			as_enqueue_async_action( self::BATCH_HOOK, array( $batch ), self::GROUP );
		}
		if ( $ids && ! as_has_scheduled_action( self::REPORT_HOOK, array(), self::GROUP ) ) {
			as_schedule_single_action( time() + 10 * MINUTE_IN_SECONDS, self::REPORT_HOOK, array(), self::GROUP );
		}
		Logger::info( sprintf( 'Sincronización: %d productos de Dropi en cola.', count( $ids ) ) );
	}

	/**
	 * Checks a batch of products.
	 *
	 * @param int[] $ids Product ids.
	 */
	public static function run_batch( $ids ): void {
		$events = array();
		foreach ( (array) $ids as $id ) {
			$events = array_merge( $events, self::sync_product( (int) $id ) );
		}
		if ( $events ) {
			$report = (array) get_option( self::REPORT, array() );
			update_option( self::REPORT, array_merge( $report, $events ), false );
		}
	}

	/**
	 * Reads one product from Dropi and applies stock and cost.
	 *
	 * @param int $product_id Product id.
	 * @return string[] Events for the report (cost changes, products no longer in Dropi).
	 */
	public static function sync_product( int $product_id ): array {
		$product  = wc_get_product( $product_id );
		$dropi_id = $product ? (int) $product->get_meta( Importer::META_ID ) : 0;
		if ( ! $product || $dropi_id <= 0 ) {
			return array();
		}

		$raw = Api::product( $dropi_id );
		if ( is_wp_error( $raw ) ) {
			if ( in_array( $raw->get_error_code(), array( 'dropi_chile_not_found', 'dropi_chile_rejected' ), true ) ) {
				return self::missing( $product, $raw->get_error_message() );
			}
			return array(); // Network, server, token: try again next time.
		}
		if ( isset( $raw['active'] ) && ! $raw['active'] ) {
			return self::missing( $product, __( 'Dropi lo marca como inactivo.', 'dropi-chile-woocommerce' ) );
		}

		$data   = Importer::normalize( $raw );
		$events = array();
		if ( class_exists( Warehouses::class ) && ! Warehouses::of( $product ) ) {
			Warehouses::assign_dropi( $product_id, $data['warehouse_id'], $data['warehouse_name'], $data['warehouse_city'] );
		}

		if ( $product->get_meta( self::META_MISSING ) ) {
			$product->delete_meta_data( self::META_MISSING );
			Importer::product_log( $product_id, 'info', __( 'Volvió a estar disponible en Dropi.', 'dropi-chile-woocommerce' ) );
		}

		if ( $product->is_type( 'variable' ) ) {
			$by_id = array_column( $data['variations'], null, 'id' );
			foreach ( array_filter( array_map( 'wc_get_product', $product->get_children() ) ) as $variation ) {
				$dropi_variation = $by_id[ (int) $variation->get_meta( Importer::META_VARIATION_ID ) ] ?? null;
				$events          = array_merge(
					$events,
					self::apply( $variation, $dropi_variation ? $dropi_variation['stock'] : 0, $dropi_variation ? $dropi_variation['cost'] : null, $product )
				);
			}
		} else {
			$events = self::apply( $product, $data['stock'], $data['cost'], $product );
		}

		$product = wc_get_product( $product_id ); // Variations may have changed it.
		$product->update_meta_data( Importer::META_SYNCED, (string) time() );
		$product->save();

		return $events;
	}

	/**
	 * Applies stock and cost to a simple product or a variation.
	 *
	 * @param WC_Product $item   Product or variation.
	 * @param int        $stock  Stock in Dropi.
	 * @param int|null   $cost   Cost in Dropi (null: the variation is gone from Dropi).
	 * @param WC_Product $owner  The product shown to the store (for logs and review).
	 * @return string[]
	 */
	private static function apply( WC_Product $item, int $stock, ?int $cost, WC_Product $owner ): array {
		$events = array();
		$label  = $item->is_type( 'variation' ) ? ' (' . wc_get_formatted_variation( $item, true, true ) . ')' : '';

		if ( (int) $item->get_stock_quantity() !== $stock || ! $item->get_manage_stock() ) {
			$item->set_manage_stock( true );
			$item->set_stock_quantity( $stock );
		}

		$old = (int) $item->get_meta( Importer::META_COST );
		if ( null !== $cost && $cost !== $old ) {
			$item->update_meta_data( Importer::META_COST, (string) $cost );
			$margin  = Pricing::margin( (float) $item->get_price(), $cost );
			$message = sprintf(
				/* translators: 1: variation or empty, 2: old cost, 3: new cost, 4: margin. */
				__( 'El costo en Dropi%1$s cambió de $%2$s a $%3$s. Margen ahora: %4$s. El precio de venta no se cambió.', 'dropi-chile-woocommerce' ),
				$label,
				number_format_i18n( $old ),
				number_format_i18n( $cost ),
				Pricing::format_margin( $margin )
			);
			Importer::product_log( $owner->get_id(), 'warning', $message );
			$events[] = sprintf( '%s: %s', $owner->get_name(), $message );

			if ( null === $margin || $margin < Pricing::min_margin() ) {
				$owner->update_meta_data( self::META_REVIEW, (string) time() );
				$owner->save_meta_data();
			}
		}

		$item->save();
		return $events;
	}

	/**
	 * A product Dropi no longer offers: out of stock and marked for review.
	 *
	 * @param WC_Product $product Product.
	 * @param string     $reason  Dropi's answer.
	 * @return string[]
	 */
	private static function missing( WC_Product $product, string $reason ): array {
		if ( $product->get_meta( self::META_MISSING ) ) {
			return array(); // Already reported.
		}

		$items = $product->is_type( 'variable' ) ? array_filter( array_map( 'wc_get_product', $product->get_children() ) ) : array( $product );
		foreach ( $items as $item ) {
			$item->set_manage_stock( true );
			$item->set_stock_quantity( 0 );
			$item->save();
		}

		$product = wc_get_product( $product->get_id() );
		$product->update_meta_data( self::META_MISSING, (string) time() );
		$product->update_meta_data( self::META_REVIEW, (string) time() );
		$product->save();

		/* translators: %s: Dropi's answer. */
		$message = sprintf( __( 'Ya no está disponible en Dropi: quedó agotado. %s', 'dropi-chile-woocommerce' ), $reason );
		Importer::product_log( $product->get_id(), 'warning', $message );
		return array( sprintf( '%s: %s', $product->get_name(), $message ) );
	}

	/**
	 * E-mails what changed since the last report.
	 */
	public static function send_report(): void {
		$events = array_filter( (array) get_option( self::REPORT, array() ) );
		delete_option( self::REPORT );
		if ( ! $events ) {
			return;
		}

		$subject = sprintf(
			/* translators: 1: site name, 2: number of changes. */
			__( '[%1$s] Dropi: %2$d cambios en tus productos', 'dropi-chile-woocommerce' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			count( $events )
		);
		$body = __( 'La revisión de Dropi encontró estos cambios. Los precios de venta no se cambiaron.', 'dropi-chile-woocommerce' ) . "\n\n- "
			. implode( "\n- ", $events ) . "\n\n"
			. __( 'Productos para revisar:', 'dropi-chile-woocommerce' ) . ' ' . admin_url( 'edit.php?post_type=product&dropi_chile_review=1' ) . "\n";

		wp_mail( Settings::notify_email(), $subject, $body );
		Logger::info( sprintf( 'Aviso enviado a %s con %d cambios.', Settings::notify_email(), count( $events ) ) );
	}

	/**
	 * A product marked for review stops being marked once its price covers the cost again
	 * and Dropi offers it.
	 *
	 * @param WC_Product $product Saved product.
	 */
	public static function clear_review( $product ): void {
		if ( ! $product instanceof WC_Product || $product->is_type( 'variation' ) || ! $product->get_meta( self::META_REVIEW ) || $product->get_meta( self::META_MISSING ) ) {
			return;
		}
		if ( ! Publish_Guard::price_problems( $product ) ) {
			$product->delete_meta_data( self::META_REVIEW );
			$product->save_meta_data();
		}
	}

	/**
	 * Number of products marked for review.
	 */
	public static function review_count(): int {
		$ids = get_posts(
			array(
				'post_type'      => 'product',
				'post_status'    => 'any',
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'meta_key'       => self::META_REVIEW, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Small, admin only.
				'meta_compare'   => 'EXISTS',
			)
		);
		return count( $ids );
	}
}
