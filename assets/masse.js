/* Zoll.Agency für WooCommerce: Eigenmasse gleich bei der Eingabe gegen das Gewicht im Reiter Versand prüfen
 * (Bernd 01.12.2026, Yamazaki: Eigenmasse 1,3 kg, Gewicht 1,26 kg). Nur ein Hinweis, das Speichern bleibt möglich.
 * Gewicht in der Einheit des Shops (zollAgencyMasse.faktor rechnet in kg um); leere Felder der Variante gelten wie das
 * Produkt. Ohne jQuery; Varianten kommen per AJAX, deshalb Ereignisse am Dokument. */
( function () {
	'use strict';
	var d = window.zollAgencyMasse;
	var z = window.zollAgencyZahl;
	if ( ! d || ! z ) {
		return;
	}

	// Plugin-Prüfung 0.1.7 (F10): dieselbe Regel wie beim Speichern (assets/zahl.js)
	function zahl( feld ) {
		return feld ? z.lesen( feld.value ).wert : null;
	}

	function kg( wert ) {
		return z.text( wert, 3 ) + ' kg';
	}

	// Plugin-Prüfung 0.1.7 (F10): Punkt und Komma zugleich nicht still lesen
	function tausender( feld ) {
		var id = feld.id + '-za-tausender';
		var alt = document.getElementById( id );
		if ( 'tausender' !== z.lesen( feld.value ).fehler ) {
			if ( alt ) {
				alt.remove();
			}
			return;
		}
		if ( ! alt ) {
			alt = document.createElement( 'p' );
			alt.id = id;
			alt.className = 'zoll-agency-tausender';
			alt.style.color = '#b32d2e';
			alt.setAttribute( 'role', 'alert' );
			( feld.closest( 'p, .form-row' ) || feld ).insertAdjacentElement( 'afterend', alt );
		}
		alt.textContent = d.tausender.replace( '%s', String( feld.value ).trim().replace( /\./g, '' ) );
	}

	// Plugin-Prüfung 0.1.7 (F9, Bernd 02.12.2026): Das Gewicht im Reiter Versand ist ein Feld von WooCommerce. Es kennt nur das
	// Dezimalzeichen des Shops und lässt das andere weg: In einem Shop mit Punkt wird „0,75“ zu 75 („075“). Sofort ein Satz.
	function dezimal( feld ) {
		if ( ! feld ) {
			return;
		}
		var id = ( feld.id || feld.name.replace( /\W+/g, '-' ) ) + '-za-dezimal';
		var alt = document.getElementById( id );
		var w = String( feld.value || '' ).trim();
		var anders = '.' === z.shop ? ',' : '.';
		var text = '';
		if ( -1 !== w.indexOf( anders ) && -1 === w.indexOf( z.shop ) && /^[\d.,]+$/.test( w ) ) {
			text = ( '.' === z.shop ? d.punkt : d.komma ).replace( '%1$s', w )
				.replace( '%2$s', w.replace( /\D/g, '' ).replace( /^0+(?=\d)/, '' ) )
				.replace( '%3$s', w.split( anders ).join( z.shop ) );
		}
		if ( ! text ) {
			if ( alt ) {
				alt.remove();
			}
			return;
		}
		if ( ! alt ) {
			alt = document.createElement( 'p' );
			alt.id = id;
			// zoll-agency-shop-zahl: hier steht die Zahl absichtlich mit dem Zeichen des Shops (pruefen.py, F3)
			alt.className = 'zoll-agency-dezimal zoll-agency-shop-zahl';
			alt.style.color = '#b32d2e';
			alt.setAttribute( 'role', 'alert' );
			( feld.closest( 'p, .form-row' ) || feld ).insertAdjacentElement( 'afterend', alt );
		}
		alt.textContent = text;
	}

	function hinweis( nach, eigen, roh ) {
		var id = nach.id + '-za-masse';
		var alt = document.getElementById( id );
		// F9: mindestens das Zehnfache und über 2 kg ist meist ein fehlendes Komma oder ein fehlender Punkt
		var vielfach = null !== eigen && null !== roh && eigen > 0 && roh > 2 && roh >= 10 * eigen;
		if ( null === eigen || null === roh || ( eigen <= roh && ! vielfach ) ) {
			if ( alt ) {
				alt.remove();
			}
			return;
		}
		if ( ! alt ) {
			alt = document.createElement( 'p' );
			alt.id = id;
			alt.className = 'zoll-agency-masse-hinweis';
			alt.style.color = '#b32d2e';
			alt.setAttribute( 'role', 'alert' );
			var ort = nach.closest( 'p, .form-row' ) || nach;
			ort.insertAdjacentElement( 'afterend', alt );
		}
		alt.textContent = ( vielfach ? d.vielfach.replace( '%1$s', kg( roh ) ).replace( '%2$s', kg( eigen ) )
			: d.text.replace( '%1$s', kg( eigen ) ).replace( '%2$s', kg( roh ) ) ) + ' ';
		// Sprache der Oberfläche (Bernd 02.12.2026): die Zollbegriffe im Info-Knopf (assets/info.js)
		if ( d.info ) {
			var k = document.createElement( 'span' );
			k.className = 'zoll-agency-info';
			k.textContent = 'i';
			k.setAttribute( 'data-tip', d.info );
			alt.appendChild( k );
		}
	}

	function produkt() {
		dezimal( document.getElementById( '_weight' ) );
		document.querySelectorAll( 'input[name^="variable_weight["]' ).forEach( dezimal );
		var eigen = document.getElementById( '_za_eigenmasse' );
		if ( eigen ) {
			tausender( eigen );
			var roh = zahl( document.getElementById( '_weight' ) );
			hinweis( eigen, zahl( eigen ), null === roh ? null : roh * d.faktor );
		}
		document.querySelectorAll( 'input[name^="zoll_agency_var["][name$="[eigenmasse]"]' ).forEach( variante );
	}

	function variante( feld ) {
		var m = /^zoll_agency_var\[(\d+)\]/.exec( feld.name );
		if ( ! m ) {
			return;
		}
		tausender( feld );
		var eigen = zahl( feld );
		if ( null === eigen ) {
			eigen = zahl( document.getElementById( '_za_eigenmasse' ) );
		}
		var roh = zahl( document.querySelector( 'input[name="variable_weight[' + m[ 1 ] + ']"]' ) );
		if ( null === roh ) {
			roh = zahl( document.getElementById( '_weight' ) );
		}
		hinweis( feld, eigen, null === roh ? null : roh * d.faktor );
	}

	document.addEventListener( 'input', function ( e ) {
		var n = e.target && e.target.name ? e.target.name : '';
		var id = e.target && e.target.id ? e.target.id : '';
		if ( '_za_eigenmasse' === id || '_weight' === id || /^zoll_agency_var\[|^variable_weight\[/.test( n ) ) {
			produkt();
		}
	} );
	document.addEventListener( 'woocommerce_variations_loaded', produkt );
	if ( window.jQuery ) {
		window.jQuery( document ).on( 'woocommerce_variations_loaded', produkt );
	}
	produkt();
}() );
