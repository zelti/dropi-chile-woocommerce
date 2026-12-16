/**
 * Shipping calculator on the product page (Shipping_Calculator). No dependencies.
 * Remembers the commune in localStorage and calculates on its own the next time.
 */
( () => {
	const config = window.dropiChileCalc;
	if ( ! config ) {
		return;
	}
	const KEY = 'dropiChileCommune';

	const remembered = () => {
		try {
			return JSON.parse( window.localStorage.getItem( KEY ) || 'null' );
		} catch {
			return null;
		}
	};
	const remember = ( region, cut ) => {
		try {
			window.localStorage.setItem( KEY, JSON.stringify( { region, cut } ) );
		} catch {
			// Private mode: nothing to keep.
		}
	};

	const variationId = () => {
		const field = document.querySelector( 'form.cart [name="variation_id"], .wp-block-woocommerce-add-to-cart-with-options [name="variation_id"]' );
		return field && field.value ? field.value : '0';
	};
	const quantity = () => {
		const field = document.querySelector( '.wp-block-woocommerce-add-to-cart-with-options input[name="quantity"], form.cart input[name="quantity"]' );
		const value = field ? parseInt( field.value, 10 ) : 1;
		return value > 0 ? Math.min( value, 50 ) : 1;
	};

	const setup = ( box ) => {
		const region = box.querySelector( '.dropi-chile-calc__region' );
		const commune = box.querySelector( '.dropi-chile-calc__commune' );
		const button = box.querySelector( '.dropi-chile-calc__button' );
		const result = box.querySelector( '.dropi-chile-calc__result' );

		const fill = ( code ) => {
			commune.replaceChildren( new Option( config.texts.pick, '' ) );
			( config.communes[ code ] || [] ).forEach( ( [ cut, name ] ) => commune.add( new Option( name, cut ) ) );
			commune.disabled = ! code;
			button.disabled = true;
		};

		const calculate = async () => {
			if ( ! commune.value ) {
				return;
			}
			remember( region.value, commune.value );
			result.textContent = config.texts.loading;
			button.disabled = true;
			const url = new URL( config.url );
			url.searchParams.set( 'product', box.dataset.product );
			url.searchParams.set( 'variation', variationId() );
			url.searchParams.set( 'cut', commune.value );
			url.searchParams.set( 'qty', String( quantity() ) );
			try {
				const response = await fetch( url, { headers: { Accept: 'application/json' } } );
				const data = await response.json();
				result.textContent = response.ok && data.text ? data.text : config.texts.error;
			} catch {
				result.textContent = config.texts.error;
			}
			button.disabled = false;
		};

		region.addEventListener( 'change', () => {
			fill( region.value );
			result.textContent = '';
		} );
		commune.addEventListener( 'change', () => {
			button.disabled = ! commune.value;
			result.textContent = '';
		} );
		button.addEventListener( 'click', calculate );

		const saved = remembered();
		if ( saved && config.communes[ saved.region ] ) {
			region.value = saved.region;
			fill( saved.region );
			commune.value = saved.cut;
			if ( commune.value ) {
				button.disabled = false;
				calculate();
			}
		}
	};

	document.querySelectorAll( '.dropi-chile-calc' ).forEach( setup );
} )();
