<?php
/**
 * Per-product pricing currency.
 *
 * @package BoneHornCrafts\Core
 */

declare( strict_types = 1 );

namespace BoneHornCrafts\Core\Pricing\Currency;

defined( 'ABSPATH' ) || exit;

use BoneHornCrafts\Core\Contracts\HookableInterface;
use BoneHornCrafts\Core\Contracts\LoggerInterface;
use BoneHornCrafts\Core\Product\ProductMeta;
use WC_Product;
use WeakMap;

/**
 * Keeps a product's own-currency price and its store-currency price in step.
 *
 * The model, in one paragraph: WooCommerce's regular and sale price fields
 * always hold the amount a customer is **charged**, in the store currency.
 * That keeps everything WooCommerce and every other plugin builds on those
 * fields — the price lookup table behind sorting and the price filter, the
 * cart, PayPal, the Google listing feed, analytics — in one currency, with no
 * conversion filters for any of them to miss. A product priced in rupees or
 * euros additionally carries its price in that currency, and the charged price
 * is derived from it at the configured rate.
 *
 * Whichever side was edited last wins:
 *
 * - The product editor writes the own-currency price, and the charged price is
 *   recomputed from it.
 * - Anything else that changes the charged price directly — quick edit, bulk
 *   edit, a CSV import, the REST API, WooCommerce's bulk variation actions —
 *   re-derives the own-currency price from it, so the two never disagree on
 *   the storefront.
 * - Changing an exchange rate re-derives every charged price from its
 *   own-currency price ({@see self::reprice_all()}).
 * - Changing a product's currency from the products list keeps what the
 *   customer pays and re-expresses it in the new currency.
 */
final class ProductCurrency implements HookableInterface {

	/**
	 * Items whose store prices this class has just set, so the save hook does
	 * not mistake them for an outside edit and convert them straight back.
	 *
	 * @var WeakMap<WC_Product, true>
	 */
	private WeakMap $priced;

