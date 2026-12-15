<?php
/**
 * Log in WooCommerce > Estado > Registros, source dropi-chile.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Writes to WooCommerce's log without the token: the token, and any value sent as the
 * `dropi-integration-key` header, are replaced by «[token …1234]» before writing.
 */
final class Logger {

	const SOURCE = 'dropi-chile';

	/**
	 * Writes an entry.
	 *
	 * @param string               $level   WooCommerce log level: info, warning or error.
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Extra data, written as JSON after the message.
	 */
	public static function log( string $level, string $message, array $context = array() ): void {
		if ( ! function_exists( 'wc_get_logger' ) ) {
			return;
		}
		if ( $context ) {
			$message .= ' ' . wp_json_encode( $context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		}
		wc_get_logger()->log( $level, self::redact( $message ), array( 'source' => self::SOURCE ) );
	}

	/**
	 * Info entry.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Extra data.
	 */
	public static function info( string $message, array $context = array() ): void {
		self::log( 'info', $message, $context );
	}

	/**
	 * Warning entry.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Extra data.
	 */
	public static function warning( string $message, array $context = array() ): void {
		self::log( 'warning', $message, $context );
	}

	/**
	 * Error entry.
	 *
	 * @param string               $message Message.
	 * @param array<string, mixed> $context Extra data.
	 */
	public static function error( string $message, array $context = array() ): void {
		self::log( 'error', $message, $context );
	}

	/**
	 * Removes the token from a text.
	 *
	 * @param string $text Text to write somewhere.
	 */
	public static function redact( string $text ): string {
		$token = Settings::token();
		if ( strlen( $token ) >= 8 ) {
			$text = str_replace( $token, '[token ' . Settings::token_hint() . ']', $text );
		}

		// Whatever is sent as the integration key header, in any serialisation.
		return (string) preg_replace(
			'/(dropi-integration-key["\']?\s*(?:=>|:|=)\s*["\']?)[^"\'\s,}\]]+/i',
			'$1[token]',
			$text
		);
	}
}
