<?php
/**
 * Exchange rate arithmetic tests.
 *
 * @package BoneHornCrafts\Core
 */

declare( strict_types = 1 );

namespace BoneHornCrafts\Core\Tests\Unit;

use BoneHornCrafts\Core\Pricing\Currency\ExchangeRates;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The conversion behind every price charged for a product priced in rupees or
 * euros. A mistake here is a wrong amount at checkout.
 *
 * @covers \BoneHornCrafts\Core\Pricing\Currency\ExchangeRates
 */
final class ExchangeRatesTest extends TestCase {

	private ExchangeRates $rates;

	protected function setUp(): void {
		$this->rates = new ExchangeRates(
			[
				'INR' => 88.0,
				'EUR' => 0.86,
			]
		);
	}

	public function test_rupees_convert_to_dollars_at_the_quoted_rate(): void {
		$this->assertSame( 10.0, $this->rates->convert( 880.0, 'INR', 'USD' ) );
		$this->assertSame( 5.68, $this->rates->convert( 500.0, 'INR', 'USD' ), '500 / 88 = 5.6818…, rounded to the cent.' );
	}

	public function test_dollars_convert_to_rupees_and_euros(): void {
		$this->assertSame( 880.0, $this->rates->convert( 10.0, 'USD', 'INR' ) );
		$this->assertSame( 8.6, $this->rates->convert( 10.0, 'USD', 'EUR' ) );
	}

	public function test_cross_rates_go_through_the_anchor_and_round_once(): void {
		$this->assertSame( 880.0, $this->rates->convert( 8.60, 'EUR', 'INR' ), '€8.60 is $10, which is ₹880.' );

		// ₹5,000 is $56.8181…, which is €48.8636… → €48.86. Rounding the
		// dollars first ($56.82 × 0.86 = €48.8652 → €48.87) would be a cent
		// out, so the conversion rounds exactly once, at the end.
		$this->assertSame( 48.86, $this->rates->convert( 5000.0, 'INR', 'EUR' ) );
	}

	public function test_same_currency_is_only_rounded(): void {
		$this->assertSame( 12.35, $this->rates->convert( 12.345, 'USD', 'USD' ) );
		$this->assertSame( 500.0, $this->rates->convert( 500.0, 'INR', 'INR' ) );
	}

	public function test_codes_are_case_insensitive(): void {
		$this->assertTrue( $this->rates->supports( 'inr' ) );
		$this->assertSame( 10.0, $this->rates->convert( 880.0, 'inr', 'usd' ) );
	}

	public function test_rate_between_two_currencies(): void {
		$this->assertEqualsWithDelta( 88.0, $this->rates->rate( 'USD', 'INR' ), 1e-9 );
		$this->assertEqualsWithDelta( 1 / 88, $this->rates->rate( 'INR', 'USD' ), 1e-12 );
		$this->assertEqualsWithDelta( 88 / 0.86, $this->rates->rate( 'EUR', 'INR' ), 1e-9 );
	}

	public function test_unusable_rates_are_dropped_not_kept(): void {
		$rates = new ExchangeRates(
			[
				'INR' => 0,
				'EUR' => -1,
				'GBP' => 'abc',
				'JPY' => INF,
				'XX'  => 2,
				'USD' => 5,
			]
		);

		$this->assertSame( [ 'USD' ], $rates->codes(), 'Only the anchor survives; USD cannot be re-quoted against itself.' );
		$this->assertFalse( $rates->supports( 'INR' ), 'A zero rate would price every rupee product at nothing.' );
		$this->assertSame( 0.0, $rates->per_anchor( 'INR' ) );
	}

	public function test_converting_an_unknown_currency_throws(): void {
		$this->expectException( InvalidArgumentException::class );

		$this->rates->convert( 10.0, 'GBP', 'USD' );
	}

	public function test_numeric_strings_from_the_settings_form_are_accepted(): void {
		$rates = new ExchangeRates( [ 'INR' => '87.5' ] );

		$this->assertSame( 8.0, $rates->convert( 700.0, 'INR', 'USD' ) );
	}

	public function test_store_precision_is_respected(): void {
		$this->assertSame( 5.682, $this->rates->convert( 500.0, 'INR', 'USD', 3 ) );
		$this->assertSame( 6.0, $this->rates->convert( 500.0, 'INR', 'USD', 0 ) );
	}
}