	/**
	 * Constructor.
	 *
	 * @param StoreCurrencies $currencies Store currency and rates.
	 * @param LoggerInterface $logger     Logger.
	 */
	public function __construct( private StoreCurrencies $currencies, private LoggerInterface $logger ) {
		$this->priced = new WeakMap();
	}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		// Late, so a plugin that adjusts prices on the way in has had its say
		// before the own-currency price is derived from the result. Variations
		// fire this same hook: WC_Product_Variation inherits the 'product'
		// object type, so there is no separate variation hook to add.
		add_action( 'woocommerce_before_product_object_save', [ $this, 'follow_store_price' ], 20 );
	}

	/**
	 * Currency a product or variation is shown in on the storefront.
	 *
	 * Its own currency only when it has a usable price in it; otherwise the
	 * store currency, so a half-configured product still shows the price it
	 * will be charged at rather than nothing.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function display_currency( WC_Product $product ): string {
		$store = $this->currencies->store();
		$code  = ProductMeta::price_currency( $product );

		if ( '' === $code || $store === $code || '' === ProductMeta::source_regular_price( $product ) ) {
			return $store;
		}

		return $this->currencies->rates()->supports( $code ) && $this->currencies->rates()->supports( $store ) ? $code : $store;
	}

	/**
	 * The pricing currency chosen for a product. Variations report their
	 * parent's, because the choice is made once per product.
	 *
	 * @param WC_Product $product Product or variation.
	 */
	public function chosen( WC_Product $product ): string {
		$code = $product->is_type( 'variation' )
			? get_post_meta( $product->get_parent_id(), ProductMeta::PRICE_CURRENCY, true )
			: $product->get_meta( ProductMeta::PRICE_CURRENCY, true );

		return $this->currencies->normalize( $code );
	}

	/**
	 * Applies a price typed into the product editor.
	 *
	 * @param WC_Product $item     Simple product, external product or variation.
	 * @param string     $currency Chosen currency.
	 * @param string     $regular  Regular price in that currency, '' for none.
	 * @param string     $sale     Sale price in that currency, '' for none.
	 */
	public function apply( WC_Product $item, string $currency, string $regular, string $sale ): void {
		$currency = $this->currencies->normalize( $currency );

		if ( $this->currencies->store() === $currency ) {
			$this->clear( $item );

			return;
		}

		if ( '' === $regular ) {
			// Nothing typed in the product's own currency: keep what customers
			// pay and express it in that currency instead of zeroing the price.
			$this->adopt( $item, $currency );

			return;
		}

		ProductMeta::set( $item, ProductMeta::PRICE_CURRENCY, $currency );
		ProductMeta::set( $item, ProductMeta::SOURCE_REGULAR_PRICE, $regular );
		$this->set_or_delete( $item, ProductMeta::SOURCE_SALE_PRICE, $sale );

		$this->price_from_source( $item );
	}

	/**
	 * Records a variable product's currency choice. Its variations hold the
	 * prices; {@see self::rebase_children()} brings them into line.
	 *
	 * @param WC_Product $product  Variable product.
	 * @param string     $currency Chosen currency.
	 */
	public function choose( WC_Product $product, string $currency ): void {
		$currency = $this->currencies->normalize( $currency );

		if ( $this->currencies->store() === $currency ) {
			$product->delete_meta_data( ProductMeta::PRICE_CURRENCY );

			return;
		}

		ProductMeta::set( $product, ProductMeta::PRICE_CURRENCY, $currency );
	}

	/**
	 * Puts every variation of a variable product into its currency, saving
	 * only the ones that change.
	 *
	 * @param WC_Product $product  Variable product.
	 * @param string     $currency Currency to put them in.
	 *
	 * @return int Variations changed.
	 */
	public function rebase_children( WC_Product $product, string $currency ): int {
		$currency = $this->currencies->normalize( $currency );
		$changed  = 0;

		foreach ( $product->get_children() as $child_id ) {
			$child = wc_get_product( $child_id );

			if ( ! $child instanceof WC_Product ) {
				continue;
			}

			if ( $this->save_if_changed( $child, fn () => $this->rebase( $child, $currency ) ) ) {
				++$changed;
			}
		}

		return $changed;
	}

	/**
	 * Changes a product's pricing currency without changing what customers
	 * pay, and saves it. Used by the products list, where there is no
	 * own-currency price field to type into.
	 *
	 * @param WC_Product $product  Product.
	 * @param string     $currency New currency.
	 *
	 * @return bool Whether anything changed.
	 */
	public function switch_currency( WC_Product $product, string $currency ): bool {
		$currency = $this->currencies->normalize( $currency );

		if ( $product->is_type( 'variable' ) ) {
			$before = (string) $product->get_meta( ProductMeta::PRICE_CURRENCY, true );

			$this->choose( $product, $currency );
			$product->save();

			$children = $this->rebase_children( $product, $currency );

			return $children > 0 || $before !== (string) $product->get_meta( ProductMeta::PRICE_CURRENCY, true );
		}

		if ( $product->is_type( 'grouped' ) ) {
			return false;
		}

		return $this->save_if_changed( $product, fn () => $this->rebase( $product, $currency ) );
	}

	/**
	 * Recomputes every charged price from its own-currency price. Run after an
	 * exchange rate changes.
	 *
	 * @return array{checked:int, changed:int, skipped:int}
	 */
	public function reprice_all(): array {
		$ids = get_posts(
			[
				'post_type'      => [ 'product', 'product_variation' ],
				'post_status'    => 'any',
				'fields'         => 'ids',
				'posts_per_page' => -1,
				'no_found_rows'  => true,
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Admin-triggered maintenance, not a page render; the key is set on a handful of products.
				'meta_query'     => [
					[
						'key'     => ProductMeta::PRICE_CURRENCY,
						'compare' => 'EXISTS',
					],
				],
			]
		);

		$rates  = $this->currencies->rates();
		$result = [
			'checked' => 0,
			'changed' => 0,
			'skipped' => 0,
		];

		foreach ( $ids as $id ) {
			$item = wc_get_product( (int) $id );

			// A variable product only records the choice; its variations,
			// which are in this list too, carry the prices.
			if ( ! $item instanceof WC_Product || $item->is_type( 'variable' ) || $item->is_type( 'grouped' ) ) {
				continue;
			}

			++$result['checked'];

			$code = strtoupper( (string) $item->get_meta( ProductMeta::PRICE_CURRENCY, true ) );

			if ( ! $rates->supports( $code ) || ! $rates->supports( $this->currencies->store() ) ) {
				++$result['skipped'];

				$this->logger->warning(
					'Product priced in a currency with no exchange rate was left unchanged.',
					[
						'product_id' => $item->get_id(),
						'currency'   => $code,
					]
				);

				continue;
			}

			if ( $this->save_if_changed( $item, fn () => $this->rebase( $item, $code ) ) ) {
				++$result['changed'];
			}
		}

		return $result;
	}

	/**
	 * Re-derives the own-currency price when the charged price was changed
	 * from somewhere other than the product editor.
	 *
	 * @param WC_Product $item Product or variation about to be saved.
	 */
	public function follow_store_price( WC_Product $item ): void {
		if ( isset( $this->priced[ $item ] ) ) {
			unset( $this->priced[ $item ] );

			return;
		}

		$changes = $item->get_changes();

		if ( ! array_key_exists( 'regular_price', $changes ) && ! array_key_exists( 'sale_price', $changes ) ) {
			return;
		}

		$code  = strtoupper( (string) $item->get_meta( ProductMeta::PRICE_CURRENCY, true ) );
		$store = $this->currencies->store();

		if ( '' === $code || $store === $code || ! $this->currencies->rates()->supports( $code ) || ! $this->currencies->rates()->supports( $store ) ) {
			return;
		}

		$this->adopt( $item, $code );
	}

	/**
	 * Brings one item into a currency: priced from its own-currency price when
	 * it already has one in that currency, otherwise re-expressed from what
	 * customers pay.
	 *
	 * @param WC_Product $item     Simple product, external product or variation.
	 * @param string     $currency Target currency.
	 */
	private function rebase( WC_Product $item, string $currency ): void {
		if ( $this->currencies->store() === $currency ) {
			$this->clear( $item );

			return;
		}

		$code    = strtoupper( (string) $item->get_meta( ProductMeta::PRICE_CURRENCY, true ) );
		$regular = (string) $item->get_meta( ProductMeta::SOURCE_REGULAR_PRICE, true );

		if ( $code === $currency && '' !== $regular ) {
			$this->price_from_source( $item );

			return;
		}

		$this->adopt( $item, $currency );
	}

	/**
	 * Sets the charged prices from the own-currency prices.
	 *
	 * @param WC_Product $item Item with a currency and a source regular price.
	 */
	private function price_from_source( WC_Product $item ): void {
		$store    = $this->currencies->store();
		$currency = strtoupper( (string) $item->get_meta( ProductMeta::PRICE_CURRENCY, true ) );
		$regular  = (string) $item->get_meta( ProductMeta::SOURCE_REGULAR_PRICE, true );
		$sale     = (string) $item->get_meta( ProductMeta::SOURCE_SALE_PRICE, true );

		$item->set_regular_price( $this->format( $this->currencies->convert( (float) $regular, $currency, $store ) ) );

		// Same rule WooCommerce applies to its own fields: a "sale" price that
		// is not below the regular price is not a sale.
		if ( '' !== $sale && (float) $sale < (float) $regular ) {
			$item->set_sale_price( $this->format( $this->currencies->convert( (float) $sale, $currency, $store ) ) );
		} else {
			$item->set_sale_price( '' );
			$item->delete_meta_data( ProductMeta::SOURCE_SALE_PRICE );
		}

		$this->priced[ $item ] = true;
	}

	/**
	 * Expresses the current charged prices in another currency.
	 *
	 * @param WC_Product $item     Product or variation.
	 * @param string     $currency Currency to express them in.
	 */
	private function adopt( WC_Product $item, string $currency ): void {
		$store   = $this->currencies->store();
		$regular = (string) $item->get_regular_price( 'edit' );
		$sale    = (string) $item->get_sale_price( 'edit' );

		ProductMeta::set( $item, ProductMeta::PRICE_CURRENCY, $currency );

		$this->set_or_delete(
			$item,
			ProductMeta::SOURCE_REGULAR_PRICE,
			'' === $regular ? '' : $this->format( $this->currencies->convert( (float) $regular, $store, $currency ) )
		);

		$this->set_or_delete(
			$item,
			ProductMeta::SOURCE_SALE_PRICE,
			'' === $sale ? '' : $this->format( $this->currencies->convert( (float) $sale, $store, $currency ) )
		);
	}

	/**
	 * Returns an item to plain store-currency pricing.
	 *
	 * @param WC_Product $item Product or variation.
	 */
	private function clear( WC_Product $item ): void {
		$item->delete_meta_data( ProductMeta::PRICE_CURRENCY );
		$item->delete_meta_data( ProductMeta::SOURCE_REGULAR_PRICE );
		$item->delete_meta_data( ProductMeta::SOURCE_SALE_PRICE );
	}

	/**
	 * Runs a change and saves the item only if it altered a price or the
	 * currency fields, so a rate that moves nothing does not rewrite (and
	 * re-index, and purge from every cache) the whole catalogue.
	 *
	 * @param WC_Product $item   Item.
	 * @param callable   $change Mutation.
	 */
	private function save_if_changed( WC_Product $item, callable $change ): bool {
		$before = $this->snapshot( $item );

		$change();

		$changed = $before !== $this->snapshot( $item );

		if ( $changed ) {
			$item->save();
		}

		unset( $this->priced[ $item ] );

		return $changed;
	}

	/**
	 * The fields this class owns, for change detection.
	 *
	 * @param WC_Product $item Item.
	 *
	 * @return string[]
	 */
	private function snapshot( WC_Product $item ): array {
		return [
			(string) $item->get_regular_price( 'edit' ),
			(string) $item->get_sale_price( 'edit' ),
			(string) $item->get_meta( ProductMeta::PRICE_CURRENCY, true ),
			(string) $item->get_meta( ProductMeta::SOURCE_REGULAR_PRICE, true ),
			(string) $item->get_meta( ProductMeta::SOURCE_SALE_PRICE, true ),
		];
	}

	/**
	 * Writes a meta value, or removes the key when the value is empty.
	 *
	 * @param WC_Product $item  Item.
	 * @param string     $key   Meta key.
	 * @param string     $value Value.
	 */
	private function set_or_delete( WC_Product $item, string $key, string $value ): void {
		if ( '' === $value ) {
			$item->delete_meta_data( $key );

			return;
		}

		ProductMeta::set( $item, $key, $value );
	}

	/**
	 * Formats an amount the way WooCommerce stores prices.
	 *
	 * @param float $amount Amount.
	 */
	private function format( float $amount ): string {
		return (string) wc_format_decimal( $amount, $this->currencies->decimals() );
	}
}
