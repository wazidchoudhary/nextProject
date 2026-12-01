<?php
/**
 * Exchange rate arithmetic.
 *
 * @package BoneHornCrafts\Core
 */

declare( strict_types = 1 );

namespace BoneHornCrafts\Core\Pricing\Currency;

defined( 'ABSPATH' ) || exit;

use InvalidArgumentException;

/**
 * Converts amounts between the currencies a product can be priced in.
 *
 * Every rate is quoted against one anchor, US dollars: "1 USD = 88.00 INR",
 * "1 USD = 0.86 EUR". That is how the shop owner reads a rate off a bank
 * statement, and it means a store currency of USD, EUR or INR can all be
 * converted through the same table without a second set of numbers to keep in
 * step with the first.
 *
 * Pure arithmetic with no WordPress in it, so the money rules are covered by
 * the unit suite rather than discovered at a customer's checkout.
 */
final class ExchangeRates {

	/**
	 * Currency every rate is quoted against.
	 */
	public const ANCHOR = 'USD';

	/**
	 * Units of each currency per one anchor unit. The anchor itself is 1.
	 *
	 * @var array<string, float>
	 */
	private array $rates;

	/**
	 * Constructor.
	 *
	 * Rates that are missing, zero, negative or not finite are dropped rather
	 * than kept: a currency with no usable rate is simply not convertible,
	 * which callers can see through supports(), instead of a silent division
	 * by zero that prices a product at nothing.
	 *
	 * @param array<string, float|int|string> $per_anchor Units of each currency per 1 USD.
	 */
	public function __construct( array $per_anchor ) {
		$rates = [ self::ANCHOR => 1.0 ];

		foreach ( $per_anchor as $code => $rate ) {
			$code = strtoupper( trim( (string) $code ) );
			$rate = is_numeric( $rate ) ? (float) $rate : 0.0;

			if ( self::ANCHOR === $code || 1 !== preg_match( '/^[A-Z]{3}$/', $code ) ) {
				continue;
			}

			if ( $rate > 0 && is_finite( $rate ) ) {
				$rates[ $code ] = $rate;
			}
		}

		$this->rates = $rates;
	}

	/**
	 * Whether an amount in this currency can be converted.
	 *
	 * @param string $code ISO 4217 code.
	 */
	public function supports( string $code ): bool {
		return isset( $this->rates[ strtoupper( $code ) ] );
	}

	/**
	 * Codes with a usable rate, anchor first.
	 *
	 * @return string[]
	 */
	public function codes(): array {
		return array_keys( $this->rates );
	}

	/**
	 * Units of a currency per one anchor unit, or 0 when unknown.
	 *
	 * @param string $code ISO 4217 code.
	 */
	public function per_anchor( string $code ): float {
		return $this->rates[ strtoupper( $code ) ] ?? 0.0;
	}

	/**
	 * How many units of `$to` one unit of `$from` buys.
	 *
	 * @param string $from Source currency.
	 * @param string $to   Target currency.
	 *
	 * @throws InvalidArgumentException When either currency has no rate.
	 */
	public function rate( string $from, string $to ): float {
		$this->assert_supported( $from, $to );

		return $this->per_anchor( $to ) / $this->per_anchor( $from );
	}

	/**
	 * Converts an amount and rounds it to the store's price precision.
	 *
	 * Rounding happens once, at the end. Converting through the anchor in two
	 * rounded steps would let a rupee price drift by a paisa on the way to
	 * euros, which is exactly the kind of difference a customer notices on an
	 * invoice.
	 *
	 * @param float  $amount   Amount in `$from`.
	 * @param string $from     Source currency.
	 * @param string $to       Target currency.
	 * @param int    $decimals Decimal places to round to.
	 *
	 * @throws InvalidArgumentException When either currency has no rate.
	 */
	public function convert( float $amount, string $from, string $to, int $decimals = 2 ): float {
		$this->assert_supported( $from, $to );

		if ( strtoupper( $from ) === strtoupper( $to ) ) {
			return round( $amount, $decimals );
		}

		return round( $amount / $this->per_anchor( $from ) * $this->per_anchor( $to ), $decimals );
	}

	/**
	 * Throws unless both currencies are convertible.
	 *
	 * @param string ...$codes ISO 4217 codes.
	 *
	 * @throws InvalidArgumentException When a currency has no rate.
	 */
	private function assert_supported( string ...$codes ): void {
		foreach ( $codes as $code ) {
			if ( ! $this->supports( $code ) ) {
				throw new InvalidArgumentException( sprintf( 'No exchange rate for currency "%s".', $code ) );
			}
		}
	}
}
