<?php
/**
 * One-time store currency correction.
 *
 * @package BoneHornCrafts\Core
 */

declare( strict_types = 1 );

namespace BoneHornCrafts\Core\Pricing\Currency;

defined( 'ABSPATH' ) || exit;

use BoneHornCrafts\Core\Contracts\LoggerInterface;

/**
 * Moves a store that was set up in rupees onto US dollars, once.
 *
 * The production store's WooCommerce currency was INR while every price in it
 * had been entered as a dollar amount: a Viking drinking horn listed at
 * "₹10.00", a bone guitar pick at "₹0.95". The numbers were right and the
 * label was wrong, so the fix is the label: switch the store currency and
 * leave every price exactly as it is. It is also what lets PayPal take the
 * payment — PayPal does not accept rupees from buyers outside India.
 *
 * Runs once, recorded in an option, and only when the currency is INR. A store
 * deliberately set to any other currency is left alone, and so is one switched
 * back to rupees by hand after this has run.
 */
final class StoreCurrencyMigration {

	/**
	 * Records that the migration ran, and what it did.
	 */
	public const DONE_OPTION = 'bhc_store_currency_migration';

	/**
	 * Currency the store is moved off.
	 */
	private const FROM = 'INR';

	/**
	 * Currency the store is moved onto.
	 */
	private const TO = 'USD';

	/**
	 * Constructor.
	 *
	 * @param LoggerInterface $logger Logger.
	 */
	public function __construct( private LoggerInterface $logger ) {}

	/**
	 * Runs the migration if it has not run before.
	 *
	 * @return bool Whether the store currency was changed.
	 */
	public function run(): bool {
		if ( false !== get_option( self::DONE_OPTION, false ) ) {
			return false;
		}

		$current = strtoupper( (string) get_option( 'woocommerce_currency', '' ) );
		$changed = self::FROM === $current;

		if ( $changed ) {
			update_option( 'woocommerce_currency', self::TO );

			$this->logger->info(
				'Store currency moved from INR to USD; product prices were already dollar amounts and are unchanged.',
				[
					'from' => self::FROM,
					'to'   => self::TO,
				]
			);
		}

		update_option(
			self::DONE_OPTION,
			[
				'from' => $current,
				'to'   => $changed ? self::TO : $current,
				'at'   => time(),
			],
			false
		);

		return $changed;
	}
}
