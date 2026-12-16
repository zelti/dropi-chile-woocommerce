<?php
/**
 * Settings and the encrypted token.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Settings live in the option `dropi_chile_settings`. The token lives apart, in
 * `dropi_chile_token`, encrypted (libsodium secretbox) with a key derived from the salts of
 * wp-config.php; the constant DROPI_CHILE_TOKEN takes precedence over it. The token is never
 * shown again: screens show only its last four characters.
 */
final class Settings {

	const OPTION       = 'dropi_chile_settings';
	const TOKEN_OPTION = 'dropi_chile_token';
	const CONSTANT     = 'DROPI_CHILE_TOKEN';

	const STATUSES    = array( 'PENDIENTE', 'PENDIENTE CONFIRMACION' );
	const ORDER_MODES = array( 'off', 'log', 'manual', 'auto' );

	/**
	 * Decrypted token, once per request.
	 *
	 * @var string|null
	 */
	private static ?string $token = null;

	/**
	 * Default values.
	 *
	 * @return array{min_margin: int, shipping_estimate: int, initial_status: string, order_mode: string, notify_email: string, commune_field: bool, tracking: bool, low_balance: int, sku_prefix: string, calculator: bool, split_packages: bool, carrier_mode: string, carrier_cash_card: bool}
	 */
	public static function defaults(): array {
		return array(
			'min_margin'        => 30,
			'shipping_estimate' => 6248,
			'initial_status'    => 'PENDIENTE',
			'order_mode'        => 'off',
			'notify_email'      => '',
			'commune_field'     => true,
			'tracking'          => false,
			'low_balance'       => 20000,
			'sku_prefix'        => '',
			'calculator'        => true,
			'split_packages'    => true,
			'carrier_mode'      => 'cheapest',
			'carrier_cash_card' => true,
		);
	}

	/**
	 * All settings, with defaults for the missing ones.
	 *
	 * @return array{min_margin: int, shipping_estimate: int, initial_status: string, order_mode: string, notify_email: string, commune_field: bool, tracking: bool, low_balance: int, sku_prefix: string, calculator: bool, split_packages: bool, carrier_mode: string, carrier_cash_card: bool}
	 */
	public static function all(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $saved ) ? array_intersect_key( $saved, self::defaults() ) : array() );
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * E-mail address for notices: the setting, or the site admin's.
	 */
	public static function notify_email(): string {
		$email = (string) self::get( 'notify_email' );
		return is_email( $email ) ? $email : (string) get_option( 'admin_email' );
	}

	/**
	 * Cleans and saves settings sent from the screen.
	 *
	 * @param array<string, mixed> $input Raw values (unslashed).
	 * @param string[]|null        $keys  Settings the form had (the others keep their value);
	 *                                    null: all.
	 */
	public static function save( array $input, ?array $keys = null ): void {
		$settings = array(
			'min_margin'        => min( 90, max( 0, absint( $input['min_margin'] ?? 0 ) ) ),
			'shipping_estimate' => self::amount( $input['shipping_estimate'] ?? 0 ),
			'initial_status'    => in_array( $input['initial_status'] ?? '', self::STATUSES, true ) ? $input['initial_status'] : 'PENDIENTE',
			'order_mode'        => in_array( $input['order_mode'] ?? '', self::ORDER_MODES, true ) ? $input['order_mode'] : 'off',
			'notify_email'      => sanitize_email( (string) ( $input['notify_email'] ?? '' ) ),
			'commune_field'     => ! empty( $input['commune_field'] ),
			'tracking'          => ! empty( $input['tracking'] ),
			'low_balance'       => self::amount( $input['low_balance'] ?? 0 ),
			'sku_prefix'        => self::sku_prefix( (string) ( $input['sku_prefix'] ?? '' ) ),
			'calculator'        => ! empty( $input['calculator'] ),
			'split_packages'    => ! empty( $input['split_packages'] ),
			'carrier_mode'      => in_array( $input['carrier_mode'] ?? '', array( 'cheapest', 'choose' ), true ) ? $input['carrier_mode'] : 'cheapest',
			'carrier_cash_card' => ! empty( $input['carrier_cash_card'] ),
		);
		if ( null !== $keys ) {
			$settings = array_merge( self::all(), array_intersect_key( $settings, array_flip( $keys ) ) );
		}
		update_option( self::OPTION, $settings, true );
	}

	/**
	 * SKU prefix: letters, digits, «-», «_» and «.», at most 20.
	 *
	 * @param string $value Raw value.
	 */
	public static function sku_prefix( string $value ): string {
		return substr( (string) preg_replace( '/[^A-Za-z0-9._-]/', '', sanitize_text_field( $value ) ), 0, 20 );
	}

	/**
	 * Whole pesos from a money field: «20.000», «$ 20000» and 20000 all give 20000.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function amount( $value ): int {
		return absint( preg_replace( '/\D/', '', is_scalar( $value ) ? (string) $value : '' ) );
	}

	/*
	 * Token.
	 */

	/**
	 * Where the token comes from: constant, option or '' (none).
	 */
	public static function token_source(): string {
		if ( defined( self::CONSTANT ) && '' !== trim( (string) constant( self::CONSTANT ) ) ) {
			return 'constant';
		}
		return '' !== self::stored_token() ? 'option' : '';
	}

	/**
	 * The token, or '' when there is none.
	 */
	public static function token(): string {
		if ( 'constant' === self::token_source() ) {
			return trim( (string) constant( self::CONSTANT ) );
		}
		return self::stored_token();
	}

	/**
	 * Last four characters of the token, «…1234», or ''.
	 */
	public static function token_hint(): string {
		$token = self::token();
		return strlen( $token ) >= 8 ? '…' . substr( $token, -4 ) : ( '' === $token ? '' : '…' );
	}

	/**
	 * Whether a token is saved but cannot be decrypted (the salts of wp-config.php changed).
	 */
	public static function token_unreadable(): bool {
		return '' !== (string) get_option( self::TOKEN_OPTION, '' ) && '' === self::stored_token();
	}

	/**
	 * Encrypts and saves a token.
	 *
	 * @param string $token Token as typed.
	 */
	public static function save_token( string $token ): void {
		$token = trim( $token );
		if ( '' === $token ) {
			return;
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$box   = sodium_crypto_secretbox( $token, $nonce, self::key() );
		update_option( self::TOKEN_OPTION, base64_encode( $nonce . $box ), false ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Stores binary ciphertext as text.
		self::$token = $token;
	}

	/**
	 * Removes the saved token (not the constant).
	 */
	public static function delete_token(): void {
		delete_option( self::TOKEN_OPTION );
		self::$token = '';
	}

	/**
	 * Decrypted token from the option, or ''.
	 */
	private static function stored_token(): string {
		if ( null !== self::$token ) {
			return self::$token;
		}

		self::$token = '';
		$raw         = base64_decode( (string) get_option( self::TOKEN_OPTION, '' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- See save_token().
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return self::$token;
		}

		$plain = sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			self::key()
		);
		if ( false !== $plain ) {
			self::$token = $plain;
		}
		return self::$token;
	}

	/**
	 * Encryption key derived from the salts of wp-config.php.
	 */
	private static function key(): string {
		return sodium_crypto_generichash( 'dropi-chile-token|' . wp_salt( 'secure_auth' ) . wp_salt( 'logged_in' ), '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
