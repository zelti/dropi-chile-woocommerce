/**
 * Classic checkout: fills the «Comuna» select with the chosen region's communes and hides it
 * for other countries. WooCommerce's region select (selectWoo) announces its changes through
 * jQuery, so the listeners go through jQuery too.
 *
 * @package DropiChile
 */
( function ( $, data ) {
	'use strict';

	if ( ! $ || ! data ) {
		return;
	}

	var groups = [ 'billing', 'shipping' ];

	function fill( group ) {
		var select = document.getElementById( group + '_' + data.field );
		var row = document.getElementById( group + '_' + data.field + '_field' );
		if ( ! select || ! row ) {
			return;
		}

		var country = document.getElementById( group + '_country' );
		var state = document.getElementById( group + '_state' );
		var isChile = ! country || country.value === data.country;
		var communes = ( isChile && state && data.regions[ state.value ] ) || [];
		var current = select.value;

		row.style.display = isChile ? '' : 'none';

		var options = [ new Option( data.placeholder, '' ) ];
		communes.forEach( function ( commune ) {
			options.push( new Option( commune[ 1 ], commune[ 0 ], false, commune[ 0 ] === current ) );
		} );
		select.replaceChildren.apply( select, options );
	}

	function refresh() {
		groups.forEach( fill );
	}

	$( document.body ).on(
		'change',
		'#billing_state, #shipping_state, #billing_country, #shipping_country',
		refresh
	);
	$( document.body ).on( 'country_to_state_changed', refresh );
	$( refresh );
} )( window.jQuery, window.dropiChileCommunes );
