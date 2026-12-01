<?php
/**
 * Pricing currency fields in the product editor.
 *
 * @package BoneHornCrafts\Core
 */

declare( strict_types = 1 );

namespace BoneHornCrafts\Core\Product\Admin;

defined( 'ABSPATH' ) || exit;

use BoneHornCrafts\Core\Contracts\HookableInterface;
use BoneHornCrafts\Core\Pricing\Currency\ProductCurrency;
use BoneHornCrafts\Core\Pricing\Currency\StoreCurrencies;
use BoneHornCrafts\Core\Product\ProductMeta;
use WC_Product;

/**
 * Adds "Pricing currency" to the General tab, and own-currency price fields
 * beside WooCommerce's own — for a simple product in the pricing group, for a
 * variable product inside each variation.
 *
 * WooCommerce's regular and sale price fields stay on the screen and keep
 * meaning what they always meant: the price charged, in the store currency.
 * When a product is priced in rupees or euros they become read-only and the
 * editor script fills them in live from the own-currency price, so the shop
 * owner can see exactly what a customer will pay before pressing Update. The
 * server recomputes them on save regardless; the script is a preview, not the
 * authority.
 */
final class CurrencyFields implements HookableInterface {

	private const NONCE_ACTION = 'bhc_save_product_currency';
	private const NONCE_FIELD  = 'bhc_product_currency_nonce';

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
		add_action( 'woocommerce_product_options_general_product_data', [ $this, 'render_selector' ] );
		add_action( 'woocommerce_product_options_pricing', [ $this, 'render_product_prices' ] );
		add_action( 'woocommerce_variation_options_pricing', [ $this, 'render_variation_prices' ], 10, 3 );
		add_action( 'woocommerce_admin_process_product_object', [ $this, 'save_product' ], 20 );
		add_action( 'woocommerce_admin_process_variation_object', [ $this, 'save_variation' ], 20, 2 );
	}

	/**
	 * Renders the currency select.
	 *
	 * Printed at the end of the General tab, which is the one place every
	 * product type that has a price can reach; the editor script lifts it to
	 * the top of the tab, above the prices it governs.
	 */
	public function render_selector(): void {
		$product = $this->current_product();
		$chosen  = null === $product ? $this->currencies->store() : $this->currency->chosen( $product );
		$choices = $this->currencies->choices();

		echo '<div class="options_group hide_if_grouped bhc-currency" data-bhc-currency-group>';

		wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD );

		woocommerce_wp_select(
			[
				'id'                => 'bhc_price_currency',
				'value'             => $chosen,
				'label'             => __( 'Pricing currency', 'bhc-commerce-core' ),
				'options'           => $choices,
				'desc_tip'          => true,
				'description'       => sprintf(
					/* translators: %s: store currency code, e.g. USD. */
					__( 'The currency this product\'s price is entered in and shown in on the shop. Checkout and PayPal always charge in %s, converted at the rates under Bone Horn Crafts → Settings.', 'bhc-commerce-core' ),
					$this->currencies->store()
				),
				'custom_attributes' => [ 'data-bhc-currency-select' => '1' ],
			]
		);

		if ( count( $choices ) < 2 ) {
			printf(
				'<p class="form-field"><span class="description">%s</span></p>',
				esc_html__( 'Other currencies are unavailable because the store currency has no exchange rate.', 'bhc-commerce-core' )
			);
		}

		echo '</div>';
	}

	/**
	 * Own-currency price fields for a simple or external product.
	 */
	public function render_product_prices(): void {
		$product = $this->current_product();
		$chosen  = null === $product ? $this->currencies->store() : $this->currency->chosen( $product );

		[ $regular, $sale ] = null === $product ? [ '', '' ] : $this->source_prices( $product, $chosen );

		$this->print_price_block(
			$chosen,
			[
				'regular_id'   => 'bhc_source_regular_price',
				'regular_name' => 'bhc_source_regular_price',
				'sale_id'      => 'bhc_source_sale_price',
				'sale_name'    => 'bhc_source_sale_price',
				'store_reg'    => '#_regular_price',
				'store_sale'   => '#_sale_price',
				'row_class'    => 'form-field',
				'extra_class'  => '',
				'hidden_input' => '',
			],
			$regular,
			$sale
		);
	}

	/**
	 * Own-currency price fields inside one variation.
	 *
	 * @param int      $loop           Position of the variation in the form.
	 * @param array    $variation_data Variation data (unused).
	 * @param \WP_Post $variation      Variation post.
	 */
	public function render_variation_prices( $loop, $variation_data, $variation ): void {
		unset( $variation_data );

		$loop = (int) $loop;
		$item = $variation instanceof \WP_Post ? wc_get_product( $variation->ID ) : null;

		if ( ! $item instanceof WC_Product ) {
			return;
		}

		$chosen = $this->currency->chosen( $item );

		[ $regular, $sale ] = $this->source_prices( $item, $chosen );

		// Carries the parent's currency into the variation's own save request.
		// WooCommerce saves variations over ajax before it submits the product
		// form, so without this a variation would be saved against the
		// currency the product had *before* this edit, not the one on screen.
		$hidden = sprintf(
			'<input type="hidden" name="bhc_variable_price_currency[%1$d]" value="%2$s" data-bhc-variation-currency />',
			$loop,
			esc_attr( $chosen )
		);

		$this->print_price_block(
			$chosen,
			[
				'regular_id'   => 'bhc_variable_source_regular_price' . $loop,
				'regular_name' => 'bhc_variable_source_regular_price[' . $loop . ']',
				'sale_id'      => 'bhc_variable_source_sale_price' . $loop,
				'sale_name'    => 'bhc_variable_source_sale_price[' . $loop . ']',
				'store_reg'    => '[name="variable_regular_price[' . $loop . ']"]',
				'store_sale'   => '[name="variable_sale_price[' . $loop . ']"]',
				'row_class'    => 'form-row',
				'extra_class'  => ' bhc-source-prices--variation',
				'hidden_input' => $hidden,
			],
			$regular,
			$sale
		);
	}

	/**
	 * Saves the product-level fields.
	 *
	 * @param WC_Product $product Product being saved.
	 */
	public function save_product( WC_Product $product ): void {
		$nonce = isset( $_POST[ self::NONCE_FIELD ] )
			? sanitize_text_field( wp_unslash( (string) $_POST[ self::NONCE_FIELD ] ) )
			: '';

		if ( '' === $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}

		$currency = $this->currencies->normalize(
			isset( $_POST['bhc_price_currency'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['bhc_price_currency'] ) ) : ''
		);

		if ( $product->is_type( 'grouped' ) ) {
			return;
		}

		if ( $product->is_type( 'variable' ) ) {
			// The variations the shop owner edited were saved a moment ago,
			// over ajax, with this currency. This catches the rest — the ones
			// on another page of the variations list, or never opened — and
			// re-expresses their current prices in the new currency.
			$this->currency->choose( $product, $currency );
			$this->currency->rebase_children( $product, $currency );

			return;
		}

		$this->currency->apply(
			$product,
			$currency,
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised in price_input().
			$this->price_input( wp_unslash( $_POST['bhc_source_regular_price'] ?? '' ) ),
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised in price_input().
			$this->price_input( wp_unslash( $_POST['bhc_source_sale_price'] ?? '' ) )
		);
	}

	/**
	 * Saves one variation's fields.
	 *
	 * Runs inside WC_AJAX::save_variations(), which has already checked the
	 * `save-variations` nonce and the `edit_products` capability.
	 *
	 * @param WC_Product $variation Variation being saved.
	 * @param int        $index     Its position in the posted arrays.
	 */
	public function save_variation( WC_Product $variation, $index ): void {
		$index = (int) $index;

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by WooCommerce before this action fires; see the docblock.
		if ( ! isset( $_POST['bhc_variable_price_currency'][ $index ] ) && ! isset( $_POST['bhc_variable_source_regular_price'][ $index ] ) ) {
			// Saved by something that does not render these fields. Leave the
			// variation as it is; the save hook keeps it consistent.
			return;
		}

		$currency = isset( $_POST['bhc_variable_price_currency'][ $index ] )
			? $this->currencies->normalize( sanitize_text_field( wp_unslash( (string) $_POST['bhc_variable_price_currency'][ $index ] ) ) )
			: $this->currency->chosen( $variation );

		$this->currency->apply(
			$variation,
			$currency,
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised in price_input().
			$this->price_input( wp_unslash( $_POST['bhc_variable_source_regular_price'][ $index ] ?? '' ) ),
			// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitised in price_input().
			$this->price_input( wp_unslash( $_POST['bhc_variable_source_sale_price'][ $index ] ?? '' ) )
		);
		// phpcs:enable WordPress.Security.NonceVerification.Missing
	}

	/**
	 * The own-currency prices to show in the editor.
	 *
	 * When an item's stored prices are not in the chosen currency yet — a
	 * variation of a product whose currency has just been changed — show what
	 * the save will produce, converted from what customers pay now, rather than
	 * numbers in some other currency under this currency's label.
	 *
	 * @param WC_Product $item   Product or variation.
	 * @param string     $chosen Chosen currency.
	 *
	 * @return array{0:string, 1:string}
	 */
	private function source_prices( WC_Product $item, string $chosen ): array {
		$store = $this->currencies->store();

		if ( $store === $chosen ) {
			return [ '', '' ];
		}

		if ( strtoupper( (string) $item->get_meta( ProductMeta::PRICE_CURRENCY, true ) ) === $chosen ) {
			return [
				(string) $item->get_meta( ProductMeta::SOURCE_REGULAR_PRICE, true ),
				(string) $item->get_meta( ProductMeta::SOURCE_SALE_PRICE, true ),
			];
		}

		$convert = fn ( string $amount ): string => '' === $amount
			? ''
			: (string) wc_format_decimal( $this->currencies->convert( (float) $amount, $store, $chosen ), $this->currencies->decimals() );

		return [
			$convert( (string) $item->get_regular_price( 'edit' ) ),
			$convert( (string) $item->get_sale_price( 'edit' ) ),
		];
	}

	/**
	 * Prints the pair of own-currency inputs.
	 *
	 * @param string                $chosen  Chosen currency.
	 * @param array<string, string> $f       Field names, ids and selectors.
	 * @param string                $regular Regular price value.
	 * @param string                $sale    Sale price value.
	 */
	private function print_price_block( string $chosen, array $f, string $regular, string $sale ): void {
		$foreign = $this->currencies->store() !== $chosen;
		$symbol  = $this->currencies->symbol( $chosen );
		$first   = 'form-row' === $f['row_class'] ? ' form-row-first' : '';
		$last    = 'form-row' === $f['row_class'] ? ' form-row-last' : '';

		printf(
			'<div class="bhc-source-prices%1$s" data-bhc-source data-bhc-store-regular="%2$s" data-bhc-store-sale="%3$s"%4$s>%5$s'
				. '<p class="%6$s%7$s"><label for="%8$s">%9$s (<span data-bhc-symbol>%10$s</span>)</label>'
				. '<input type="text" class="short wc_input_price" id="%8$s" name="%11$s" value="%12$s" placeholder="%13$s" data-bhc-source-regular /></p>'
				. '<p class="%6$s%14$s"><label for="%15$s">%16$s (<span data-bhc-symbol>%10$s</span>)</label>'
				. '<input type="text" class="short wc_input_price" id="%15$s" name="%17$s" value="%18$s" data-bhc-source-sale /></p>'
				. '<p class="%6$s form-row-full bhc-source-prices__note"><span class="description" data-bhc-rate-note>%19$s</span></p>'
				. '</div>',
			esc_attr( $f['extra_class'] ),
			esc_attr( $f['store_reg'] ),
			esc_attr( $f['store_sale'] ),
			$foreign ? '' : ' hidden',
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from esc_attr()'d parts in render_variation_prices().
			$f['hidden_input'],
			esc_attr( $f['row_class'] ),
			esc_attr( $first ),
			esc_attr( $f['regular_id'] ),
			esc_html__( 'Regular price', 'bhc-commerce-core' ),
			esc_html( $symbol ),
			esc_attr( $f['regular_name'] ),
			esc_attr( wc_format_localized_price( $regular ) ),
			esc_attr( wc_format_localized_price( '0' ) ),
			esc_attr( $last ),
			esc_attr( $f['sale_id'] ),
			esc_html__( 'Sale price', 'bhc-commerce-core' ),
			esc_attr( $f['sale_name'] ),
			esc_attr( wc_format_localized_price( $sale ) ),
			esc_html( $this->rate_note( $chosen ) )
		);
	}

	/**
	 * Configuration for the editor script.
	 *
	 * @return array<string, mixed>
	 */
	public function script_data(): array {
		$currencies = [];

		foreach ( array_keys( $this->currencies->choices() ) as $code ) {
			$currencies[ $code ] = [
				'symbol'   => $this->currencies->symbol( $code ),
				'perStore' => $this->currencies->per_store_unit( $code ),
				'note'     => $this->rate_note( $code ),
			];
		}

		return [
			'store'            => $this->currencies->store(),
			'decimals'         => $this->currencies->decimals(),
			'decimalSeparator' => wc_get_price_decimal_separator(),
			'currencies'       => $currencies,
		];
	}

	/**
	 * "Customers are charged the USD prices, worked out at 1 USD = 88 INR."
	 *
	 * @param string $chosen Chosen currency.
	 */
	public function rate_note( string $chosen ): string {
		$rate = $this->currencies->rate_text( $chosen );

		if ( '' === $rate || $this->currencies->store() === $chosen ) {
			return '';
		}

		return sprintf(
			/* translators: 1: store currency code, 2: exchange rate such as "1 USD = 88 INR". */
			__( 'Customers are charged the %1$s prices, worked out at %2$s.', 'bhc-commerce-core' ),
			$this->currencies->store(),
			$rate
		);
	}

	/**
	 * Normalises a typed price: '' for nothing, otherwise a non-negative
	 * decimal in WooCommerce's storage format.
	 *
	 * @param mixed $raw Posted value.
	 */
	private function price_input( mixed $raw ): string {
		$raw = is_scalar( $raw ) ? trim( wc_clean( (string) $raw ) ) : '';

		if ( '' === $raw ) {
			return '';
		}

		$value = (string) wc_format_decimal( $raw );

		return is_numeric( $value ) && (float) $value >= 0 ? $value : '';
	}

	/**
	 * The product on the edit screen.
	 */
	private function current_product(): ?WC_Product {
		global $post;

		$product = $post instanceof \WP_Post ? wc_get_product( $post->ID ) : null;

		return $product instanceof WC_Product ? $product : null;
	}
}
