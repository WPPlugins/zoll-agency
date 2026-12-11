/* Zoll.Agency für WooCommerce: die Zeile „Noch 33 von 50 Suchen mit KI in diesem Monat“ neben dem Suchknopf im Reiter
 * „Zoll“ und oben in der Liste „Warennummern“ (Plugin 0.1.8 Funktionstest Staging, Bernd 06.12.2026). Den Stand bringt
 * jede Suche mit (``ki`` der Antwort; produkt.js und warennummern.js rufen zollAgencyKiZeigen). Nur wenn der Shop noch
 * keinen kennt (data-holen), fragt das Skript einmal nach; der Shop merkt ihn höchstens eine Stunde. Sind die Suchen mit
 * KI aufgebraucht, steht hier die Meldung wie bei der Suche, mit Link. Ohne jQuery, Texte nur als textContent. */
( function () {
	'use strict';
	var d = window.zollAgencyKi;

	function zeile() {
		return document.querySelector( '.zoll-agency-ki' );
	}

	// ki: { text, grenze: { text, link, link_text } | null } oder null (dann verborgen)
	function zeigen( ki ) {
		var z = zeile();
		if ( ! z ) {
			return;
		}
		z.textContent = '';
		z.style.cssText = '';
		if ( ki && ki.grenze && ki.grenze.text ) {
			z.style.cssText = 'display:block;border-left:4px solid #dba617;padding:4px 8px;background:#f6f7f7;margin:6px 0;';
			z.appendChild( document.createTextNode( ki.grenze.text + ' ' ) );
			if ( ki.grenze.link && /^https?:\/\//.test( ki.grenze.link ) ) {
				var a = document.createElement( 'a' );
				a.href = ki.grenze.link;
				a.target = '_blank';
				a.rel = 'noopener noreferrer';
				a.textContent = ki.grenze.link_text || ki.grenze.link;
				z.appendChild( a );
			}
		} else if ( ki && ki.text ) {
			z.textContent = ki.text;
			if ( 'SPAN' === z.tagName ) {
				z.style.marginLeft = '8px';
			}
		}
		z.hidden = ! z.textContent;
	}

	window.zollAgencyKiZeigen = zeigen;

	var z = zeile();
	if ( ! z ) {
		return;
	}
	if ( z.dataset.ki ) {
		try {
			zeigen( JSON.parse( z.dataset.ki ) );
		} catch ( e ) {}
	}
	if ( ! d || ! z.dataset.holen ) {
		return;
	}
	var daten = new FormData();
	daten.append( 'action', d.aktion );
	daten.append( 'nonce', d.nonce );
	fetch( d.ajax, { method: 'POST', credentials: 'same-origin', body: daten } )
		.then( function ( r ) {
			return r.json();
		} )
		.then( function ( a ) {
			// eine Suche kann inzwischen einen neueren Stand gezeigt haben
			if ( a && a.success && a.data && a.data.ki && z.hidden ) {
				zeigen( a.data.ki );
			}
		} )
		.catch( function () {} );
}() );
