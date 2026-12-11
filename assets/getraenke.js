/* Zoll.Agency für WooCommerce: WooCommerce › Getränkeangaben (Plugin-Pflege, Bernd 01.12.2026). Das Häkchen im Kopf
 * wählt alle Zeilen dieser Seite; ohne jQuery. */
( function () {
	'use strict';
	var alle = document.getElementById( 'zoll-agency-getraenke-alle' );
	if ( ! alle ) {
		return;
	}
	alle.addEventListener( 'change', function () {
		document.querySelectorAll( '#zoll-agency-getraenke-tabelle input[name="ids[]"]' ).forEach( function ( c ) {
			c.checked = alle.checked;
		} );
	} );
}() );
