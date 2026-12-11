/* Zoll.Agency für WooCommerce: Warennummernsuche im Reiter „Zoll“ am Produkt. Ohne jQuery, ohne Fremdbibliotheken.
 * Alles bleibt im Produkt (Bernd 01.12.2026): Treffer mit „Übernehmen“, keine Links nach außen; seit Suche 0.1.8
 * Alternativen (Bernd 03.12.2026) die übliche Nummer zuerst, darunter die anderen Möglichkeiten mit Satz und Knopf.
 * Die Antwort kommt als Daten (ergebnis) und wird nur als Text gesetzt (textContent), nie als HTML. */
( function () {
	'use strict';
	var d = window.zollAgencyProdukt;
	var knopf = document.getElementById( 'zoll-agency-suchen' );
	var feld = document.getElementById( 'zoll-agency-suchtext' );
	var ziel = document.getElementById( 'zoll-agency-treffer' );
	if ( ! d || ! knopf || ! feld || ! ziel ) {
		return;
	}

	// Info-Knopf „i“ hinter einem Satz (Sprache der Oberfläche, Bernd 02.12.2026); assets/info.js richtet ihn ein
	function mitInfo( e, text ) {
		if ( text ) {
			var k = element( 'span', 'i', 'zoll-agency-info' );
			k.setAttribute( 'aria-label', d.info );
			k.setAttribute( 'data-tip', text );
			e.appendChild( document.createTextNode( ' ' ) );
			e.appendChild( k );
		}
		return e;
	}

	// Plugin-Prüfung 0.1.7 (F8, Foto 07): Kurztexte des Zolltarifs beginnen oft klein („alkoholhaltige Getränke …“); im
	// Plugin mit großem Anfangsbuchstaben (auch nach Gedankenstrichen „– – andere“)
	function gross( text ) {
		return String( text || '' ).replace( /^([\s\u2013\u2014-]*)(\S)/, function ( alles, vorne, erster ) {
			return vorne + erster.toUpperCase();
		} );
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

	function schaltflaeche( text, klasse, daten ) {
		var b = element( 'button', text, 'button ' + klasse );
		b.type = 'button';
		Object.keys( daten || {} ).forEach( function ( k ) {
			b.dataset[ k ] = daten[ k ];
		} );
		return b;
	}

	// Plugin-Staging (Bernd 01.12.2026: angezeigt „2208 90 56“, ins Feld kam 22089056000): angezeigt wird genau die
	// Nummer, die „Übernehmen“ ins Feld schreibt, in Gruppen wie im Zolltarif („2208 90 56 00 0“)
	function lesbar( n ) {
		return [ n.slice( 0, 4 ), n.slice( 4, 6 ), n.slice( 6, 8 ), n.slice( 8, 10 ), n.slice( 10 ) ].filter( Boolean ).join( ' ' );
	}

	// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026: „Falls auf Ihre Ware zutrifft: geschliffen oder anders
	// bearbeitet:“): ohne Satzzeichen am Ende, der Doppelpunkt nur, wenn der Satz keinen hat (wie
	// Zoll_Agency_Produkt::falls_satz)
	function falls( satz ) {
		var s = String( satz || '' ).replace( /[\s.,:;]+$/, '' );
		return -1 === s.indexOf( ':' ) ? s + ':' : s;
	}

	function treffer( t ) {
		var p = element( 'p', '', 'zoll-agency-treffer-zeile' );
		var nummer = t.codenummer || t.warennummer;
		// Plugin-Befunde2 (A2): die Einheit kommt mit dem Treffer; getraenk.js zeigt die Felder dann ohne weitere Abfrage
		var daten = { nummer: nummer };
		if ( 'string' === typeof t.einheit ) {
			daten.einheit = t.einheit;
		}
		p.appendChild( schaltflaeche( d.uebernehmen, 'button-small zoll-agency-uebernehmen', daten ) );
		p.appendChild( document.createTextNode( ' ' ) );
		p.appendChild( element( 'strong', lesbar( nummer ) ) );
		p.appendChild( document.createTextNode( ' ' + gross( t.text ) ) );
		if ( t.wortlaut ) {
			p.title = t.wortlaut;
		}
		return p;
	}

	function zeigen( e ) {
		var aus = element( 'div', '', 'zoll-agency-antwort' );
		if ( 'treffer' === e.art ) {
			// Plugin-Staging (Bernd 01.12.2026): bei einem Geschenkset, nach welcher Ware es zählt
			// Plugin-Prüfung 0.1.7 (F8): ohne „(Allgemeine Vorschrift 3 b)“; die Vorschrift steht im Info-Knopf
			if ( e.zusatz ) {
				var vorschrift = /\s*\((Allgemeine Vorschrift[^)]*)\)/.test( e.zusatz );
				var zusatz = e.zusatz.replace( /\s*\(Allgemeine Vorschrift[^)]*\)/g, '' );
				aus.appendChild( mitInfo( element( 'p', zusatz, 'zoll-agency-zusatz' ), vorschrift ? d.zusatzInfo : '' ) );
			}
			// Suche 0.1.8 Alternativen statt Rückfrage (Bernd 03.12.2026): oben die Nummern der üblichen Ausführung, darunter
			// je andere Möglichkeit ihr Satz („Falls …“) mit eigenem „Übernehmen“; nennt zoll.agency keine übliche, nur diese
			var alternativen = e.alternativen || [];
			var anders = {};
			alternativen.forEach( function ( a ) {
				a.treffer.forEach( function ( t ) {
					anders[ t.warennummer ] = true;
				} );
			} );
			var ueblich = false === e.ueblich ? [] : e.treffer.filter( function ( t ) {
				return ! anders[ t.warennummer ];
			} );
			if ( ueblich.length ) {
				aus.appendChild( element( 'p', 1 === ueblich.length ? d.eins : d.mehrere.replace( '%d', ueblich.length ), 'zoll-agency-zahl' ) );
			}
			// mehrere Kapitel: je Kapitel eine Überschrift, die Treffer darunter in der Reihenfolge der Suche
			var kapitel = ( e.kapitel || [] ).filter( function ( k ) {
				return ueblich.some( function ( t ) {
					return t.kapitel === k.nr;
				} );
			} );
			if ( kapitel.length > 1 && ! alternativen.length ) {
				kapitel.forEach( function ( k ) {
					aus.appendChild( element( 'p', k.nr + ' ' + gross( k.text ), 'zoll-agency-kapitel description' ) );
					ueblich.filter( function ( t ) {
						return t.kapitel === k.nr;
					} ).forEach( function ( t ) {
						aus.appendChild( treffer( t ) );
					} );
				} );
			} else {
				ueblich.forEach( function ( t ) {
					aus.appendChild( treffer( t ) );
				} );
			}
			if ( alternativen.length ) {
				var block = element( 'div', '', 'zoll-agency-alternativen' );
				block.appendChild( element( 'p', '', 'zoll-agency-alternativen-titel' ) ).appendChild( element( 'strong', ueblich.length ? d.andere : d.jeNach ) );
				alternativen.forEach( function ( a ) {
					block.appendChild( element( 'p', falls( a.satz ), 'zoll-agency-falls' ) );
					a.treffer.forEach( function ( t ) {
						block.appendChild( treffer( t ) );
					} );
				} );
				aus.appendChild( block );
			}
			// Plugin 0.1.8 (Bernd 02.12.2026: „bitte kein Beispiel“): unter der Trefferliste, wie auf zoll.agency
			aus.appendChild( element( 'p', d.genauer, 'zoll-agency-genauer' ) );
		} else {
			if ( e.meldung ) {
				aus.appendChild( element( 'p', e.meldung, 'zoll-agency-meldung' ) );
			}
			// zu viele Nummern: je Position ein Knopf, der mit ihrer Nummer weitersucht
			e.positionen.forEach( function ( p ) {
				var z = element( 'p', '', 'zoll-agency-position' );
				z.appendChild( schaltflaeche( p.position, 'button-small zoll-agency-eingrenzen', { position: p.position } ) );
				z.appendChild( document.createTextNode( ' ' + gross( p.text ) + ' ' + d.inPosition.replace( '%d', p.anzahl ) ) );
				aus.appendChild( z );
			} );
		}
		if ( 'treffer' === e.art ) {
			aus.appendChild( mitInfo( element( 'p', d.hinweis, 'description zoll-agency-hinweis' ), d.hinweisInfo ) );
		}
		if ( e.jahr ) {
			aus.appendChild( mitInfo( element( 'p', d.quelle.replace( '%d', e.jahr ), 'description zoll-agency-quelle' ), d.quelleInfo ) );
		}
		return aus;
	}

	function grenze( g ) {
		var p = element( 'p', g.text + ' ', 'zoll-agency-grenze' );
		p.style.cssText = 'border-left:4px solid #dba617;padding:4px 8px;background:#f6f7f7;';
		if ( g.link && /^https?:\/\//.test( g.link ) ) {
			var link = element( 'a', g.link_text || g.link );
			link.href = g.link;
			link.target = '_blank';
			link.rel = 'noopener noreferrer';
			p.appendChild( link );
		}
		return p;
	}

	function suchen( text ) {
		ziel.textContent = '';
		ziel.appendChild( element( 'p', d.suche ) );
		knopf.disabled = true;
		var daten = new FormData();
		daten.append( 'action', d.aktion );
		daten.append( 'nonce', d.nonce );
		daten.append( 'suchtext', text );
		// Warennummern mit Bestätigung (Bernd 05.12.2026): das Ergebnis wird am Produkt gemerkt (Nachweis beim Speichern)
		var produkt = document.getElementById( 'post_ID' );
		if ( produkt ) {
			daten.append( 'produkt', produkt.value );
		}
		fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: daten } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( a ) {
				ziel.textContent = '';
				if ( ! a || ! a.success || ! a.data || ! a.data.ergebnis ) {
					ziel.appendChild( element( 'p', ( a && a.data && a.data.text ) || d.fehler, 'zoll-agency-fehler' ) );
					return;
				}
				// Plugin 0.1.8: im Feld steht, wonach gesucht wurde (gekürzt wie bei zoll.agency); der Händler kann es ändern
				feld.value = a.data.suchtext;
				// KI-Suche nach Stufe (Bernd 05.12.2026): die Suchen mit KI des Monats sind verbraucht; über dem Ergebnis
				// (gesucht nur nach Wörtern) steht, welche Grenze gilt und wie es mehr gibt
				if ( a.data.grenze && a.data.grenze.text ) {
					ziel.appendChild( grenze( a.data.grenze ) );
				}
				// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): neben dem Knopf, wie viele Suchen mit KI noch
				// bleiben (aus dieser Antwort); steht die Meldung schon über dem Ergebnis, nicht noch einmal
				if ( window.zollAgencyKiZeigen && undefined !== a.data.ki ) {
					window.zollAgencyKiZeigen( a.data.grenze && a.data.grenze.text ? null : a.data.ki );
				}
				ziel.appendChild( zeigen( a.data.ergebnis ) );
			} )
			.catch( function () {
				ziel.textContent = '';
				ziel.appendChild( element( 'p', d.fehler, 'zoll-agency-fehler' ) );
			} )
			.finally( function () {
				knopf.disabled = false;
			} );
	}

	ziel.addEventListener( 'click', function ( e ) {
		var b = e.target.closest( 'button' );
		if ( ! b ) {
			return;
		}
		if ( b.classList.contains( 'zoll-agency-eingrenzen' ) ) {
			feld.value = b.dataset.position;
			suchen( feld.value );
		} else if ( b.classList.contains( 'zoll-agency-uebernehmen' ) ) {
			if ( undefined !== b.dataset.einheit ) {
				window.zollAgencyEinheiten = window.zollAgencyEinheiten || {};
				window.zollAgencyEinheiten[ b.dataset.nummer.substr( 0, 8 ) ] = b.dataset.einheit;
			}
			document.getElementById( '_za_warennummer' ).value = b.dataset.nummer;
			// Warennummern mit Bestätigung (Bernd 05.12.2026): steht die Nummer beim Speichern noch im Feld, gilt sie als
			// übernommen (Nachweis mit Zeit, Benutzer und den gezeigten Möglichkeiten)
			var uebernommen = document.getElementById( 'zoll-agency-uebernommen' );
			if ( uebernommen ) {
				uebernommen.value = b.dataset.nummer;
			}
			// Plugin-Liter: getraenk.js zeigt danach Inhalt und Alkoholgehalt, wenn die Nummer Liter verlangt
			document.getElementById( '_za_warennummer' ).dispatchEvent( new Event( 'change', { bubbles: true } ) );
			ziel.querySelectorAll( '.zoll-agency-ok' ).forEach( function ( p ) {
				p.remove();
			} );
			b.parentNode.after( element( 'p', d.uebernommen, 'zoll-agency-ok' ) );
		}
	} );

	knopf.addEventListener( 'click', function () {
		suchen( feld.value );
	} );
	feld.addEventListener( 'keydown', function ( e ) {
		if ( 'Enter' === e.key ) {
			e.preventDefault();
			suchen( feld.value );
		}
	} );
}() );
