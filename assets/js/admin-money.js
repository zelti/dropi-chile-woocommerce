/**
 * Money fields of the admin (Admin::money_input): thousands separators while typing.
 * The server keeps only the digits (Settings::amount), so this is only for reading.
 */
( function () {
	'use strict';

	function format( input ) {
		const separator = input.dataset.separator || '.';
		const digits = input.value.replace( /\D/g, '' ).replace( /^0+(?=\d)/, '' );
		const fromEnd = input.value.length - ( input.selectionEnd ?? input.value.length );
		input.value = digits.replace( /\B(?=(\d{3})+(?!\d))/g, separator );
		const caret = Math.max( 0, input.value.length - fromEnd );
		if ( document.activeElement === input ) {
			input.setSelectionRange( caret, caret );
		}
	}

	document.querySelectorAll( '.dropi-chile-money__input' ).forEach( function ( input ) {
		input.addEventListener( 'input', function () {
			format( input );
		} );
	} );
}() );
