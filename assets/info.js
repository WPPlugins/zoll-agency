/* Zoll.Agency für WooCommerce: Info-Knöpfe „i“ (Bernd 02.12.2026: „Bitte kein Fachchinesisch in den Meldungen! Und
 * bitte ggf. auch Info-Buttons für Mouseover.“).
 * - Der Text steht bei Mauszeiger, Fokus (Tastatur) und Antippen da; Escape oder ein zweites Antippen schließt ihn.
 * - Jeder Knopf ist mit seinem Text über aria-describedby verbunden (Bildschirmleser) und per Tab erreichbar.
 * - Klick auf den Knopf in einem <label> schaltet weder Haken noch Feld um.
 * - Auf der Einstellungsseite des Plugins werden die Hilfen von WooCommerce (wc_help_tip, „?“) zu demselben Knopf.
 * - Später eingefügte Knöpfe (Varianten, Kasten an der Bestellung) richtet ein MutationObserver ein.
 */
( function () {
	'use strict';
	var d = window.zollAgencyInfo || {};
	var nr = 0;
	var offen = null;

	function blase( k ) {
		return document.getElementById( k.getAttribute( 'aria-describedby' ) );
	}

	function zeigen( k ) {
		if ( offen && offen !== k ) {
			verbergen( offen );
		}
		var b = blase( k );
		if ( ! b ) {
			return;
		}
		b.hidden = false;
		var r = k.getBoundingClientRect();
		var breite = Math.min( 320, document.documentElement.clientWidth - 16 );
		b.style.maxWidth = breite + 'px';
		var links = Math.max( 8, Math.min( r.left + window.scrollX - 8, window.scrollX + document.documentElement.clientWidth - breite - 8 ) );
		b.style.left = links + 'px';
		b.style.top = ( r.bottom + window.scrollY + 6 ) + 'px';
		k.setAttribute( 'aria-expanded', 'true' );
		offen = k;
	}

	function verbergen( k ) {
		var b = blase( k );
		if ( b ) {
			b.hidden = true;
		}
		k.setAttribute( 'aria-expanded', 'false' );
		if ( offen === k ) {
			offen = null;
		}
	}

	function einrichten( k ) {
		if ( k.getAttribute( 'data-za-bereit' ) ) {
			return;
		}
		k.setAttribute( 'data-za-bereit', '1' );
		var text = k.getAttribute( 'data-tip' ) || k.getAttribute( 'title' ) || '';
		var b = document.createElement( 'span' );
		b.id = 'zoll-agency-info-' + ( ++nr );
		b.className = 'zoll-agency-info-text';
		b.setAttribute( 'role', 'tooltip' );
		b.textContent = text;
		b.hidden = true;
		document.body.appendChild( b );
		k.setAttribute( 'aria-describedby', b.id );
		k.setAttribute( 'tabindex', '0' );
		k.setAttribute( 'role', 'button' );
		k.setAttribute( 'aria-expanded', 'false' );
		if ( ! k.getAttribute( 'aria-label' ) ) {
			k.setAttribute( 'aria-label', d.info || 'Info' );
		}
		// der Text steht jetzt in der Blase; der title bliebe sonst als zweiter Tooltip daneben
		k.removeAttribute( 'title' );
		var tippen = false;
		k.addEventListener( 'mouseenter', function () {
			zeigen( k );
		} );
		k.addEventListener( 'mouseleave', function () {
			if ( ! tippen ) {
				verbergen( k );
			}
		} );
		k.addEventListener( 'focus', function () {
			zeigen( k );
		} );
		k.addEventListener( 'blur', function () {
			tippen = false;
			verbergen( k );
		} );
		k.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			e.stopPropagation();
			if ( tippen && offen === k ) {
				tippen = false;
				verbergen( k );
			} else {
				tippen = true;
				zeigen( k );
			}
		} );
		k.addEventListener( 'keydown', function ( e ) {
			if ( 'Escape' === e.key ) {
				tippen = false;
				verbergen( k );
			} else if ( 'Enter' === e.key || ' ' === e.key ) {
				e.preventDefault();
				k.click();
			}
		} );
	}

	function umwandeln( h ) {
		var k = document.createElement( 'span' );
		k.className = 'zoll-agency-info';
		k.setAttribute( 'aria-label', d.info || 'Info' );
		k.setAttribute( 'data-tip', h.getAttribute( 'data-tip' ) || h.getAttribute( 'aria-label' ) || '' );
		k.textContent = 'i';
		h.parentNode.replaceChild( k, h );
		return k;
	}

	function alle( wurzel ) {
		if ( d.umwandeln ) {
			wurzel.querySelectorAll( '.woocommerce-help-tip' ).forEach( function ( h ) {
				einrichten( umwandeln( h ) );
			} );
		}
		wurzel.querySelectorAll( '.zoll-agency-info' ).forEach( einrichten );
	}

	function start() {
		alle( document );
		new MutationObserver( function ( liste ) {
			liste.forEach( function ( m ) {
				m.addedNodes.forEach( function ( n ) {
					if ( 1 === n.nodeType && ! n.classList.contains( 'zoll-agency-info-text' ) ) {
						if ( n.classList.contains( 'zoll-agency-info' ) ) {
							einrichten( n );
						} else {
							alle( n );
						}
					}
				} );
			} );
		} ).observe( document.body, { childList: true, subtree: true } );
		document.addEventListener( 'click', function ( e ) {
			if ( offen && ! offen.contains( e.target ) ) {
				verbergen( offen );
			}
		} );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', start );
	} else {
		start();
	}
}() );
