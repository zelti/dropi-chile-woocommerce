<?php
/**
 * Page WooCommerce > Dropi Chile: tabs and notices.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * One admin page with three tabs: Ajustes, Catálogo and Comunas. Each tab is a class with
 * handle_post() (forms post back to the page; handled on load, then redirected) and render().
 * Messages survive the redirect in a per-user transient.
 */
final class Admin {

	const PAGE       = 'dropi-chile';
	const CAPABILITY = 'manage_woocommerce';

	/**
	 * Hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
	}

	/**
	 * Tabs, slug => [label, class].
	 *
	 * @return array<string, array{0: string, 1: class-string}>
	 */
	public static function tabs(): array {
		return array(
			'settings' => array( __( 'Ajustes', 'dropi-chile-woocommerce' ), Settings_Screen::class ),
			'catalog'  => array( __( 'Catálogo', 'dropi-chile-woocommerce' ), Catalog_Screen::class ),
			'imported' => array( __( 'Importados', 'dropi-chile-woocommerce' ), Imported_Screen::class ),
			'communes' => array( __( 'Comunas', 'dropi-chile-woocommerce' ), Communes_Screen::class ),
		);
	}

	/**
	 * Current tab.
	 */
	public static function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Navigation only.
		return isset( self::tabs()[ $tab ] ) ? $tab : 'settings';
	}

	/**
	 * URL of a tab.
	 *
	 * @param string                $tab  Tab slug.
	 * @param array<string, string> $args Extra query arguments (empty ones are left out).
	 */
	public static function url( string $tab = 'settings', array $args = array() ): string {
		return add_query_arg(
			array_filter(
				array_merge(
					array(
						'page' => self::PAGE,
						'tab'  => $tab,
					),
					$args
				),
				static fn( $value ) => '' !== (string) $value
			),
			admin_url( 'admin.php' )
		);
	}

	/**
	 * Adds the page.
	 */
	public static function menu(): void {
		$hook = add_submenu_page(
			'woocommerce',
			__( 'Dropi Chile', 'dropi-chile-woocommerce' ),
			__( 'Dropi Chile', 'dropi-chile-woocommerce' ),
			self::CAPABILITY,
			self::PAGE,
			array( __CLASS__, 'render' )
		);

		if ( $hook ) {
			add_action( 'load-' . $hook, array( __CLASS__, 'load' ) );
			add_action( 'admin_print_styles-' . $hook, array( __CLASS__, 'styles' ) );
		}
	}

	/**
	 * Handles the current tab's form, if one was sent.
	 */
	public static function load(): void {
		if ( empty( $_POST ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Each tab checks its own nonce.
			return;
		}
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permiso para cambiar esto.', 'dropi-chile-woocommerce' ), 403 );
		}
		$class = self::tabs()[ self::tab() ][1];
		$class::handle_post();
	}

	/**
	 * Styles of the page.
	 */
	public static function styles(): void {
		wp_enqueue_style( 'dropi-chile-admin', DROPI_CHILE_URL . 'assets/css/admin.css', array(), DROPI_CHILE_VERSION . '.' . filemtime( DROPI_CHILE_DIR . 'assets/css/admin.css' ) );
		wp_enqueue_script(
			'dropi-chile-money',
			DROPI_CHILE_URL . 'assets/js/admin-money.js',
			array(),
			DROPI_CHILE_VERSION . '.' . filemtime( DROPI_CHILE_DIR . 'assets/js/admin-money.js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * A money field in whole pesos: «$» before it and thousands separators while typing
	 * (assets/js/admin-money.js). Read it back with Settings::amount().
	 *
	 * @param string $name        Field name.
	 * @param string $id          Field id.
	 * @param int    $value       Amount, 0 for empty when $empty_zero.
	 * @param array  $attrs       Extra attributes (aria-describedby, placeholder…).
	 * @param bool   $empty_zero  Shows 0 as an empty field (optional filters).
	 */
	public static function money_input( string $name, string $id, int $value, array $attrs = array(), bool $empty_zero = false ): void {
		$shown = $empty_zero && 0 === $value ? '' : number_format( $value, 0, '', wc_get_price_thousand_separator() );
		$extra = '';
		foreach ( $attrs as $attr => $attr_value ) {
			$extra .= ' ' . esc_attr( $attr ) . '="' . esc_attr( (string) $attr_value ) . '"';
		}
		printf(
			'<span class="dropi-chile-money"><span class="dropi-chile-money__sign" aria-hidden="true">%1$s</span><input type="text" inputmode="numeric" autocomplete="off" class="dropi-chile-money__input" id="%2$s" name="%3$s" value="%4$s" data-separator="%5$s"%6$s></span>',
			esc_html( html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) ),
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $shown ),
			esc_attr( wc_get_price_thousand_separator() ),
			$extra // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		);
	}

	/**
	 * The page.
	 */
	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'No tienes permiso para ver esta página.', 'dropi-chile-woocommerce' ), 403 );
		}
		$current = self::tab();
		?>
		<div class="wrap dropi-chile">
			<h1><?php esc_html_e( 'Dropi Chile', 'dropi-chile-woocommerce' ); ?></h1>

			<nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e( 'Secciones', 'dropi-chile-woocommerce' ); ?>">
				<?php foreach ( self::tabs() as $slug => $tab ) : ?>
					<a href="<?php echo esc_url( self::url( $slug ) ); ?>" class="nav-tab<?php echo $slug === $current ? ' nav-tab-active' : ''; ?>"<?php echo $slug === $current ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $tab[0] ); ?></a>
				<?php endforeach; ?>
			</nav>

			<?php self::print_notices(); ?>

			<?php
			$class = self::tabs()[ $current ][1];
			$class::render();
			?>
		</div>
		<?php
	}

	/*
	 * Notices.
	 */

	/**
	 * Transient key of the current user's notices.
	 */
	private static function notices_key(): string {
		return 'dropi_chile_notices_' . get_current_user_id();
	}

	/**
	 * Queues a notice for the next page the user sees.
	 *
	 * @param string $type    success, error, warning or info.
	 * @param string $message Plain text.
	 */
	public static function notice( string $type, string $message ): void {
		$notices   = (array) get_transient( self::notices_key() );
		$notices[] = array( $type, $message );
		set_transient( self::notices_key(), array_filter( $notices ), 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Prints and clears the queued notices.
	 */
	public static function print_notices(): void {
		$notices = array_filter( (array) get_transient( self::notices_key() ) );
		if ( ! $notices ) {
			return;
		}
		delete_transient( self::notices_key() );
		foreach ( $notices as $notice ) {
			[ $type, $message ] = $notice;
			printf(
				'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
				esc_attr( in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info' ),
				esc_html( $message )
			);
		}
	}

	/**
	 * Redirects back to a tab and stops.
	 *
	 * @param string                $tab  Tab slug.
	 * @param array<string, string> $args Extra query arguments.
	 */
	public static function redirect( string $tab, array $args = array() ): void {
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}
}
