<?php
/**
 * Shows a product's price in its own currency.
 *
 * @package BoneHornCrafts\Core
 */

declare( strict_types = 1 );

namespace BoneHornCrafts\Core\Pricing\Currency;

defined( 'ABSPATH' ) || exit;

use BoneHornCrafts\Core\Contracts\HookableInterface;
use BoneHornCrafts\Core\Product\ProductMeta;
use WC_Product;
use WC_Product_Variable;

/**
 * Renders "₹500.00 ≈ $5.68" for a product priced in a currency other than the
 * store's.
 *
 * Only the price *display* changes, and only on the product itself: shop
 * cards, the product page, the selected variation, the hero, the sticky
 * add-to-cart bar, the products list in the admin. The cart, checkout, order
 * and PayPal keep showing and charging the store currency, which is why the
 * store-currency amount is always printed beside the own-currency one — a
 * customer who sees rupees on the product page and dollars in the cart should
 * already have been told, next to the price, what the dollar figure would be.
 *
 * Runs before PriceFormatter's unit suffix (priority 10), so "per matched
 * pair" still lands at the end of the whole string.
 */
final class CurrencyPriceDisplay implements HookableInterface {

	/**
	 * Constructor.
	 *
	 * @param ProductCurrency $currency   Per-product currency state.
	 * @param StoreCurrencies $currencies Store currency and rates.
	 */
	public function __construct( private ProductCurrency $currency, private StoreCurrencies $currencies ) {}

	/**
	 * {@inheritDoc}
	 */
	public function register_hooks(): void {
		add_filter( 'woocommerce_get_price_html', [ $this, 'render' ], 5, 2 );
	}

	/**
	 * Replaces the price markup for products priced in a foreign currency.
	 *
	 * @param string     $price_html Store-currency markup WooCommerce built.
	 * @param WC_Product $product    Product or variation.
	 */
	public function render( string $price_html, WC_Product $product ): string {
		if ( '' === $price_html ) {
			return $price_html;
		}

		$own = $product instanceof WC_Product_Variable
			? $this->variable_markup( $product )
			: $this->single_markup( $product );

		return null === $own ? $price_html : $own;
	}

	/**
	 * Markup for a simple product, an external product or one variation.
	 *
	 * @param WC_Product $product Product.
	 */
	private function single_markup( WC_Product $product ): ?string {
		$code = $this->currency->display_currency( $product );

		if ( $this->currencies->store() === $code ) {
			return null;
		}

		$regular = (float) ProductMeta::source_regular_price( $product );
		$sale    = ProductMeta::source_sale_price( $product );
		$on_sale = $product->is_on_sale() && '' !== $sale;
		$active  = $on_sale ? (float) $sale : $regular;

		// Keep the own-currency figure on the same tax basis as the store
		// price WooCommerce would display (inclusive or exclusive of tax, per
		// the store's settings), by scaling with the same ratio.
		$charged = (float) $product->get_price();
		$display = (float) wc_get_price_to_display( $product );
		$ratio   = $charged > 0 ? $display / $charged : 1.0;

		$own = $on_sale
			? wc_format_sale_price(
				$this->money( $regular * $ratio, $code ),
				$this->money( $active * $ratio, $code )
			)
			: $this->money( $active * $ratio, $code );

		return $this->wrap( $own, (string) wc_price( $display ) );
	}

	/**
	 * Markup for a variable product: a range in its own currency.
	 *
	 * Built from the variations WooCommerce itself would price — visible and
	 * purchasable — so the range cannot include a hidden size. If any of them
	 * lacks an own-currency price, the store-currency range is left alone:
	 * half a range in rupees and half in dollars is worse than none.
	 *
	 * @param WC_Product_Variable $product Variable product.
	 */
	private function variable_markup( WC_Product_Variable $product ): ?string {
		$store = $this->currencies->store();
		$code  = strtoupper( (string) $product->get_meta( ProductMeta::PRICE_CURRENCY, true ) );
		$rates = $this->currencies->rates();

		if ( '' === $code || $store === $code || ! $rates->supports( $code ) || ! $rates->supports( $store ) ) {
			return null;
		}

		$display = $product->get_variation_prices( true );
		$raw     = $product->get_variation_prices( false );
		$ids     = array_map( 'intval', array_keys( $display['price'] ?? [] ) );

		if ( [] === $ids ) {
			return null;
		}

		// One query for every variation's meta instead of one per variation.
		update_meta_cache( 'post', $ids );

		$own = [];

		foreach ( $ids as $id ) {
			if ( strtoupper( (string) get_post_meta( $id, ProductMeta::PRICE_CURRENCY, true ) ) !== $code ) {
				return null;
			}

			$regular = (string) get_post_meta( $id, ProductMeta::SOURCE_REGULAR_PRICE, true );
			$sale    = (string) get_post_meta( $id, ProductMeta::SOURCE_SALE_PRICE, true );

			if ( '' === $regular ) {
				return null;
			}

			$charged = (float) ( $raw['price'][ $id ] ?? 0 );
			$on_sale = '' !== $sale && $charged < (float) ( $raw['regular_price'][ $id ] ?? 0 );
			$ratio   = $charged > 0 ? (float) $display['price'][ $id ] / $charged : 1.0;

			$own[ $id ] = ( $on_sale ? (float) $sale : (float) $regular ) * $ratio;
		}

		$own_html = $this->range( min( $own ), max( $own ), $code );
		$charged  = array_map( 'floatval', $display['price'] );

		return $this->wrap(
			$own_html,
			$this->range( min( $charged ), max( $charged ), $store )
		);
	}

	/**
	 * A single amount, or "min – max" when they differ.
	 *
	 * @param float  $min  Lowest amount.
	 * @param float  $max  Highest amount.
	 * @param string $code Currency.
	 */
	private function range( float $min, float $max, string $code ): string {
		if ( abs( $max - $min ) < 0.005 ) {
			return $this->money( $min, $code );
		}

		return (string) wc_format_price_range( $this->money( $min, $code ), $this->money( $max, $code ) );
	}

	/**
	 * Formats an amount in a given currency.
	 *
	 * @param float  $amount Amount.
	 * @param string $code   Currency.
	 */
	private function money( float $amount, string $code ): string {
		return (string) wc_price( $amount, [ 'currency' => $code ] );
	}

	/**
	 * Own-currency price followed by what is charged.
	 *
	 * @param string $own     Own-currency markup.
	 * @param string $charged Store-currency markup.
	 */
	private function wrap( string $own, string $charged ): string {
		return sprintf(
			'<span class="bhc-price-own">%1$s</span> <span class="bhc-price__converted"><span class="screen-reader-text">%2$s</span><span aria-hidden="true">≈ </span>%3$s</span>',
			$own,
			/* translators: Read by screen readers before the store-currency price shown beside a product's own-currency price. */
			esc_html__( 'Charged at checkout as', 'bhc-commerce-core' ),
			$charged
		);
	}
}
