<?php
/**
 * Dropi wallet balance, as Dropi reports it when an order is created.
 *
 * @package DropiChile
 */

namespace DropiChile;

defined( 'ABSPATH' ) || exit;

/**
 * Dropi takes the shipping from the wallet when an order is created (also with cash on
 * delivery), and a top-up can take up to 48 hours to show. The integrations API has no way to
 * read the balance, but creating an order answers with it (`wallets[].amount`): it is saved
 * and, when it falls below «Aviso de saldo bajo», the store gets one e-mail until it goes up
 * again. It is the balance at the last order, not a live one: top-ups show at the next order.
 */
final class Wallet {

	const OPTION = 'dropi_chile_wallet';

	/**
	 * Saves the balance from a Dropi answer, and warns when it is low.
	 *
	 * @param array<string, mixed> $response Dropi's whole answer.
	 */
	public static function record_from( array $response ): void {
		$wallets = is_array( $response['wallets'] ?? null ) ? $response['wallets'] : array();
		$wallet  = isset( $wallets[0] ) && is_array( $wallets[0] ) ? $wallets[0] : $wallets;
		if ( ! isset( $wallet['amount'] ) || ! is_numeric( $wallet['amount'] ) ) {
			return;
		}
		self::record( (float) $wallet['amount'] );
	}

	/**
	 * Saves a balance and sends the warning once per drop below the threshold.
	 *
	 * @param float $amount Balance.
	 */
	public static function record( float $amount ): void {
		$last      = self::last();
		$threshold = (int) Settings::get( 'low_balance' );
		$low       = $threshold > 0 && $amount < $threshold;
		$warned    = $low && ! empty( $last['warned'] );

		if ( $low && ! $warned ) {
			$warned = self::warn( $amount );
		}
		update_option(
			self::OPTION,
			array(
				'amount' => $amount,
				'time'   => time(),
				'warned' => $warned,
			),
			false
		);
		Logger::info( sprintf( 'Saldo de la wallet de Dropi después del pedido: %s.', self::money( $amount ) ) );
	}

	/**
	 * Last known balance.
	 *
	 * @return array{amount?: float, time?: int, warned?: bool}
	 */
	public static function last(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * «$12.345».
	 *
	 * @param float $amount Amount.
	 */
	public static function money( float $amount ): string {
		return html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * E-mail to the store: top up the wallet.
	 *
	 * @param float $amount Balance.
	 * @return bool Sent.
	 */
	private static function warn( float $amount ): bool {
		return wp_mail(
			Settings::notify_email(),
			sprintf(
				/* translators: 1: site name, 2: balance. */
				__( '[%1$s] Recarga la wallet de Dropi: quedan %2$s', 'dropi-chile-woocommerce' ),
				wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
				self::money( $amount )
			),
			sprintf(
				/* translators: 1: balance, 2: threshold. */
				__( 'Después del último pedido enviado, la wallet de Dropi quedó con %1$s, bajo el aviso de %2$s. Dropi descuenta el despacho de la wallet al crear cada pedido, también los contra entrega: sin saldo, los pedidos no se crean. Una recarga puede tardar hasta 48 horas en reflejarse.', 'dropi-chile-woocommerce' ),
				self::money( $amount ),
				self::money( (float) Settings::get( 'low_balance' ) )
			) . "\n\n" . __( 'Este aviso no se repite hasta que el saldo vuelva a subir del monto.', 'dropi-chile-woocommerce' ) . "\n"
		);
	}
}
