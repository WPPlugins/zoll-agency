/* Zoll.Agency für WooCommerce: Knopf „Zoll-Angaben speichern“ im Reiter „Zoll“ und je Variante (Plugin 0.1.8 Zoll-Angaben
 * einzeln speichern, Bernd 06.12.2026: „Kannst Du nach dem Ausfüllen aller Werte einen Button einblenden, um die Attribute
 * zu speichern, ohne das komplette Produkt zu speichern?“).
 * - Sichtbar, sobald sich ein Wert gegenüber dem gespeicherten Stand geändert hat. Plugin 0.1.8 Funktionstest Staging
 *   (Bernd 06.12.2026: nur die Nummer speichern): auch, wenn für die Ausfuhranmeldung noch etwas fehlt; der Satz, was
 *   fehlt, steht dann davor. Die Regel ist die von „Am Produkt fehlt“ an der Bestellung (Zoll_Agency_Bestellung,
 *   Zoll_Agency_Felder::getraenk_fehlt): Warennummer mit mindestens 8 Ziffern, Ursprungsland, Gewicht ohne Verpackung,
 *   bei Liter auch Inhalt, bei Liter Alkohol auch Alkoholgehalt. Ein leeres Feld gilt wie beim Speichern: fremde Felder
 *   (WooCommerce, Germanized), an der Variante dazwischen das gespeicherte Produkt (Zoll_Agency_Felder::geltend).
 * - Nach dem Speichern trägt das Skript Warencode und Ursprungsland von WooCommerce im Formular nach, wie der Shop sie
 *   jetzt hat (Zoll_Agency_Felder::kern_schreiben); sonst schriebe „Aktualisieren“ danach den alten Stand zurück. Steht
 *   dort selbst gepflegt etwas anderes, zeigt der Satz darüber das mit dem Knopf „Werte von hier dort eintragen“.
 * - Gespeichert wird per AJAX nur, was in den Feldern dieser Gruppe steht (zoll_agency_zoll_speichern); Preis, Titel und
 *   alles andere im Formular bleiben ungespeichert stehen.
 * - Danach gilt der Stand als gespeichert: An der Variante verschwindet die Markierung von WooCommerce „muss gespeichert
 *   werden“, wenn sonst nichts an ihr geändert ist.
 * Ohne jQuery; Varianten kommen per AJAX, deshalb Ereignisse am Dokument. */
