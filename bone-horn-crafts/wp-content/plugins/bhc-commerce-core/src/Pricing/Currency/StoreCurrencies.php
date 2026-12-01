<?php
/**
 * The currencies a product can be priced in.
 *
 * @package BoneHornCrafts\Core
 */

declare( strict_types = 1 );

namespace BoneHornCrafts\Core\Pricing\Currency;

defined( 'ABSPATH' ) || exit;

use BoneHornCrafts\Core\Support\Options;

/**
 * Knows the store currency, the currencies a product may be priced in, and the
 * rates between them.
 *
 * The store currency — WooCommerce → Settings → General → Currency — is what a
 * customer is charged in. It is the currency of the cart, the order and the
 * PayPal transaction, and one order can only ever be in one currency. A
 * product's *pricing* currency is something else: the currency the shop owner
 * thinks about that product in, and the one its price is shown in on the shop
 * and product pages. Prices in any other currency are converted to the store
 * currency at the rates set on the plugin's settings screen.
 */
final class StoreCurrencies {

	/**
	 * Currencies a product can be priced in.
	 */
	public const SUPPORTED = [ 'USD', 'EUR', 'INR' ];

	/**
	 * Settings key holding "1 USD = N" for each non-anchor currency.
	 */
	public const RATE_KEYS = [
		'EUR' => 'exchange_rate_eur',
		'INR' => 'exchange_rate_inr',
	];

	/**
	 * Constructor.
	 *
	 * @param Options $options Settings.
	 */
	public function __construct( private Options $options ) {}

	/**
	 * The currency customers are charged in.
	 */
	public function store(): string {
		return function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : ExchangeRates::ANCHOR;
	}

	/**
	 * The configured rates.
	 */
	public function rates(): ExchangeRates {
		$rates = [];

		foreach ( self::RATE_KEYS as $code => $key ) {
			$rates[ $code ] = (float) $this->options->get( $key );
		}

		return new ExchangeRates( $rates );
	}

	/**
	 * Currencies the shop owner can choose for a product, store currency first.
	 *
	 * When the store currency is one the plugin cannot convert — a store
	 * switched to pounds, say — the only safe choice is the store currency
	 * itself: offering rupees with no way to turn them into pounds would let
	 * someone set a price nothing can charge.
	 *
	 * @return array<string, string> Code => label.
	 */
	public function choices(): array {
		$store = $this->store();
		$rates = $this->rates();
		$codes = [ $store ];

		if ( $rates->supports( $store ) ) {
			foreach ( self::SUPPORTED as $code ) {
				if ( $code !== $store && $rates->supports( $code ) ) {
					$codes[] = $code;
				}
			}
		}

		$choices = [];

		foreach ( $codes as $code ) {
			$choices[ $code ] = $this->label( $code );
		}

		return $choices;
	}

	/**
	 * Whether a code is one a product can currently be priced in.
	 *
	 * @param string $code ISO 4217 code.
	 */
	public function is_choice( string $code ): bool {
		return array_key_exists( $code, $this->choices() );
	}

	/**
	 * Normalises a submitted or stored code, falling back to the store currency.
	 *
	 * @param mixed $code Raw value.
	 */
	public function normalize( mixed $code ): string {
		$code = is_string( $code ) ? strtoupper( trim( $code ) ) : '';

		return $this->is_choice( $code ) ? $code : $this->store();
	}

	/**
	 * Converts an amount, rounded to the store's price precision.
	 *
	 * @param float  $amount Amount in `$from`.
	 * @param string $from   Source currency.
	 * @param string $to     Target currency.
	 */
	public function convert( float $amount, string $from, string $to ): float {
		return $this->rates()->convert( $amount, $from, $to, $this->decimals() );
	}

	/**
	 * Units of `$code` per one unit of store currency, for the editor script.
	 *
	 * @param string $code ISO 4217 code.
	 */
	public function per_store_unit( string $code ): float {
		$rates = $this->rates();

		if ( ! $rates->supports( $code ) || ! $rates->supports( $this->store() ) ) {
			return 0.0;
		}

		return $rates->rate( $this->store(), $code );
	}

	/**
	 * "1 USD = 88.00 INR", for help text next to a price field.
	 *
	 * @param string $code ISO 4217 code.
	 */
	public function rate_text( string $code ): string {
		$rate = $this->per_store_unit( $code );

		if ( $rate <= 0 ) {
			return '';
		}

		// Four places so a weak currency against a strong one ("1 INR = 0.0114
		// USD") still says something useful; trailing zeros trimmed so the
		// common case reads "1 USD = 88 INR", not "88.0000".
		$number = rtrim( rtrim( number_format( $rate, 4, '.', '' ), '0' ), '.' );

		return sprintf( '1 %1$s = %2$s %3$s', $this->store(), $number, $code );
	}

	/**
	 * Human label: "Indian rupee (₹)".
	 *
	 * @param string $code ISO 4217 code.
	 */
	public function label( string $code ): string {
		$names = function_exists( 'get_woocommerce_currencies' ) ? get_woocommerce_currencies() : [];
		$name  = isset( $names[ $code ] ) ? (string) $names[ $code ] : $code;

		return sprintf( '%1$s (%2$s)', $name, $this->symbol( $code ) );
	}

	/**
	 * Plain-text currency symbol.
	 *
	 * @param string $code ISO 4217 code.
	 */
	public function symbol( string $code ): string {
		if ( ! function_exists( 'get_woocommerce_currency_symbol' ) ) {
			return $code;
		}

		return html_entity_decode( (string) get_woocommerce_currency_symbol( $code ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Decimal places prices are stored and charged with.
	 */
	public function decimals(): int {
		return function_exists( 'wc_get_price_decimals' ) ? (int) wc_get_price_decimals() : 2;
	}
}
