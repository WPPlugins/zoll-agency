/* Zoll.Agency für WooCommerce: Zahlen lesen und schreiben, für alle Skripte des Plugins gleich (Plugin-Prüfung 0.1.7,
 * F3 und F10, Bernd 02.12.2026: „1.000,5“ war im Browser keine Zahl und beim Speichern 1000,5; „tragen Sie 0.7 ein“).
 * - lesen: dieselbe Regel wie Zoll_Agency_Felder::zahl_lesen in PHP. Komma oder Punkt als Dezimalzeichen, Leerzeichen
 *   egal; Punkt und Komma zugleich ist ein Tausenderpunkt und wird nicht still gelesen (fehler „tausender“).
 * - text: wie number_format_i18n, mit Dezimal- und Tausenderzeichen der Sprache von WordPress (zollAgencyZahlFormat).
 * - shop: Dezimalzeichen des Shops (WooCommerce › Einstellungen › Allgemein), für Sätze über Felder von WooCommerce. */
( function () {
	'use strict';
	var d = window.zollAgencyZahlFormat || {};

	function lesen( roh, prozent ) {
		var w = String( null === roh || undefined === roh ? '' : roh ).replace( prozent ? /[\s%]+/g : /\s+/g, '' );
		if ( '' === w ) {
			return { wert: null, fehler: '' };
		}
		if ( -1 !== w.indexOf( '.' ) && -1 !== w.indexOf( ',' ) ) {
			return { wert: null, fehler: 'tausender' };
		}
		w = w.replace( /,/g, '.' );
		if ( ! /^\d*\.?\d+$/.test( w ) ) {
			return { wert: null, fehler: 'keine_zahl' };
		}
		return { wert: Number( w ), fehler: '' };
	}

	function text( wert, stellen ) {
		var f = Math.pow( 10, undefined === stellen ? 6 : stellen );
		var teile = String( Math.round( wert * f ) / f ).split( '.' );
		teile[ 0 ] = teile[ 0 ].replace( /\B(?=(\d{3})+(?!\d))/g, undefined === d.tausender ? '.' : d.tausender );
		return teile.join( d.dezimal || ',' );
	}

	window.zollAgencyZahl = {
		lesen: lesen,
		text: text,
		shop: d.shop || '.'
	};
}() );
