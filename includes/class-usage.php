<?php
namespace Shortsmith;

defined( 'ABSPATH' ) || exit;

/** AI token usage for the current month (site timezone) and the optional monthly budget. */
class Usage {
	const OPTION = 'shortsmith_usage';

	/** @return array{month:string,in:int,out:int} usage this month (resets when the month changes). */
	public static function month(): array {
		$month = wp_date( 'Y-m' );
		$u     = (array) get_option( self::OPTION, [] );
		if ( ( $u['month'] ?? '' ) !== $month ) {
			return [ 'month' => $month, 'in' => 0, 'out' => 0 ];
		}
		return [ 'month' => $month, 'in' => (int) ( $u['in'] ?? 0 ), 'out' => (int) ( $u['out'] ?? 0 ) ];
	}

	public static function record( int $in, int $out ): void {
		if ( $in <= 0 && $out <= 0 ) {
			return;
		}
		$u = self::month();
		update_option( self::OPTION, [ 'month' => $u['month'], 'in' => $u['in'] + $in, 'out' => $u['out'] + $out ], false );
	}

	public static function budget(): int {
		return max( 0, (int) Settings::get( 'monthly_token_budget' ) );
	}

	/** True when a budget is set and this month's tokens (in + out) have reached it. */
	public static function exceeded(): bool {
		$budget = self::budget();
		$u      = self::month();
		return $budget > 0 && $u['in'] + $u['out'] >= $budget;
	}
}
