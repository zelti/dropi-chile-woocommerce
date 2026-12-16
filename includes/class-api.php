<?php
/**
 * Dropi Chile API client.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Calls https://api.dropi.cl/integrations/ with the integration key header. The SSL
 * certificate is always verified. Safe calls are retried on network errors, 429 and 5xx.
 *
 * Every failure is a WP_Error with one of these codes, and Dropi's own message when it sent one:
 * dropi_chile_no_token, dropi_chile_network, dropi_chile_auth, dropi_chile_not_found,
 * dropi_chile_rate_limit, dropi_chile_server, dropi_chile_bad_response, dropi_chile_rejected.
 */
final class Api {

	const BASE_URL = 'https://api.dropi.cl/integrations/';
	const TIMEOUT  = 30;
	const ATTEMPTS = 3;
	const PAGE_MAX = 40; // products/index never returns more per page.

	/**
	 * Base URL of the API.
	 */
	public static function base_url(): string {
		/**
		 * Filters the base URL of the Dropi API (for a test server).
		 *
		 * @param string $url Default https://api.dropi.cl/integrations/.
		 */
		return trailingslashit( (string) apply_filters( 'dropi_chile_api_base_url', self::BASE_URL ) );
	}

	/**
	 * User agent sent with every request (and with image downloads).
	 */
	public static function user_agent(): string {
		return 'DropiChileWooCommerce/' . DROPI_CHILE_VERSION . '; WordPress/' . get_bloginfo( 'version' );
	}

	/**
	 * Sends a request.
	 *
	 * @param string                    $method HTTP method.
	 * @param string                    $path   Path below the base URL, e.g. products/index.
	 * @param array<string, mixed>|null $body   JSON body.
	 * @param bool                      $retry   Whether the call may be repeated safely (reads).
	 * @param int                       $timeout Seconds to wait; 0 for the default (TIMEOUT).
	 * @return array<string, mixed>|WP_Error Decoded response; its `objects` hold the data.
	 */
	public static function request( string $method, string $path, ?array $body = null, bool $retry = true, int $timeout = 0 ) {
		$token = Settings::token();
		if ( '' === $token ) {
			return new WP_Error( 'dropi_chile_no_token', __( 'Falta el token de Dropi. Agrégalo en WooCommerce > Dropi Chile > Ajustes.', 'dropi-chile-woocommerce' ) );
		}

		$args = array(
			'method'      => $method,
			'timeout'     => $timeout > 0 ? $timeout : self::TIMEOUT,
			'redirection' => 0,
			'sslverify'   => true,
			'user-agent'  => self::user_agent(),
			'headers'     => array(
				'Accept'                => 'application/json',
				'Content-Type'          => 'application/json; charset=utf-8',
				'dropi-integration-key' => $token,
			),
		);
		if ( null !== $body ) {
			$args['body'] = wp_json_encode( $body );
		}

		$url      = self::base_url() . ltrim( $path, '/' );
		$attempts = $retry ? self::ATTEMPTS : 1;
		$result   = null;

		for ( $attempt = 1; $attempt <= $attempts; $attempt++ ) {
			$response = wp_remote_request( $url, $args );
			$result   = self::parse( $response );

			if ( ! is_wp_error( $result ) || ! in_array( $result->get_error_code(), array( 'dropi_chile_network', 'dropi_chile_rate_limit', 'dropi_chile_server' ), true ) ) {
				break;
			}
			if ( $attempt < $attempts ) {
				sleep( $attempt );
			}
		}

		if ( is_wp_error( $result ) ) {
			$data = (array) $result->get_error_data();
			Logger::error(
				sprintf( 'API %s %s: %s', $method, $path, $result->get_error_message() ),
				array(
					'code'   => $result->get_error_code(),
					'status' => $data['status'] ?? null,
				)
			);
		}

		return $result;
	}

	/**
	 * Turns an HTTP response into the decoded body or a typed error.
	 *
	 * @param array<string, mixed>|WP_Error $response wp_remote_request() result.
	 * @return array<string, mixed>|WP_Error
	 */
	private static function parse( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'dropi_chile_network',
				/* translators: %s: network error. */
				sprintf( __( 'No se pudo conectar con Dropi: %s', 'dropi-chile-woocommerce' ), $response->get_error_message() )
			);
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$message = is_array( $decoded ) && isset( $decoded['message'] ) && is_string( $decoded['message'] ) ? sanitize_text_field( $decoded['message'] ) : '';
		$data    = array(
			'status'  => $status,
			'message' => $message,
		);
		$suffix  = '' !== $message ? ' ' . sprintf( /* translators: %s: Dropi's message. */ __( 'Dropi dice: «%s».', 'dropi-chile-woocommerce' ), $message ) : '';

