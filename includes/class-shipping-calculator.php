<?php
/**
 * Shipping calculator on the product page.
 *
 * @package DropiChile
 */

namespace DropiChile;

use WC_Product;
use WC_Shipping_Zones;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * One line on the product page, «Se despacha desde Santiago · Calcular envío», that opens a
 * dialog where the customer picks region and commune and sees what shipping that product
 * costs; the line then shows the price («Envío a Maipú: $3.712 · Cambiar»). Same quote and
 * rules as the checkout (the «Envío Dropi» method of the zone).
 *
 * Shown after the add to cart form (block themes: `woocommerce/add-to-cart-with-options` or
 * `woocommerce/add-to-cart-form`; classic:
 * `woocommerce_single_product_summary`) when the setting is on; the shortcode
 * [dropi_chile_calculadora_envio] places it anywhere. Prices come from
 * GET /wp-json/dropi-chile/v1/shipping (public; Dropi's quotes are cached).
 */
final class Shipping_Calculator {

	const ROUTE = 'dropi-chile/v1';

	/**
	 * Whether the calculator was printed on this page (scripts are added once).
	 *
	 * @var bool
	 */
	private static bool $printed = false;

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'routes' ) );
		add_shortcode( 'dropi_chile_calculadora_envio', array( __CLASS__, 'shortcode' ) );
		if ( Settings::get( 'calculator' ) ) {
			add_filter( 'render_block_woocommerce/add-to-cart-form', array( __CLASS__, 'after_block' ) );
			add_filter( 'render_block_woocommerce/add-to-cart-with-options', array( __CLASS__, 'after_block' ) );
			add_action( 'woocommerce_single_product_summary', array( __CLASS__, 'classic' ), 35 );
		}
	}

	/*
	 * Output.
	 */

	/**
	 * After the add to cart block.
	 *
	 * @param string $content Block HTML.
	 */
	public static function after_block( $content ): string {
		return (string) $content . self::html( self::current_product() );
	}

	/**
	 * Classic themes.
	 */
	public static function classic(): void {
		if ( wp_is_block_theme() ) {
			return; // The block filter prints it.
		}
		echo self::html( self::current_product() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in html().
	}

	/**
	 * [dropi_chile_calculadora_envio] or [dropi_chile_calculadora_envio producto="123"].
	 *
	 * @param array<string, string>|string $atts Attributes.
	 */
	public static function shortcode( $atts ): string {
		$atts    = shortcode_atts( array( 'producto' => '0' ), (array) $atts );
		$product = absint( $atts['producto'] ) ? wc_get_product( absint( $atts['producto'] ) ) : self::current_product();
		return self::html( $product instanceof WC_Product ? $product : null );
	}

	/**
	 * Product of the page.
	 */
	private static function current_product(): ?WC_Product {
		$product = is_singular( 'product' ) ? wc_get_product( get_the_ID() ) : null;
		return $product instanceof WC_Product ? $product : null;
	}

	/**
	 * The calculator.
	 *
	 * @param WC_Product|null $product Product.
	 */
	public static function html( ?WC_Product $product ): string {
		if ( ! $product || ! $product->needs_shipping() || self::$printed ) {
			return '';
		}
		self::$printed = true;
		self::assets();

		$warehouse = Warehouses::of( $product );
		$origin    = $warehouse ? Warehouses::origin( $warehouse ) : '';
		$regions   = Communes::regions();
		$uid       = 'dropi-chile-calc-' . $product->get_id();

		ob_start();
		?>
		<div class="dropi-chile-calc" data-product="<?php echo esc_attr( (string) $product->get_id() ); ?>">
			<p class="dropi-chile-calc__line">
				<?php if ( '' !== $origin ) : ?>
					<span class="dropi-chile-calc__origin">
						<?php
						/* translators: %s: city the product ships from. */
						echo esc_html( sprintf( __( 'Se despacha desde %s', 'dropi-chile-woocommerce' ), $origin ) );
						?>
					</span>
				<?php endif; ?>
				<span class="dropi-chile-calc__summary" aria-live="polite"></span>
				<button type="button" class="dropi-chile-calc__open" aria-haspopup="dialog" aria-controls="<?php echo esc_attr( $uid ); ?>"><?php esc_html_e( 'Calcular envío', 'dropi-chile-woocommerce' ); ?></button>
			</p>
			<dialog id="<?php echo esc_attr( $uid ); ?>" class="dropi-chile-calc__dialog" aria-labelledby="<?php echo esc_attr( $uid . '-title' ); ?>">
				<form method="dialog" class="dropi-chile-calc__form">
					<div class="dropi-chile-calc__head">
						<h2 id="<?php echo esc_attr( $uid . '-title' ); ?>" class="dropi-chile-calc__title"><?php esc_html_e( 'Calcula el envío', 'dropi-chile-woocommerce' ); ?></h2>
						<button type="submit" class="dropi-chile-calc__close" value="close" aria-label="<?php esc_attr_e( 'Cerrar', 'dropi-chile-woocommerce' ); ?>">&times;</button>
					</div>
					<?php if ( '' !== $origin ) : ?>
						<p class="dropi-chile-calc__note">
							<?php
							/* translators: %s: city the product ships from. */
							echo esc_html( sprintf( __( 'Se despacha desde %s.', 'dropi-chile-woocommerce' ), $origin ) );
							?>
						</p>
					<?php endif; ?>
					<label for="<?php echo esc_attr( $uid . '-region' ); ?>"><?php esc_html_e( 'Región', 'dropi-chile-woocommerce' ); ?></label>
					<select id="<?php echo esc_attr( $uid . '-region' ); ?>" class="dropi-chile-calc__region">
						<option value=""><?php esc_html_e( 'Elige tu región', 'dropi-chile-woocommerce' ); ?></option>
						<?php foreach ( $regions as $code => $region ) : ?>
							<option value="<?php echo esc_attr( (string) $code ); ?>"><?php echo esc_html( (string) $region['name'] ); ?></option>
						<?php endforeach; ?>
					</select>
					<label for="<?php echo esc_attr( $uid . '-commune' ); ?>"><?php esc_html_e( 'Comuna', 'dropi-chile-woocommerce' ); ?></label>
					<select id="<?php echo esc_attr( $uid . '-commune' ); ?>" class="dropi-chile-calc__commune" disabled>
						<option value=""><?php esc_html_e( 'Elige tu comuna', 'dropi-chile-woocommerce' ); ?></option>
					</select>
					<button type="button" class="dropi-chile-calc__button" disabled><?php esc_html_e( 'Calcular', 'dropi-chile-woocommerce' ); ?></button>
					<p class="dropi-chile-calc__result" role="status" aria-live="polite"></p>
				</form>
			</dialog>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Script and styles, with the communes of each region.
	 */
	private static function assets(): void {
		$css = 'assets/css/shipping-calculator.css';
		$js  = 'assets/js/shipping-calculator.js';
		wp_enqueue_style( 'dropi-chile-calc', DROPI_CHILE_URL . $css, array(), DROPI_CHILE_VERSION . '.' . filemtime( DROPI_CHILE_DIR . $css ) );
		wp_enqueue_script(
			'dropi-chile-calc',
			DROPI_CHILE_URL . $js,
			array(),
			DROPI_CHILE_VERSION . '.' . filemtime( DROPI_CHILE_DIR . $js ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
		$communes = array();
		foreach ( Communes::regions() as $code => $region ) {
			$list = array();
			foreach ( $region['communes'] as $cut => $name ) {
				$list[] = array( (string) $cut, (string) $name );
			}
			$communes[ $code ] = $list;
		}
		wp_add_inline_script(
			'dropi-chile-calc',
			'window.dropiChileCalc = ' . wp_json_encode(
				array(
					'url'      => rest_url( self::ROUTE . '/shipping' ),
					'communes' => $communes,
					'texts'    => array(
						'open'    => __( 'Calcular envío', 'dropi-chile-woocommerce' ),
						'change'  => __( 'Cambiar', 'dropi-chile-woocommerce' ),
						'pick'    => __( 'Elige tu comuna', 'dropi-chile-woocommerce' ),
						'loading' => __( 'Calculando…', 'dropi-chile-woocommerce' ),
						'error'   => __( 'No pudimos calcular el envío. Inténtalo de nuevo o revisa el costo al pagar.', 'dropi-chile-woocommerce' ),
					),
				)
			) . ';',
			'before'
		);
	}

	/*
	 * Endpoint.
	 */

	/**
	 * GET /dropi-chile/v1/shipping?product=&variation=&cut=&qty=
	 */
	public static function routes(): void {
		register_rest_route(
			self::ROUTE,
			'/shipping',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'quote' ),
				'permission_callback' => '__return_true', // Public: prices of published products.
				'args'                => array(
					'product'   => array(
						'type'     => 'integer',
						'required' => true,
						'minimum'  => 1,
					),
					'variation' => array(
						'type'    => 'integer',
						'default' => 0,
						'minimum' => 0,
					),
					'cut'       => array(
						'type'     => 'string',
						'required' => true,
						'pattern'  => '^[0-9]{4,5}$',
					),
					'qty'       => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
						'maximum' => 50,
					),
				),
			)
		);
	}

	/**
	 * The price for one product to one commune.
	 *
	 * @param WP_REST_Request $request Request.
	 */
	public static function quote( WP_REST_Request $request ): WP_REST_Response {
		$product = wc_get_product( (int) $request['product'] );
		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || ! $product->needs_shipping() ) {
			return self::answer( '', 404 );
		}
		$variation = (int) $request['variation'];
		if ( $variation ) {
			$child = wc_get_product( $variation );
			if ( $child instanceof WC_Product && $child->get_parent_id() === $product->get_id() ) {
				$product = $child;
			}
		}

		$cut  = (string) $request['cut'];
		$name = Communes::name( $cut );
		if ( '' === $name ) {
			return self::answer( '', 400 );
		}
		if ( ! Coverage::store_rules( $cut )['shipping'] ) {
			/* translators: %s: commune. */
			return self::answer( sprintf( __( 'Por ahora no despachamos a %s.', 'dropi-chile-woocommerce' ), $name ) );
		}
		$parent = $product->get_parent_id() ? wc_get_product( $product->get_parent_id() ) : $product;
		if ( $parent && $parent->get_meta( Importer::META_ID ) && ! Coverage::dropi( $cut )['carriers'] ) {
			/* translators: %s: commune. */
			return self::answer( sprintf( __( 'Las transportadoras no llegan a %s.', 'dropi-chile-woocommerce' ), $name ) );
		}

		$state = Communes::region_of( $cut );
		$rules = self::zone_rules( $state, $name );
		if ( null === $rules ) {
			return self::answer( __( 'El costo de envío se calcula al pagar.', 'dropi-chile-woocommerce' ) );
		}

		$qty   = (int) $request['qty'];
		$value = (float) wc_get_price_including_tax( $product, array( 'qty' => $qty ) );
		$price = Shipping_Quote::price(
			array(
				array(
					'product' => $product,
					'qty'     => $qty,
					'value'   => $value,
				),
			),
			$cut,
			$rules,
			$value
		);

		if ( $price['free'] || 0 === $price['total'] ) {
			/* translators: %s: commune. */
			$text = sprintf( __( 'Envío gratis a %s.', 'dropi-chile-woocommerce' ), $name );
		} else {
			$amount = html_entity_decode( wp_strip_all_tags( wc_price( $price['total'] ) ) );
			$many   = 1 === count( $price['packages'] ) && count( $price['packages'][0]['options'] ) > 1 && Settings::get( 'split_packages' ) && 'choose' === Settings::get( 'carrier_mode' );
			$text   = $many
				/* translators: 1: commune, 2: price of the cheapest carrier. */
				? sprintf( __( 'Envío a %1$s: desde %2$s, según la transportadora que elijas al pagar.', 'dropi-chile-woocommerce' ), $name, $amount )
				: self::single_text( $price, $name, $amount );
		}
		if ( $price['estimated'] ) {
			$text .= ' ' . __( 'Es un valor aproximado: el exacto se calcula al pagar.', 'dropi-chile-woocommerce' );
		}
		if ( $rules['free_from'] && ! $price['free'] ) {
			/* translators: %s: amount. */
			$text .= ' ' . sprintf( __( 'Gratis desde %s.', 'dropi-chile-woocommerce' ), html_entity_decode( wp_strip_all_tags( wc_price( $rules['free_from'] ) ) ) );
		}
		return self::answer( $text, 200, $price['total'] );
	}

	/**
	 * «Envío a Maipú con Veloces: $3.712.» (the carrier only when there is one Dropi package).
	 *
	 * @param array<string, mixed> $price  Shipping_Quote::price().
	 * @param string               $name   Commune.
	 * @param string               $amount Price as text.
	 */
	private static function single_text( array $price, string $name, string $amount ): string {
		$only = 1 === count( $price['packages'] ) ? $price['packages'][0] : null;
		if ( $only && ! empty( $only['carrier'] ) && Settings::get( 'split_packages' ) ) {
			/* translators: 1: commune, 2: carrier, 3: price. */
			return sprintf( __( 'Envío a %1$s con %2$s: %3$s.', 'dropi-chile-woocommerce' ), $name, Carriers::name( (int) $only['carrier'] ), $amount );
		}
		/* translators: 1: commune, 2: price. */
		return sprintf( __( 'Envío a %1$s: %2$s.', 'dropi-chile-woocommerce' ), $name, $amount );
	}

	/**
	 * Rules of the zone's «Envío Dropi» for an address; null when the zone does not use it.
	 *
	 * @param string $state WooCommerce state code.
	 * @param string $city  Commune name.
	 * @return array<string, mixed>|null
	 */
	private static function zone_rules( string $state, string $city ): ?array {
		WC()->shipping()->load_shipping_methods();
		$zone = WC_Shipping_Zones::get_zone_matching_package(
			array(
				'destination' => array(
					'country'  => Communes::COUNTRY,
					'state'    => $state,
					'postcode' => '',
					'city'     => $city,
				),
			)
		);
		foreach ( $zone->get_shipping_methods( true ) as $method ) {
			if ( $method instanceof Shipping_Method ) {
				return Shipping_Quote::rules( $method->rules() );
			}
		}
		return null;
	}

	/**
	 * Response for the script.
	 *
	 * @param string   $text   Text for the customer.
	 * @param int      $status HTTP status.
	 * @param int|null $price  Price, when there is one.
	 */
	private static function answer( string $text, int $status = 200, ?int $price = null ): WP_REST_Response {
		$response = new WP_REST_Response(
			array(
				'text'  => $text,
				'price' => $price,
			),
			$status
		);
		$response->header( 'Cache-Control', 'private, max-age=600' );
		return $response;
	}
}
