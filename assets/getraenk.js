/* Zoll.Agency für WooCommerce: „Inhalt je Stück (Liter)“ und „Alkoholgehalt (% vol)“ im Reiter „Zoll“ (Plugin-Liter,
 * Bernd 01.12.2026).
 * - Sichtbar, wenn die Warennummer Liter (L) bzw. Liter reinen Alkohols (L_ALC_100PCT) verlangt; welche, sagt
 *   zoll.agency (AJAX zoll_agency_produktangaben). Ändert sich die Warennummer, schaltet das Skript um. Eine Variante
 *   ohne eigene Warennummer folgt dem Produkt.
 * - Vorschlag aus Name und Eigenschaften nur in leere Felder (nie überschreiben); an einer Variante nur, wenn er vom
 *   Wert des Produkts abweicht (sonst gilt leer = wie das Produkt).
 * - Prüfung bei der Eingabe wie bei der Eigenmasse (masse.js): Inhalt größer 0, % vol von 0 bis 100, Komma erlaubt.
 *   Nur ein Hinweis, das Speichern bleibt möglich.
 * - Plugin-Pflege (Bernd 01.12.2026): fehlt die Eigenmasse und ist ein Inhalt bekannt, schlägt zoll.agency sie vor (1 kg je
 *   Liter wie bei der Einfuhr), immer mit Hinweis „geschätzt, bitte wiegen“. Nur in ein leeres Feld; ändert sich der
 *   Inhalt, folgt nur eine noch nicht geänderte Schätzung. Das versteckte Feld eigenmasse_geschaetzt hält den Hinweis nach
 *   dem Speichern.
 * - Plugin-Befunde2 (Bernd 02.12.2026, A2): auf Staging erschienen die Felder 6 bis 15 Sekunden nach „Übernehmen“ ohne
 *   Anzeige. Die Einheit kommt jetzt mit dem Treffer der Suche (window.zollAgencyEinheiten, gesetzt von produkt.js);
 *   Einheit und Vorschlag holt eine Abfrage statt zweier nacheinander; solange sie läuft, steht „wird geladen …“ da.
 * Ohne jQuery; Varianten kommen per AJAX, deshalb Ereignisse am Dokument. */
