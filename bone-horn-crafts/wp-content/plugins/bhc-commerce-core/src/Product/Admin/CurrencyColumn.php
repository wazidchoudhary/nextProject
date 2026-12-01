<?php
/**
 * Pricing currency in the products list.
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
 * Shows each product's pricing currency in the products list, and lets quick
 * edit and bulk edit change it.
 *
 * The list has no own-currency price field to type into — its price fields are
 * WooCommerce's, in the store currency — so changing a product's currency here
 * keeps what customers pay and re-expresses it in the new currency. Setting an
 * exact rupee or euro figure is done in the product editor.
 */
final class CurrencyColumn implements HookableInterface {

	/**
	 * Column key.
	 */
	public const COLUMN = 'bhc_currency';

	/**
	 * Request field shared by quick edit and bulk edit.
	 */
	private const FIELD = 'bhc_price_currency';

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
		add_filter( 'manage_edit-product_columns', [ $this, 'add_column' ], 20 );
		add_action( 'manage_product_posts_custom_column', [ $this, 'render_column' ], 10, 2 );
		add_action( 'woocommerce_product_quick_edit_end', [ $this, 'render_quick_edit' ] );
		add_action( 'woocommerce_product_bulk_edit_end', [ $this, 'render_bulk_edit' ] );
		add_action( 'woocommerce_product_quick_edit_save', [ $this, 'save' ] );
		add_action( 'woocommerce_product_bulk_edit_save', [ $this, 'save' ] );
	}

	/**
	 * Inserts the column after Price.
	 *
	 * @param array<string, string> $columns Columns.
	 *
	 * @return array<string, string>
	 */
	public function add_column( array $columns ): array {
		$label = __( 'Currency', 'bhc-commerce-core' );

		if ( ! isset( $columns['price'] ) ) {
			$columns[ self::COLUMN ] = $label;

			return $columns;
		}

		$out = [];

		foreach ( $columns as $key => $value ) {
			$out[ $key ] = $value;

			if ( 'price' === $key ) {
				$out[ self::COLUMN ] = $label;
			}
		}

		return $out;
	}

	/**
	 * Renders the column cell.
	 *
	 * Reads post meta rather than loading a WC_Product: the list table has
	 * already primed every row's meta in one query, and a product object here
	 * would cost an uncached meta query per row.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Product id.
	 */
	public function render_column( string $column, $post_id ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}

		$code = $this->currencies->normalize( get_post_meta( (int) $post_id, ProductMeta::PRICE_CURRENCY, true ) );

		printf(
			'<span class="bhc-currency-code%1$s" data-bhc-currency="%2$s" title="%3$s">%2$s</span>',
			$this->currencies->store() === $code ? '' : ' bhc-currency-code--foreign',
			esc_attr( $code ),
			esc_attr( $this->currencies->label( $code ) )
		);
	}

	/**
	 * Quick edit select. The editor script sets its value from the row.
	 */
	public function render_quick_edit(): void {
		$this->print_select( false );
	}

	/**
	 * Bulk edit select, defaulting to "no change".
	 */
	public function render_bulk_edit(): void {
		$this->print_select( true );
	}

	/**
	 * Applies a currency chosen in quick edit or bulk edit.
	 *
	 * @param WC_Product $product Product WooCommerce has just saved.
	 */
	public function save( WC_Product $product ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce verifies woocommerce_quick_edit_nonce in bulk_and_quick_edit_save_post() before either save action fires.
		$raw = isset( $_REQUEST[ self::FIELD ] ) ? strtoupper( sanitize_text_field( wp_unslash( (string) $_REQUEST[ self::FIELD ] ) ) ) : '';

		if ( '' === $raw || ! $this->currencies->is_choice( $raw ) || ! current_user_can( 'edit_post', $product->get_id() ) ) {
			return;
		}

		if ( $this->currency->chosen( $product ) === $raw ) {
			return;
		}

		$this->currency->switch_currency( $product, $raw );
	}

	/**
	 * Prints the select inside WooCommerce's quick/bulk edit panel.
	 *
	 * @param bool $bulk Whether this is the bulk edit panel.
	 */
	private function print_select( bool $bulk ): void {
		$options = $bulk ? '<option value="">' . esc_html__( '— No change —', 'bhc-commerce-core' ) . '</option>' : '';

		foreach ( $this->currencies->choices() as $code => $label ) {
			$options .= sprintf( '<option value="%1$s">%2$s</option>', esc_attr( $code ), esc_html( $label ) );
		}

		printf(
			'<label class="alignleft bhc-currency-edit"><span class="title">%1$s</span><span class="input-text-wrap"><select name="%2$s"%3$s>%4$s</select></span></label>',
			esc_html__( 'Currency', 'bhc-commerce-core' ),
			esc_attr( self::FIELD ),
			$bulk ? '' : ' data-bhc-quick-currency',
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each option escaped above.
			$options
		);
	}
}
