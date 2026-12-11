/* Zoll.Agency für WooCommerce: „Produkt bearbeiten“ aus dem Kasten an der Bestellung öffnet die Stelle, an der die
   Angabe fehlt. Anker: #zoll-agency (Reiter „Zoll“), #zoll-agency-versand (Reiter „Versand“), #zoll-agency-variante-ID
   (Reiter „Variationen“, die Variante aufgeklappt, ihre Zollfelder im Blick). */
( function ( $ ) {
	'use strict';
	var m = /^#zoll-agency(?:-(versand)|-variante-(\d+))?$/.exec( window.location.hash );
	if ( ! m ) {
		return;
	}

	function zeigen( el ) {
		if ( el && el.scrollIntoView ) {
			el.scrollIntoView( { block: 'center' } );
		}
	}

	$( window ).on( 'load', function () {
		var daten = $( '#woocommerce-product-data' );
		if ( m[ 2 ] ) {
			daten.one( 'woocommerce_variations_loaded', function () {
				var v = $( '.woocommerce_variation' ).filter( function () {
					return $( this ).find( 'input.variable_post_id' ).val() === m[ 2 ];
				} ).first();
				if ( ! v.length ) {
					return;
				}
				if ( ! v.find( '.woocommerce_variable_attributes' ).is( ':visible' ) ) {
					v.find( 'h3' ).first().trigger( 'click' );
				}
				zeigen( v.find( '.zoll-agency-variante' ).get( 0 ) || v.get( 0 ) );
			} );
			$( 'li.variations_options a' ).trigger( 'click' );
			return;
		}
		$( m[ 1 ] ? 'li.shipping_options a' : 'li.zoll_agency_options a' ).trigger( 'click' );
		zeigen( daten.get( 0 ) );
	} );
}( jQuery ) );