( function () {
	'use strict';
	var d = window.zollAgencyGetraenk;
	if ( ! d ) {
		return;
	}
	var einheiten = window.zollAgencyEinheiten = window.zollAgencyEinheiten || {};

	// Plugin-Prüfung 0.1.7 (F10): dieselbe Regel wie beim Speichern (assets/zahl.js); leer null, keine Zahl NaN
	function zahl( feld ) {
		var l = window.zollAgencyZahl.lesen( feld && feld.value, true );
		if ( l.fehler ) {
			return NaN;
		}
		return l.wert;
	}

	function nummer( feld ) {
		var w = String( feld && feld.value || '' ).replace( /\D/g, '' );
		return w.length >= 8 ? w.substr( 0, 8 ) : '';
	}

	function hinweis( feld, text, art ) {
		var id = feld.id + '-za-' + art;
		var alt = document.getElementById( id );
		if ( ! text ) {
			if ( alt ) {
				alt.remove();
			}
			return;
		}
		if ( ! alt ) {
			alt = document.createElement( 'p' );
			alt.id = id;
			alt.className = 'zoll-agency-getraenk-' + art;
			alt.style.color = 'pruefung' === art ? '#b32d2e' : '#996800';
			if ( 'pruefung' === art ) {
				alt.setAttribute( 'role', 'alert' );
			}
			var ort = feld.closest( 'p, .form-row' ) || feld;
			// an der Variante fließen die Zeilen nebeneinander: der Hinweis gehört in die Zeile, nicht dahinter
			if ( ort.classList.contains( 'form-row' ) ) {
				ort.appendChild( alt );
			} else {
				ort.insertAdjacentElement( 'afterend', alt );
			}
		}
		alt.textContent = text;
	}

	function pruefen( feld ) {
		var w = zahl( feld );
		var text = '';
		if ( 'tausender' === window.zollAgencyZahl.lesen( feld.value, true ).fehler ) {
			text = d.tausender.replace( '%s', String( feld.value ).trim().replace( /\./g, '' ) );
		} else if ( /\[inhalt\]$/.test( feld.name ) ) {
			if ( null !== w && ( isNaN( w ) || w <= 0 ) ) {
				text = d.inhaltZahl;
			} else if ( null !== w && w >= 100 ) {
				text = d.inhaltMl.replace( '%s', String( feld.value ).trim() );
			}
		} else if ( null !== w && ( isNaN( w ) || w > 100 ) ) {
			text = d.alkoholZahl;
		}
		hinweis( feld, text, 'pruefung' );
	}

	function felder( gruppe ) {
		return {
			inhalt: gruppe.querySelector( 'input[name$="[inhalt]"]' ),
			alkohol: gruppe.querySelector( 'input[name$="[alkohol]"]' )
		};
	}

	// Eigenmasse und verstecktes Feld der Schätzung zur Gruppe (Produkt oder Variante)
	function eigen( gruppe ) {
		var v = gruppe.dataset.variante;
		return {
			feld: v === undefined ? document.getElementById( '_za_eigenmasse' ) : document.querySelector( 'input[name="zoll_agency_var[' + v + '][eigenmasse]"]' ),
			geschaetzt: document.querySelector( 'input[name="' + ( v === undefined ? 'zoll_agency' : 'zoll_agency_var[' + v + ']' ) + '[eigenmasse_geschaetzt]"]' )
		};
	}

	// leer oder noch die eigene, ungespeicherte Schätzung
	function eigenOffen( gruppe ) {
		var e = eigen( gruppe ).feld;
		return !! e && ( '' === e.value.trim() || ( !! e.dataset.zaSchaetzung && e.value === e.dataset.zaSchaetzung ) );
	}

	// Der eigene Inhalt der Gruppe; an einer Variante ohne eigenen Inhalt leer (dann gilt der aus ihrem Namen, und die
	// geerbte Eigenmasse des Produkts bleibt, wenn auch der Inhalt geerbt ist)
	function inhaltFuer( gruppe ) {
		var w = zahl( felder( gruppe ).inhalt );
		return null === w || isNaN( w ) || w <= 0 ? '' : String( w );
	}

	function produktGruppe() {
		return document.querySelector( '#zoll_agency_produkt .zoll-agency-getraenk' );
	}

	// Die Warennummer, nach der sich eine Gruppe richtet: eigene Eingabe, an der Variante sonst die des Produkts
	function nummerFuer( gruppe ) {
		var produkt = nummer( document.getElementById( '_za_warennummer' ) );
		if ( gruppe.dataset.variante === undefined ) {
			return produkt;
		}
		var eigen = nummer( document.querySelector( 'input[name="zoll_agency_var[' + gruppe.dataset.variante + '][warennummer]"]' ) );
		return eigen || produkt;
	}

	function einheitFuer( gruppe ) {
		var n = nummerFuer( gruppe );
		if ( n && einheiten.hasOwnProperty( n ) ) {
			return einheiten[ n ];
		}
		return n ? '?' : gruppe.dataset.einheit;
	}

	function zeigen( gruppe ) {
		var e = einheitFuer( gruppe );
		var f = felder( gruppe );
		var liter = e === d.liter || e === d.alkohol || '?' === e;
		var alkohol = e === d.alkohol || '?' === e;
		[ [ f.inhalt, liter ], [ f.alkohol, alkohol ] ].forEach( function ( paar ) {
			var ort = paar[ 0 ] && paar[ 0 ].closest( 'p, .form-row' );
			if ( ort ) {
				ort.classList.toggle( 'hidden', ! paar[ 1 ] );
			}
		} );
		return liter;
	}

	function anfrage( nummern, texte, fertig, inhalte, gruppen ) {
		var daten = new FormData();
		daten.append( 'action', d.aktion );
		daten.append( 'nonce', d.nonce );
		nummern.forEach( function ( n ) {
			daten.append( 'warennummern[]', n );
		} );
		texte.forEach( function ( t ) {
			daten.append( 'texte[]', t );
		} );
		( inhalte || [] ).forEach( function ( i ) {
			daten.append( 'inhalte[]', i );
		} );
		fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: daten } )
			.then( function ( r ) {
				return r.json();
			} )
			.then( function ( j ) {
				if ( j && j.success ) {
					fertig( j.data );
				}
			} )
			.catch( function () {} )
			.finally( function () {
				( gruppen || [] ).forEach( function ( g ) {
					laden( g, false );
				} );
			} );
	}

	// „wird geladen …“ in der Gruppe, solange zoll.agency antwortet
	function laden( gruppe, an ) {
		var alt = gruppe.querySelector( '.zoll-agency-getraenk-laden' );
		if ( ! an ) {
			if ( alt ) {
				alt.remove();
			}
			return;
		}
		if ( ! alt ) {
			alt = document.createElement( 'p' );
			alt.className = 'zoll-agency-getraenk-laden description';
			alt.setAttribute( 'role', 'status' );
			alt.style.margin = '4px 12px';
			gruppe.insertBefore( alt, gruppe.firstChild );
		}
		alt.textContent = d.laden;
	}

	function eintragen( feld, wert ) {
		if ( ! feld || '' !== String( feld.value ).trim() || ! wert ) {
			return false;
		}
		// Bernd 02.12.2026: im Dezimalzeichen des Shops, wie die Felder von WooCommerce daneben (Shop mit Punkt: „0.7“)
		feld.value = String( wert ).replace( '.', window.zollAgencyZahl ? window.zollAgencyZahl.shop : ',' );
		hinweis( feld, d.vorschlag, 'vorschlag' );
		feld.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		return true;
	}

	// Gruppen mit leeren Feldern, für die noch kein Vorschlag geholt ist; ``sichtbar``: nur die, deren Felder schon da sind
	function offeneGruppen( sichtbar ) {
		var gruppen = [];
		document.querySelectorAll( '.zoll-agency-getraenk' ).forEach( function ( g ) {
			var f = felder( g );
			var leer = ( f.inhalt && '' === f.inhalt.value.trim() ) || ( f.alkohol && '' === f.alkohol.value.trim() ) || eigenOffen( g );
			if ( ( ! sichtbar || zeigen( g ) ) && leer && g.dataset.text && ! g.dataset.gefragt ) {
				gruppen.push( g );
			}
		} );
		return gruppen;
	}

	// Vorschläge für alle sichtbaren Gruppen mit leeren Feldern, eine Anfrage
	function vorschlagen() {
		var gruppen = offeneGruppen( true );
		if ( ! gruppen.length ) {
			return;
		}
		gruppen.forEach( function ( g ) {
			g.dataset.gefragt = '1';
			laden( g, true );
		} );
		anfrage( [], gruppen.map( function ( g ) {
			return g.dataset.text;
		} ), function ( daten ) {
			anwenden( gruppen, daten );
		}, gruppen.map( inhaltFuer ), gruppen );
	}

	// Vorschläge eintragen (nur in sichtbare, leere Felder)
	function anwenden( gruppen, daten ) {
		var produkt = produktGruppe();
		var eltern = produkt ? felder( produkt ) : {};
		gruppen.forEach( function ( g, i ) {
			if ( ! zeigen( g ) ) {
				delete g.dataset.gefragt; // ohne Liter kein Vorschlag; ändert sich die Nummer, wird neu gefragt
				return;
			}
			g.dataset.gefragt = '1';
			var v = ( daten.vorschlaege || [] )[ i ] || {};
			var f = felder( g );
			[ 'inhalt', 'alkohol' ].forEach( function ( name ) {
				var wert = v[ name ];
				if ( g.dataset.variante !== undefined && eltern[ name ] && zahl( eltern[ name ] ) === Number( wert ) ) {
					return; // an der Variante gilt leer = wie das Produkt
				}
				// die Zeile des Felds, nicht das Panel des Reiters (das trägt in WooCommerce selbst „hidden“)
				var zeile = f[ name ] && f[ name ].closest( 'p, .form-row' );
				if ( zeile && ! zeile.classList.contains( 'hidden' ) ) {
					eintragen( f[ name ], wert );
				}
			} );
			schaetzen( g, v.eigenmasse );
		} );
	}

	// Plugin-Pflege: die geschätzte Eigenmasse eintragen, nur in ein leeres Feld bzw. statt der eigenen Schätzung
	function schaetzen( g, wert ) {
		var e = eigen( g );
		if ( ! e.feld || ! wert || ! eigenOffen( g ) || '' === inhaltFuer( g ) ) {
			return;
		}
		var produkt = produktGruppe();
		if ( g.dataset.variante !== undefined && produkt ) {
			var eltern = eigen( produkt ).feld;
			if ( eltern && zahl( eltern ) === Number( wert ) ) {
				return; // an der Variante gilt leer = wie das Produkt
			}
		}
		// Mit dem Trennzeichen des Shops wie die Felder von WooCommerce (seit 0.1.7, F9, ist das Feld kein Dezimalfeld von
		// WooCommerce mehr und liest beides)
		var punkt = window.woocommerce_admin && window.woocommerce_admin.decimal_point ? window.woocommerce_admin.decimal_point : '.';
		var text = String( wert ).replace( '.', punkt );
		if ( e.feld.value === text ) {
			return;
		}
		e.feld.value = text;
		e.feld.dispatchEvent( new Event( 'change', { bubbles: true } ) );
		e.feld.dataset.zaSchaetzung = e.feld.value;
		hinweis( e.feld, d.eigenmasse, 'vorschlag' );
		if ( e.geschaetzt ) {
			e.geschaetzt.value = String( wert );
		}
	}

	// Einheiten der Warennummern holen, die noch nicht bekannt sind, dann umschalten und vorschlagen
	function aktualisieren() {
		var fehlen = [];
		document.querySelectorAll( '.zoll-agency-getraenk' ).forEach( function ( g ) {
			var n = nummerFuer( g );
			if ( n && ! einheiten.hasOwnProperty( n ) && fehlen.indexOf( n ) < 0 ) {
				fehlen.push( n );
			}
		} );
		if ( ! fehlen.length ) {
			vorschlagen();
			return;
		}
		// bis die Einheit da ist, stehen die Felder schon da (unbekannt = beide); Vorschläge gleich mitfragen
		var gruppen = offeneGruppen( false );
		var alle = [];
		document.querySelectorAll( '.zoll-agency-getraenk' ).forEach( function ( g ) {
			if ( fehlen.indexOf( nummerFuer( g ) ) >= 0 ) {
				zeigen( g );
				alle.push( g );
			}
		} );
		gruppen.forEach( function ( g ) {
			g.dataset.gefragt = '1';
		} );
		alle.concat( gruppen ).forEach( function ( g ) {
			laden( g, true );
		} );
		anfrage( fehlen, gruppen.map( function ( g ) {
			return g.dataset.text;
		} ), function ( daten ) {
			fehlen.forEach( function ( n ) {
				einheiten[ n ] = daten.einheiten && daten.einheiten.hasOwnProperty( n ) ? daten.einheiten[ n ] : '?';
			} );
			document.querySelectorAll( '.zoll-agency-getraenk' ).forEach( zeigen );
			// Plugin 0.1.8 Zoll-Angaben einzeln speichern: speichern.js prüft danach, ob Inhalt oder Alkoholgehalt fehlen
			document.dispatchEvent( new Event( 'zoll_agency_einheiten' ) );
			anwenden( gruppen, daten );
			vorschlagen();
		}, gruppen.map( inhaltFuer ), alle.concat( gruppen ) );
	}

	var warten = null;
	document.addEventListener( 'input', function ( e ) {
		var n = e.target && e.target.name ? e.target.name : '';
		if ( /\[(inhalt|alkohol)\]$/.test( n ) ) {
			hinweis( e.target, '', 'vorschlag' );
			pruefen( e.target );
		}
		// eigene Eingabe der Eigenmasse: keine Schätzung mehr
		if ( '_za_eigenmasse' === e.target.id || /^zoll_agency_var\[\d+\]\[eigenmasse\]$/.test( n ) ) {
			hinweis( e.target, '', 'vorschlag' );
			delete e.target.dataset.zaSchaetzung;
			var versteckt = document.querySelector( 'input[name="' + n.replace( /\[eigenmasse\]$/, '[eigenmasse_geschaetzt]' ) + '"]' );
			if ( versteckt ) {
				versteckt.value = '';
			}
		}
		if ( '_za_warennummer' === e.target.id || /^zoll_agency_var\[\d+\]\[warennummer\]$/.test( n ) ) {
			clearTimeout( warten );
			warten = setTimeout( aktualisieren, 400 );
		}
	} );
	// „Übernehmen“ aus der Warennummernsuche setzt das Feld ohne Eingabe
	document.addEventListener( 'change', function ( e ) {
		if ( e.target && '_za_warennummer' === e.target.id ) {
			aktualisieren();
		}
		// ein neuer Inhalt: die Schätzung der Eigenmasse folgt, solange sie nicht geändert ist (am Produkt auch für die
		// Varianten, die seinen Inhalt erben)
		if ( e.isTrusted && e.target && /\[inhalt\]$/.test( e.target.name || '' ) ) {
			document.querySelectorAll( '.zoll-agency-getraenk' ).forEach( function ( g ) {
				if ( eigenOffen( g ) ) {
					delete g.dataset.gefragt;
				}
			} );
			clearTimeout( warten );
			warten = setTimeout( vorschlagen, 300 );
		}
	} );
	function geladen() {
		document.querySelectorAll( 'input[name$="[inhalt]"], input[name$="[alkohol]"]' ).forEach( pruefen );
		aktualisieren();
	}
	document.addEventListener( 'woocommerce_variations_loaded', geladen );
	if ( window.jQuery ) {
		window.jQuery( document ).on( 'woocommerce_variations_loaded', geladen );
	}
	geladen();
}() );