		if ( 401 === $status || 403 === $status ) {
			return new WP_Error( 'dropi_chile_auth', __( 'Dropi rechazó el token: revisa que esté vigente y registrado para este dominio.', 'dropi-chile-woocommerce' ) . $suffix, $data );
		}
		if ( 404 === $status ) {
			return new WP_Error( 'dropi_chile_not_found', __( 'Dropi no encontró lo pedido.', 'dropi-chile-woocommerce' ) . $suffix, $data );
		}
		if ( 429 === $status ) {
			return new WP_Error( 'dropi_chile_rate_limit', __( 'Dropi pidió esperar antes de seguir (demasiadas consultas).', 'dropi-chile-woocommerce' ) . $suffix, $data );
		}
		if ( $status >= 500 ) {
			/* translators: %d: HTTP status. */
			return new WP_Error( 'dropi_chile_server', sprintf( __( 'Dropi respondió con un error (%d).', 'dropi-chile-woocommerce' ), $status ) . $suffix, $data );
		}
		if ( ! is_array( $decoded ) ) {
			/* translators: %d: HTTP status. */
			return new WP_Error( 'dropi_chile_bad_response', sprintf( __( 'Dropi respondió algo que no se pudo leer (%d).', 'dropi-chile-woocommerce' ), $status ), $data );
		}
		if ( $status >= 400 || ( isset( $decoded['isSuccess'] ) && true !== $decoded['isSuccess'] ) ) {
			return new WP_Error( 'dropi_chile_rejected', __( 'Dropi rechazó la consulta.', 'dropi-chile-woocommerce' ) . $suffix, $data );
		}

		return $decoded;
	}

	/*
	 * Endpoints.
	 */

	/**
	 * Checks the token by listing the categories.
	 *
	 * @return true|WP_Error
	 */
	public static function test_connection() {
		$result = self::request( 'GET', 'categories/' );
		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Dropi's product categories.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function categories() {
		$result = self::request( 'GET', 'categories/' );
		return is_wp_error( $result ) ? $result : (array) ( $result['objects'] ?? array() );
	}

	/**
	 * Searches the catalog.
	 *
	 * @param string $keywords Search text.
	 * @param int    $page     Page, from 1.
	 * @param int    $per_page Products per page.
	 * @param bool   $in_stock Only products with stock.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function products( string $keywords = '', int $page = 1, int $per_page = 20, bool $in_stock = false ) {
		return self::search(
			array(
				'keywords' => $keywords,
				'in_stock' => $in_stock,
			),
			max( 0, $page - 1 ) * $per_page,
			$per_page
		);
	}

	/**
	 * Searches the catalog with filters. Dropi filters by verified suppliers (`userVerified`, as the official
	 * plugin does), supplier (`supplier_id`) and cost
	 * (`minPrice`, `maxPrice`, on `sale_price`); these are not in Dropi's documentation and were
	 * checked against the API. Its `category` filter does not work (always empty).
	 *
	 * @param array{keywords?: string, in_stock?: bool, verified?: bool, supplier?: int, min?: int, max?: int} $filters Filters.
	 * @param int                                                                                              $start   First row, from 0.
	 * @param int                                                                                              $size    Rows.
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	public static function search( array $filters, int $start = 0, int $size = 20 ) {
		$body = array(
			'startData'   => max( 0, $start ),
			'pageSize'    => min( self::PAGE_MAX, max( 1, $size ) ),
			'order_by'    => 'id',
			'order_type'  => 'desc',
			'keywords'    => (string) ( $filters['keywords'] ?? '' ),
			'active'      => true,
			'no_count'    => true,
			'integration' => true,
		);
		if ( ! empty( $filters['in_stock'] ) ) {
			$body['stockmayor'] = 1;
		}
		if ( ! empty( $filters['verified'] ) ) {
			$body['userVerified'] = true;
		}
		if ( ! empty( $filters['supplier'] ) ) {
			$body['supplier_id'] = (int) $filters['supplier'];
		}
		if ( ! empty( $filters['min'] ) ) {
			$body['minPrice'] = (int) $filters['min'];
		}
		if ( ! empty( $filters['max'] ) ) {
			$body['maxPrice'] = (int) $filters['max'];
		}

		$result = self::request( 'POST', 'products/index', $body );
		return is_wp_error( $result ) ? $result : (array) ( $result['objects'] ?? array() );
	}

	/**
	 * One product with its photos, variations and stock by warehouse.
	 *
	 * @param int $id Dropi product id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function product( int $id ) {
		$result = self::request( 'GET', 'products/v2/' . $id );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$product = $result['objects'] ?? null;
		if ( ! is_array( $product ) || empty( $product['id'] ) ) {
			return new WP_Error( 'dropi_chile_bad_response', __( 'Dropi no devolvió el producto.', 'dropi-chile-woocommerce' ) );
		}
		return $product;
	}

	/**
	 * Creates an order (orders/myorders). Never repeated automatically: a timeout may still
	 * have created it.
	 *
	 * @param array<string, mixed> $order Order as Dropi expects it.
	 * @return array<string, mixed>|WP_Error The created order (`objects`).
	 */
	public static function create_order( array $order ) {
		$result = self::request( 'POST', 'orders/myorders', $order, false );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		if ( class_exists( __NAMESPACE__ . '\\Wallet' ) ) {
			Wallet::record_from( $result ); // The answer brings the balance left in the wallet.
		}
		return (array) ( $result['objects'] ?? array() );
	}

	/**
	 * Cancels an order in Dropi (`PUT orders/myorders/{id}` with status CANCELADO; tried on
	 * 2026-12-16: the wallet gets the shipping back).
	 *
	 * @param int $id Dropi order id.
	 * @return array<string, mixed>|WP_Error
	 */
	public static function cancel_order( int $id ) {
		return self::request( 'PUT', 'orders/myorders/' . $id, array( 'status' => 'CANCELADO' ), false );
	}
}
