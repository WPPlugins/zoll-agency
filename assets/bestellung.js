/* Zoll.Agency für WooCommerce: Knöpfe im Kasten an der Bestellung. Der Kasten steht im Formular der Bestellung; jeder
   Knopf schickt deshalb ein eigenes kleines Formular an admin-post.php (Nonce je Bestellung, nur die eigenen Felder). */
( function () {
	'use strict';
	var d = window.zollAgencyBestellung;
	var kasten = document.getElementById( 'zoll-agency-kasten' );
	var daten = document.getElementById( 'zoll-agency-daten' );
	if ( ! d || ! kasten || ! daten ) {
		return;
	}

	function feld( form, name, wert ) {
		var i = document.createElement( 'input' );
		i.type = 'hidden';
		i.name = name;
		i.value = wert;
		form.appendChild( i );
	}

	// Plugin-Liter (Bernd 01.12.2026, S4): ein Tag vor dem frühesten (laut zoll.agency) zeigt „frühestens …“ mit dem
	// Knopf, der ihn einträgt; nie still verschoben. Ein späterer Tag bleibt wählbar.
	// Plugin-Befunde2 (Bernd 02.12.2026, B8): Samstag oder Sonntag schon bei der Eingabe, mit dem nächsten Werktag (nicht
	// vor dem frühesten). Vor Production (Bernd 04.12.2026): das Wochenende geht vor „zu früh“, wie bei zoll.agency
	// (kein_werktag vor frist_vorbei); sein Knopf nennt dann den frühesten Tag. Rückfragen von zoll.agency zum Tag gelten
	// dem gesendeten Tag: Sie verschwinden, sobald ein anderer Tag gewählt ist oder ein eigener Hinweis dasteht. So steht nie
	// mehr als ein Hinweis da.
	var packtagFeld = document.getElementById( 'zoll-agency-packtag' );
	var frueh = document.getElementById( 'zoll-agency-packtag-frueh' );
	var wochenende = document.getElementById( 'zoll-agency-packtag-wochenende' );
	var werktagKnopf = document.getElementById( 'zoll-agency-packtag-werktag-eintragen' );

	function iso( datum ) {
		return datum.toISOString().slice( 0, 10 );
	}

	function lesbar( tag ) {
		var t = new Date( tag + 'T12:00:00Z' );
		return ( d.datum || '%1$s, %2$s. %3$s' ).replace( '%1$s', ( d.tage || [] )[ t.getUTCDay() ] || '' )
			.replace( '%2$s', String( t.getUTCDate() ) ).replace( '%3$s', ( d.monate || [] )[ t.getUTCMonth() ] || '' );
	}

	function werktagAb( tag ) {
		var t = new Date( tag + 'T12:00:00Z' );
		while ( 0 === t.getUTCDay() || 6 === t.getUTCDay() ) {
			t.setUTCDate( t.getUTCDate() + 1 );
		}
		var w = iso( t );
		return packtagFeld.dataset.fruehester && packtagFeld.dataset.fruehester > w ? packtagFeld.dataset.fruehester : w;
	}

	function pruefenTag() {
		var wert = packtagFeld.value;
		var tag = wert ? new Date( wert + 'T12:00:00Z' ).getUTCDay() : 1;
		var amWochenende = 0 === tag || 6 === tag;
		var zuFrueh = ! amWochenende && !! ( wert && packtagFeld.dataset.fruehester && wert < packtagFeld.dataset.fruehester );
		if ( frueh ) {
			frueh.style.display = zuFrueh ? '' : 'none';
		}
		if ( wochenende ) {
			wochenende.style.display = amWochenende ? '' : 'none';
			if ( amWochenende ) {
				werktagKnopf.dataset.tag = werktagAb( wert );
				document.getElementById( 'zoll-agency-packtag-werktag' ).textContent = lesbar( werktagKnopf.dataset.tag );
			}
		}
		kasten.querySelectorAll( '.zoll-agency-packtag-rueckfrage' ).forEach( function ( p ) {
			p.style.display = zuFrueh || amWochenende || p.dataset.tag !== wert ? 'none' : '';
		} );
	}

	function eintragen( tag ) {
		packtagFeld.value = tag;
		pruefenTag();
		packtagFeld.focus();
	}

	if ( packtagFeld ) {
		packtagFeld.addEventListener( 'input', pruefenTag );
		packtagFeld.addEventListener( 'change', pruefenTag );
		if ( frueh ) {
			document.getElementById( 'zoll-agency-packtag-eintragen' ).addEventListener( 'click', function () {
				eintragen( packtagFeld.dataset.fruehester );
			} );
		}
		if ( werktagKnopf ) {
			werktagKnopf.addEventListener( 'click', function () {
				eintragen( werktagKnopf.dataset.tag );
			} );
		}
		// Plugin-Prüfung 0.1.7 (F4): Feiertag, nächster Arbeitstag laut zoll.agency
		kasten.querySelectorAll( '.zoll-agency-packtag-vorschlag' ).forEach( function ( knopf ) {
			knopf.addEventListener( 'click', function () {
				eintragen( knopf.dataset.tag );
			} );
		} );
	}

	kasten.querySelectorAll( '.zoll-agency-schritt' ).forEach( function ( knopf ) {
		knopf.addEventListener( 'click', function () {
			if ( knopf.dataset.nachfrage && ! window.confirm( knopf.dataset.nachfrage ) ) {
				return;
			}
			var packtag = document.getElementById( 'zoll-agency-packtag' );
			var form = document.createElement( 'form' );
			form.method = 'post';
			form.action = d.ziel;
			form.style.display = 'none';
			feld( form, 'action', d.aktion );
			feld( form, 'schritt', knopf.dataset.schritt );
			feld( form, 'bestellung', daten.dataset.bestellung );
			feld( form, 'zoll_agency_nonce', daten.dataset.nonce );
			feld( form, 'packtag', packtag ? packtag.value : '' );
			// Plugin-Pflege (Bernd 01.12.2026): „Vorschlag übernehmen“ nennt das Produkt
			if ( knopf.dataset.produkt ) {
				feld( form, 'produkt', knopf.dataset.produkt );
			}
			// Plugin-Befunde2 (B10): Vorschlag für eine Einstellung („Vorschlag übernehmen: DAP“)
			if ( knopf.dataset.option ) {
				feld( form, 'option', knopf.dataset.option );
				feld( form, 'wert', knopf.dataset.wert || '' );
			}
			// Plugin-Prüfung 0.1.7 (F9): „OK“ in der Nachfrage bzw. „Gewicht stimmt so“ bestätigt das Gewicht dieser Posten
			if ( knopf.dataset.gewicht ) {
				feld( form, 'gewicht_ok', knopf.dataset.gewicht );
			}
			// Plugin-QA: Antwort auf „Ist der Empfänger dieser Bestellung eine Firma?“ im Kasten
			var firma = kasten.querySelector( 'input[name="zoll-agency-empfaenger-firma"]:checked' );
			if ( firma ) {
				feld( form, 'empfaenger_firma', firma.value );
			}
			document.body.appendChild( form );
			kasten.querySelectorAll( '.zoll-agency-schritt' ).forEach( function ( k ) {
				k.disabled = true;
			} );
			knopf.textContent = d.warten;
			form.submit();
		} );
	} );
}() );