( function () {
	'use strict';
	var d = window.zollAgencySpeichern;
	var z = window.zollAgencyZahl;
	if ( ! d || ! z ) {
		return;
	}
	var NAMEN = [ 'warennummer', 'ursprung', 'eigenmasse', 'inhalt', 'alkohol' ];

	function daten( g ) {
		if ( ! g.zaDaten ) {
			try {
				g.zaDaten = JSON.parse( g.getAttribute( 'data-zoll-agency-speichern' ) || '{}' );
			} catch ( e ) {
				g.zaDaten = {};
			}
		}
		return g.zaDaten;
	}

	function feld( g, name ) {
		return document.querySelector( '[name="' + daten( g ).praefix + '[' + name + ']"]' );
	}

	function teil( g, klasse ) {
		return g.querySelector( '.zoll-agency-speichern-' + klasse );
	}

	// Ein Wert, wie ihn das Speichern liest (Zoll_Agency_Felder::speichern); was keine gültige Zahl ist, bleibt als
	// Eingabe stehen („?…“): Es gilt als ausgefüllt und geändert, und das Speichern sagt, was daran nicht stimmt
	function wert( g, name ) {
		var f = feld( g, name );
		var roh = f ? String( f.value || '' ).trim() : '';
		if ( 'warennummer' === name ) {
			return roh.replace( /\D+/g, '' ).substr( 0, 11 );
		}
		if ( 'ursprung' === name ) {
			return roh.toUpperCase();
		}
		var l = z.lesen( roh, 'alkohol' === name );
		if ( null === l.wert ) {
			return l.fehler ? '?' + roh : '';
		}
		if ( 'alkohol' === name ? l.wert > 100 : l.wert <= 0 ) {
			return '?' + roh;
		}
		return String( l.wert );
	}

	function gespeichert( g, name ) {
		var w = String( ( daten( g ).gespeichert || {} )[ name ] || '' );
		return '' === w || 'warennummer' === name || 'ursprung' === name ? w : String( Number( w ) );
	}

	function geaendert( g ) {
		return NAMEN.some( function ( n ) {
			return wert( g, n ) !== gespeichert( g, n );
		} );
	}

	function produktGruppe() {
		return document.querySelector( '#zoll_agency_produkt .zoll-agency-speichern' );
	}

	// Was nach dem Speichern gilt: das Feld, sonst wie Zoll_Agency_Felder::geltend
	function gilt( g, name ) {
		var dd = daten( g );
		var w = wert( g, name );
		if ( w ) {
			return w;
		}
		if ( dd.vorher && dd.vorher[ name ] ) {
			return dd.vorher[ name ];
		}
		var eltern = dd.variante ? produktGruppe() : null;
		if ( eltern && gespeichert( eltern, name ) ) {
			return gespeichert( eltern, name );
		}
		return ( dd.nachher && dd.nachher[ name ] ) || '';
	}

	function einheit( g, nummer ) {
		var bekannt = window.zollAgencyEinheiten || {};
		if ( bekannt.hasOwnProperty( nummer ) ) {
			return bekannt[ nummer ];
		}
		return nummer === daten( g ).nummer ? daten( g ).einheit : '';
	}

	function fehlt( g ) {
		var aus = [];
		var nummer = gilt( g, 'warennummer' );
		if ( ! nummer ) {
			aus.push( d.namen.warennummer );
		} else if ( nummer.length < 8 ) {
			aus.push( d.kurz );
		}
		[ 'ursprung', 'eigenmasse' ].forEach( function ( n ) {
			if ( ! gilt( g, n ) ) {
				aus.push( d.namen[ n ] );
			}
		} );
		var e = nummer.length >= 8 ? einheit( g, nummer.substr( 0, 8 ) ) : '';
		if ( ( e === d.liter || e === d.alkohol ) && ! gilt( g, 'inhalt' ) ) {
			aus.push( d.namen.inhalt );
		}
		if ( e === d.alkohol && ! gilt( g, 'alkohol' ) ) {
			aus.push( d.namen.alkohol );
		}
		return aus;
	}

	function melden( g, text, art ) {
		var m = teil( g, 'meldung' );
		m.textContent = text || '';
		m.className = 'zoll-agency-speichern-meldung' + ( art ? ' zoll-agency-speichern-' + art : '' );
		m.style.color = 'fehler' === art ? '#b32d2e' : ( 'ok' === art ? '#008a20' : '' );
		m.style.fontWeight = 'ok' === art ? '600' : '';
	}

	function zeigen( g ) {
		if ( g.dataset.zaLaeuft ) {
			return;
		}
		var satz = teil( g, 'fehlt' );
		var knopf = teil( g, 'knopf' );
		var liste = fehlt( g );
		var anders = geaendert( g );
		var teile = [];
		if ( liste.length ) {
			teile.push( d.fehlt.replace( '%s', liste.join( ', ' ) ) );
		}
		if ( anders && daten( g ).neu ) {
			teile.push( d.neu );
		}
		// Plugin 0.1.8 Funktionstest Staging: der Satz bleibt neben dem Knopf stehen
		satz.textContent = teile.join( ' ' );
		satz.style.marginRight = teile.length ? '8px' : '';
		// „hidden“ allein reicht nicht: .button von WordPress setzt display
		knopf.hidden = ! anders || !! daten( g ).neu;
		knopf.style.display = knopf.hidden ? 'none' : '';
	}

	function alle() {
		document.querySelectorAll( '.zoll-agency-speichern[data-zoll-agency-speichern]' ).forEach( zeigen );
	}

	// der Satz zum Nachweis unter der Warennummer („Übernommen am …“, „Selbst eingetragen am …“)
	function nachweis( g, satz ) {
		var f = feld( g, 'warennummer' );
		var ort = f ? f.closest( 'p, .form-row' ) : null;
		if ( ! ort ) {
			return;
		}
		var s = ort.querySelector( '.zoll-agency-nachweis' );
		if ( ! satz ) {
			if ( s ) {
				s.remove();
			}
			return;
		}
		if ( ! s ) {
			var beschreibung = ort.querySelector( '.description' );
			if ( ! beschreibung ) {
				beschreibung = document.createElement( 'span' );
				beschreibung.className = 'description';
				ort.appendChild( beschreibung );
			}
			beschreibung.appendChild( document.createTextNode( ' ' ) );
			s = document.createElement( 'span' );
			s.className = 'zoll-agency-nachweis';
			beschreibung.appendChild( s );
		}
		s.textContent = satz;
	}

	// WooCommerce markiert eine Variante bei jeder Eingabe als „muss gespeichert werden“; nach dem Speichern hier bleibt die
	// Markierung nur, wenn an der Variante auch etwas anderes geändert ist (Preis, Bestand …)
	function varianteGespeichert( g ) {
		var v = g.closest( '.woocommerce_variation' );
		if ( ! v || v.dataset.zaAndere ) {
			return;
		}
		v.classList.remove( 'variation-needs-update' );
		if ( ! document.querySelector( '#variable_product_options .variation-needs-update' ) ) {
			document.querySelectorAll( 'button.cancel-variation-changes, button.save-variation-changes' ).forEach( function ( b ) {
				b.disabled = true;
			} );
		}
	}

	// Die Felder Warencode und Ursprungsland von WooCommerce im Formular (Reiter „Versand“ bzw. an der Variante)
	function kernFeld( g, name ) {
		var m = /\[(\d+)\]$/.exec( daten( g ).praefix || '' );
		var feld = 'warennummer' === name ? 'customs_commodity_code' : 'customs_country_of_origin';
		return document.getElementById( m ? 'variable_' + feld + m[ 1 ] : '_' + feld );
	}

	function kernElement( g ) {
		var praefix = daten( g ).praefix;
		var aus = null;
		document.querySelectorAll( '.zoll-agency-kern[data-zoll-agency-kern]' ).forEach( function ( e ) {
			try {
				if ( JSON.parse( e.getAttribute( 'data-zoll-agency-kern' ) ).praefix === praefix ) {
					aus = e;
				}
			} catch ( x ) {}
		} );
		return aus;
	}

	// nach dem Speichern: die Zollfelder von WooCommerce im Formular wie gespeichert, der Satz über Abweichungen
	function kernZeigen( g, kern, satz ) {
		if ( kern ) {
			[ 'warennummer', 'ursprung' ].forEach( function ( n ) {
				var f = kernFeld( g, n );
				if ( f && 'string' === typeof kern[ n ] && '' !== kern[ n ] ) {
					f.value = kern[ n ];
				}
			} );
		}
		var e = kernElement( g );
		if ( e && 'string' === typeof satz ) {
			e.querySelector( '.zoll-agency-kern-satz' ).textContent = satz;
			e.hidden = '' === satz;
			e.style.display = e.hidden ? 'none' : '';
		}
	}

	function kernUebernehmen( e ) {
		var g = null;
		var praefix = JSON.parse( e.getAttribute( 'data-zoll-agency-kern' ) || '{}' ).praefix;
		document.querySelectorAll( '.zoll-agency-speichern[data-zoll-agency-speichern]' ).forEach( function ( x ) {
			if ( daten( x ).praefix === praefix ) {
				g = x;
			}
		} );
		var knopf = e.querySelector( '.zoll-agency-kern-knopf' );
		var meldung = e.querySelector( '.zoll-agency-kern-meldung' );
		var form = new FormData();
		form.append( 'action', d.kernAktion );
		form.append( 'nonce', d.kernNonce );
		form.append( 'produkt', String( JSON.parse( e.getAttribute( 'data-zoll-agency-kern' ) || '{}' ).id || '' ) );
		knopf.disabled = true;
		meldung.textContent = d.laeuft;
		fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: form } )
			.then( function ( r ) {
				return r.json().catch( function () {
					return null;
				} );
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success || ! j.data ) {
					meldung.textContent = ( j && j.data && j.data.text ) || d.fehler;
					return;
				}
				meldung.textContent = '';
				if ( g ) {
					kernZeigen( g, j.data.kern, j.data.kern_satz );
				}
				if ( g && j.data.text ) {
					melden( g, j.data.text, 'ok' );
				}
			} )
			.catch( function () {
				meldung.textContent = d.verbindung;
			} )
			.finally( function () {
				knopf.disabled = false;
			} );
	}

	function speichern( g ) {
		var dd = daten( g );
		var knopf = teil( g, 'knopf' );
		var form = new FormData();
		form.append( 'action', d.aktion );
		form.append( 'nonce', d.nonce );
		form.append( 'produkt', String( dd.id ) );
		NAMEN.concat( [ 'eigenmasse_geschaetzt', 'uebernommen' ] ).forEach( function ( n ) {
			var f = feld( g, n );
			if ( f || 'uebernommen' !== n ) {
				form.append( 'felder[' + n + ']', f ? f.value : '' );
			}
		} );
		g.dataset.zaLaeuft = '1';
		knopf.disabled = true;
		melden( g, d.laeuft, '' );
		fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: form } )
			.then( function ( r ) {
				return r.json().catch( function () {
					return null;
				} );
			} )
			.then( function ( j ) {
				if ( ! j || ! j.success || ! j.data ) {
					melden( g, ( j && j.data && j.data.text ) || d.fehler, 'fehler' );
					return;
				}
				dd.gespeichert = j.data.gespeichert || dd.gespeichert;
				nachweis( g, j.data.satz );
				kernZeigen( g, j.data.kern, j.data.kern_satz );
				// „Übernehmen“ ist mit diesem Speichern erledigt; „Aktualisieren“ danach legt keinen zweiten Nachweis an
				var uebernommen = feld( g, 'uebernommen' );
				if ( uebernommen ) {
					uebernommen.value = '';
				}
				if ( j.data.meldungen && j.data.meldungen.length ) {
					melden( g, j.data.meldungen.join( ' ' ), 'fehler' );
				} else {
					melden( g, j.data.text, 'ok' );
				}
				if ( ! geaendert( g ) ) {
					varianteGespeichert( g );
				}
			} )
			.catch( function () {
				melden( g, d.verbindung, 'fehler' );
			} )
			.finally( function () {
				delete g.dataset.zaLaeuft;
				knopf.disabled = false;
				// die Varianten erben vom Produkt: auch ihr Satz kann sich ändern
				alle();
			} );
	}

	document.addEventListener( 'click', function ( e ) {
		var knopf = e.target && e.target.closest ? e.target.closest( '.zoll-agency-speichern-knopf' ) : null;
		if ( knopf ) {
			e.preventDefault();
			speichern( knopf.closest( '.zoll-agency-speichern' ) );
		}
		var kern = e.target && e.target.closest ? e.target.closest( '.zoll-agency-kern-knopf' ) : null;
		if ( kern ) {
			e.preventDefault();
			kernUebernehmen( kern.closest( '.zoll-agency-kern' ) );
		}
	} );

	function geaendertAm( e ) {
		var t = e.target;
		var n = t && t.name ? t.name : '';
		var v = t && t.closest ? t.closest( '.woocommerce_variation' ) : null;
		if ( v && n && ! /^zoll_agency_var\[/.test( n ) && e.isTrusted ) {
			v.dataset.zaAndere = '1';
		}
		if ( ! /^zoll_agency(_var\[\d+\])?\[/.test( n ) ) {
			return;
		}
		// eine neue Eingabe: die Meldung vom letzten Speichern gilt nicht mehr
		document.querySelectorAll( '.zoll-agency-speichern[data-zoll-agency-speichern]' ).forEach( function ( g ) {
			if ( 0 === n.indexOf( daten( g ).praefix + '[' ) && ! g.dataset.zaLaeuft ) {
				melden( g, '', '' );
			}
		} );
		alle();
	}
	document.addEventListener( 'input', geaendertAm );
	document.addEventListener( 'change', geaendertAm );
	// getraenk.js meldet, wenn zoll.agency die Maßeinheit einer Warennummer genannt hat
	document.addEventListener( 'zoll_agency_einheiten', alle );
	document.addEventListener( 'woocommerce_variations_loaded', alle );
	if ( window.jQuery ) {
		window.jQuery( document ).on( 'woocommerce_variations_loaded', alle );
	}
	alle();
}() );
