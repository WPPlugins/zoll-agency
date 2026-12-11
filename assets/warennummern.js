/* Zoll.Agency für WooCommerce: WooCommerce › Warennummern (Warennummern für viele Produkte mit Bestätigung, Bernd
 * 05.12.2026). „Vorschläge holen für diese Seite“ sucht je Zeile, ein Produkt je Aufruf, so viele zugleich, wie die
 * Einstellung „Suchen zugleich in der Liste“ sagt (1 bis 3, Vorgabe 1; Plugin 0.1.8 zweiter Staging-Test, Bernd
 * 06.12.2026: drei zugleich hielten beide PHP-Prozesse des Staging, der Shop wurde für Kunden langsam), mit Fortschritt;
 * an der Grenze der Suchen mit KI oder bei einer Störung hält der Lauf an und die übrigen Zeilen bleiben „noch nicht
 * gesucht“. Das Häkchen einer Zeile setzt erst ein Klick auf eine ihrer Nummern; vorbelegt ist nichts (Plugin 0.1.8
 * Staging-Befunde, Bernd 06.12.2026: ein vorbelegtes Häkchen wirkt wie geprüft). Ohne jQuery. */
( function () {
	'use strict';
	var d = window.zollAgencyWarennummern;
	var tabelle = document.getElementById( 'zoll-agency-warennummern-tabelle' );
	var lauf = document.getElementById( 'zoll-agency-warennummern-lauf' );
	if ( ! d || ! tabelle || ! lauf ) {
		return;
	}
	var knoepfe = document.querySelectorAll( '.zoll-agency-warennummern-holen' );
	var WIEDERHOLEN = 3; // so oft je Zeile, wenn zoll.agency „kurz warten“ sagt
	// Suchen zugleich (Zoll_Agency_Einstellungen::zugleich, 1 bis 3): jede hält einen PHP-Prozess des Shops, solange sie
	// auf zoll.agency wartet. zoll.agency erlaubt ohne Abo 30 Aufrufe je Minute und Shop (mit Abo 120); drei Suchen zu je
	// etwa 4,5 s sind rund 40 je Minute, ein „kurz warten“ (429) hält deshalb alle an (``pause``)
	var GLEICHZEITIG = Math.max( 1, Math.min( 3, parseInt( d.zugleich, 10 ) || 1 ) );
	var pauseBis = 0;

	// wartet, bis eine gemeinsame Pause nach „kurz warten“ vorbei ist
	function pause() {
		var rest = pauseBis - Date.now();
		return rest > 0 ? new Promise( function ( weiter ) {
			window.setTimeout( weiter, rest );
		} ) : Promise.resolve();
	}

	function element( name, text, klasse ) {
		var e = document.createElement( name );
		if ( text ) {
			e.textContent = text;
		}
		if ( klasse ) {
			e.className = klasse;
		}
		return e;
	}

	function zeigen( text, art, link, linkText ) {
		lauf.textContent = '';
		var box = element( 'div', '', 'notice inline notice-' + ( art || 'info' ) );
		var p = element( 'p', text + ( link ? ' ' : '' ) );
		if ( link && /^https?:\/\//.test( link ) ) {
			var a = element( 'a', linkText || link );
			a.href = link;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			p.appendChild( a );
		}
		box.appendChild( p );
		lauf.appendChild( box );
		return box;
	}

	function haken( zeile ) {
		return zeile.querySelector( 'input.zoll-agency-warennummern-haken' );
	}

	function textfeld( zeile ) {
		return zeile.querySelector( 'textarea[name^="suchtext"]' );
	}

	// noch zu suchen: nie gesucht, oder der Suchtext ist seit der Suche geändert
	function offen() {
		return Array.prototype.filter.call( tabelle.querySelectorAll( 'tbody tr[data-produkt]' ), function ( z ) {
			var feld = textfeld( z );
			return feld && ( z.dataset.offen || feld.value.trim() !== z.dataset.suchtext );
		} );
	}

	function sperren( an ) {
		knoepfe.forEach( function ( k ) {
			k.disabled = an;
		} );
		document.querySelectorAll( '#zoll-agency-warennummern-formular button[type="submit"]' ).forEach( function ( k ) {
			k.disabled = an;
		} );
	}

	function holen( zeile, versuch ) {
		var daten = new FormData();
		daten.append( 'action', d.aktion );
		daten.append( 'nonce', d.nonce );
		daten.append( 'produkt', zeile.dataset.produkt );
		daten.append( 'suchtext', textfeld( zeile ).value );
		return pause().then( function () {
			return fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: daten } );
		} )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( a ) {
				if ( ! a || ! a.success || ! a.data ) {
					return { halt: true, text: ( a && a.data && a.data.text ) || d.stoerung };
				}
				if ( a.data.warten && versuch < WIEDERHOLEN ) {
					zeigen( d.warten.replace( '%d', a.data.warten ), 'info' );
					pauseBis = Math.max( pauseBis, Date.now() + a.data.warten * 1000 );
					return holen( zeile, versuch + 1 );
				}
				// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): oben, wie viele Suchen mit KI noch bleiben; an der
				// Grenze steht die Meldung im Lauf, die Zeile dann nicht
				if ( window.zollAgencyKiZeigen && undefined !== a.data.ki ) {
					window.zollAgencyKiZeigen( a.data.grenze ? null : a.data.ki );
				}
				if ( a.data.grenze ) {
					return { halt: true, grenze: a.data.grenze };
				}
				if ( a.data.stoerung || a.data.warten ) {
					return { halt: true, text: d.stoerung + ( a.data.text ? ' (' + a.data.text + ')' : '' ) };
				}
				// das HTML der Zelle kommt escaped vom Server (Zoll_Agency_Warennummern::vorschlag_html)
				zeile.querySelector( '.zoll-agency-warennummern-vorschlag' ).innerHTML = a.data.html;
				delete zeile.dataset.offen;
				vorher.delete( zeile );
				if ( 'string' === typeof a.data.suchtext ) {
					zeile.dataset.suchtext = a.data.suchtext;
					textfeld( zeile ).value = a.data.suchtext;
				}
				var h = haken( zeile );
				if ( h ) {
					h.disabled = ! a.data.nummern;
					h.checked = false;
				}
				return {};
			} )
			.catch( function () {
				return { halt: true, text: d.stoerung };
			} );
	}

	function starten() {
		var zeilen = offen();
		if ( ! zeilen.length ) {
			zeigen( d.nichts, 'info' );
			return;
		}
		sperren( true );
		pauseBis = 0;
		var naechste = 0;
		var fertig = 0;
		var laufend = 0;
		var halt = null; // die erste Grenze oder Störung: keine neue Suche mehr, die laufenden enden noch
		function fortschritt() {
			if ( ! halt ) {
				zeigen( d.fortschritt.replace( '%1$d', fertig ).replace( '%2$d', zeilen.length ), 'info' );
			}
		}
		function ende() {
			sperren( false );
			if ( ! halt ) {
				zeigen( d.fertig, 'success' );
			} else if ( halt.grenze ) {
				zeigen( halt.grenze.text, 'warning', halt.grenze.link, halt.grenze.link_text ).id = 'zoll-agency-warennummern-grenze';
			} else {
				zeigen( halt.text, 'warning' ).id = 'zoll-agency-warennummern-stoerung';
			}
		}
		function arbeiter() {
			if ( halt || naechste >= zeilen.length ) {
				laufend -= 1;
				if ( ! laufend ) {
					ende();
				}
				return;
			}
			var zeile = zeilen[ naechste ];
			naechste += 1;
			var zelle = zeile.querySelector( '.zoll-agency-warennummern-vorschlag' );
			zelle.textContent = '';
			zelle.appendChild( element( 'span', d.sucht, 'description' ) );
			holen( zeile, 0 ).then( function ( e ) {
				if ( e.halt ) {
					// die Zeile, bei der der Lauf anhält, bleibt wie die übrigen „noch nicht gesucht“
					zelle.textContent = '';
					zelle.appendChild( element( 'span', d.offen, 'description zoll-agency-warennummern-offen' ) );
					halt = halt || e;
				} else {
					fertig += 1;
					fortschritt();
				}
				arbeiter();
			} );
		}
		fortschritt();
		laufend = Math.min( GLEICHZEITIG, zeilen.length );
		for ( var k = 0; k < laufend; k++ ) {
			arbeiter();
		}
	}

	knoepfe.forEach( function ( k ) {
		k.addEventListener( 'click', starten );
	} );

	// ein Klick auf eine Nummer setzt das Häkchen der Zeile
	tabelle.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( 'radio' === t.type && /^wahl\[/.test( t.name ) ) {
			var h = haken( t.closest( 'tr' ) );
			if ( h ) {
				h.disabled = false;
				h.checked = true;
			}
		}
	} );

	// geänderter Suchtext: der gemerkte Vorschlag gilt nicht mehr (der Server prüft es beim Übernehmen noch einmal). Plugin
	// 0.1.8 Staging-Befunde (Bernd 06.12.2026): Steht wieder der Text der Suche da, kommen Vorschlag, Auswahl und Häkchen
	// zurück (vorher blieb die Zeile als geändert markiert, ``dataset.offen``, und wurde neu gesucht)
	var vorher = new WeakMap(); // Zeile → Inhalt der Zelle „Vorschlag“ und Häkchen vor der Änderung
	tabelle.addEventListener( 'input', function ( e ) {
		var t = e.target;
		if ( 'TEXTAREA' !== t.tagName ) {
			return;
		}
		var zeile = t.closest( 'tr' );
		if ( zeile.dataset.offen ) {
			return; // noch nie gesucht: nichts zu verwerfen
		}
		var h = haken( zeile );
		var zelle = zeile.querySelector( '.zoll-agency-warennummern-vorschlag' );
		var alt = vorher.get( zeile );
		if ( t.value.trim() === zeile.dataset.suchtext ) {
			if ( alt ) {
				zelle.textContent = '';
				alt.knoten.forEach( function ( k ) {
					zelle.appendChild( k );
				} );
				if ( h ) {
					h.disabled = alt.gesperrt;
					h.checked = alt.markiert;
				}
				vorher.delete( zeile );
			}
			return;
		}
		if ( alt ) {
			return; // schon als geändert gezeigt
		}
		vorher.set( zeile, { knoten: Array.prototype.slice.call( zelle.childNodes ), gesperrt: h ? h.disabled : true, markiert: h ? h.checked : false } );
		if ( h ) {
			h.checked = false;
			h.disabled = true;
		}
		zelle.textContent = '';
		zelle.appendChild( element( 'span', d.geaendert, 'description zoll-agency-warennummern-geaendert' ) );
	} );
}() );
