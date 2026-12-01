/**
 * Pricing currency: product editor and products list.
 *
 * Editor: keeps the own-currency price fields and WooCommerce's store-currency
 * fields in step as the shop owner types. When a product is priced in another
 * currency, WooCommerce's fields become read-only previews of what customers
 * will be charged. The server recomputes those on save; this script only shows
 * the result early.
 *
 * Products list: sets the quick edit currency select from the row being edited.
 *
 * Vanilla, no jQuery. Variations arrive over ajax after the page has loaded, so
 * a MutationObserver picks up each batch as it is inserted.
 */
( function () {
	const config = window.bhcCurrency;

	if ( ! config ) {
		return;
	}

	const factor = Math.pow( 10, config.decimals );

	function parse( value ) {
		const text = String( value || '' ).trim().split( config.decimalSeparator ).join( '.' );

		if ( '' === text ) {
			return null;
		}

		const number = Number( text );

		return Number.isFinite( number ) && number >= 0 ? number : null;
	}

	function format( number ) {
		return ( Math.round( number * factor ) / factor ).toFixed( config.decimals ).split( '.' ).join( config.decimalSeparator );
	}

	function currency( code ) {
		return config.currencies[ code ] || config.currencies[ config.store ];
	}

	function notify( input ) {
		// Bubbling change is what WooCommerce listens for to mark a variation
		// as edited, so it is included in the next variations save.
		input.dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
	}

	/* Editor ------------------------------------------------------------- */

	const select = document.querySelector( '[data-bhc-currency-select]' );

	function storeInputs( block ) {
		const scope = block.closest( '.woocommerce_variation' ) || document;

		return {
			regular: scope.querySelector( block.dataset.bhcStoreRegular ),
			sale: scope.querySelector( block.dataset.bhcStoreSale ),
		};
	}

	// Writes the charged prices from the own-currency prices.
	function pushToStore( block ) {
		const code = select.value;

		if ( code === config.store ) {
			return;
		}

		const rate = currency( code ).perStore;
		const store = storeInputs( block );

		[ [ '[data-bhc-source-regular]', store.regular ], [ '[data-bhc-source-sale]', store.sale ] ].forEach( function ( pair ) {
			const source = block.querySelector( pair[ 0 ] );
			const target = pair[ 1 ];

			if ( ! source || ! target || ! rate ) {
				return;
			}

			const amount = parse( source.value );

			target.value = null === amount ? '' : format( amount / rate );
		} );
	}

	// Re-expresses the charged prices in a newly chosen currency, so switching
	// currency never changes what customers pay until a new price is typed.
	function pullFromStore( block, code ) {
		const rate = currency( code ).perStore;
		const store = storeInputs( block );

		[ [ '[data-bhc-source-regular]', store.regular ], [ '[data-bhc-source-sale]', store.sale ] ].forEach( function ( pair ) {
			const target = block.querySelector( pair[ 0 ] );
			const source = pair[ 1 ];

			if ( ! source || ! target || ! rate ) {
				return;
			}

			const amount = parse( source.value );

			target.value = null === amount ? '' : format( amount * rate );
		} );
	}

	function paint( block ) {
		const code = select.value;
		const foreign = code !== config.store;
		const store = storeInputs( block );

		block.hidden = ! foreign;

		block.querySelectorAll( '[data-bhc-symbol]' ).forEach( function ( node ) {
			node.textContent = currency( code ).symbol;
		} );

		const note = block.querySelector( '[data-bhc-rate-note]' );

		if ( note ) {
			note.textContent = foreign ? currency( code ).note : '';
		}

		[ store.regular, store.sale ].forEach( function ( input ) {
			if ( input ) {
				input.readOnly = foreign;
				input.classList.toggle( 'bhc-derived-price', foreign );
			}
		} );

		const hidden = block.querySelector( '[data-bhc-variation-currency]' );

		if ( hidden && hidden.value !== code ) {
			hidden.value = code;
			notify( hidden );
		}
	}

	function setUp( block ) {
		if ( block.dataset.bhcReady ) {
			return;
		}

		block.dataset.bhcReady = '1';

		// Inside a variation WooCommerce prints its own price fields first and
		// this block after them; lift it above, as for a simple product, so
		// the field that is typed into comes before the one it fills in.
		const variationPricing = block.closest( '.woocommerce_variation .variable_pricing' );

		if ( variationPricing ) {
			variationPricing.prepend( block );
		}

		block.addEventListener( 'input', function ( event ) {
			if ( event.target.matches( '[data-bhc-source-regular], [data-bhc-source-sale]' ) ) {
				pushToStore( block );
			}
		} );

		paint( block );
	}

	function setUpAll() {
		document.querySelectorAll( '[data-bhc-source]' ).forEach( setUp );
	}

	if ( select ) {
		const group = select.closest( '[data-bhc-currency-group]' );
		const panel = document.getElementById( 'general_product_data' );
		const pricing = document.querySelector( '#general_product_data .options_group.pricing' );
		const simpleBlock = pricing ? pricing.querySelector( '[data-bhc-source]' ) : null;

		// The currency decides what the prices below it mean, so it goes first.
		if ( group && panel ) {
			panel.prepend( group );
		}

		if ( simpleBlock && pricing ) {
			pricing.prepend( simpleBlock );
		}

		select.addEventListener( 'change', function () {
			const next = select.value;

			// Always computed from the charged price, never from the figures
			// in the old currency: switching rupees to euros must not turn
			// ₹500 into €500.
			document.querySelectorAll( '[data-bhc-source]' ).forEach( function ( block ) {
				if ( next !== config.store ) {
					pullFromStore( block, next );
				}

				paint( block );
			} );
		} );

		setUpAll();

		const variations = document.getElementById( 'variable_product_options' );

		if ( variations ) {
			new MutationObserver( setUpAll ).observe( variations, { childList: true, subtree: true } );
		}
	}

	/* Products list ------------------------------------------------------ */

	const list = document.getElementById( 'the-list' );

	if ( list ) {
		list.addEventListener( 'click', function ( event ) {
			const button = event.target.closest( '.editinline' );
			const row = button ? button.closest( 'tr' ) : null;

			if ( ! row ) {
				return;
			}

			const cell = row.querySelector( '[data-bhc-currency]' );
			const id = row.id.replace( 'post-', '' );

			// WordPress builds the quick edit row in its own click handler,
			// which has run by the next tick.
			setTimeout( function () {
				const quick = document.querySelector( '#edit-' + id + ' [data-bhc-quick-currency]' );

				if ( quick && cell ) {
					quick.value = cell.dataset.bhcCurrency;
				}
			}, 0 );
		} );
	}
}() );
