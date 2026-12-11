<?php
/**
 * Zollangaben am Produkt: Warennummer, Ursprungsland, Eigenmasse, bei Getränken Inhalt und Alkoholgehalt.
 *
 * Plugin-Pflege (Bernd 01.12.2026): Vorschläge für Inhalt, Alkoholgehalt und die geschätzte Eigenmasse in Stapeln holen
 * (``vorschlaege``) und ohne Öffnen des Produkts übernehmen (``uebernehmen``), nur in leere Felder.
 *
 * Eigene Felder (_za_warennummer, _za_ursprung, _za_eigenmasse, _za_inhalt, _za_alkohol) gelten zuerst. Sind sie leer, lesen wir, was andere
 * schon gepflegt haben:
 * - die Zollfelder des WooCommerce-Kerns (get_customs_commodity_code, get_customs_country_of_origin; Varianten erben);
 *   seit Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026) schreibt das Plugin Warennummer und Ursprungsland auch
 *   dorthin, solange der Händler dort nichts anderes gepflegt hat (``kern_schreiben``),
 * - Germanized bzw. Shiptastic (_hs_code, _manufacture_country, ältere _dhl_*; nur am Elternprodukt gepflegt); dort
 *   schreibt das Plugin nie hinein.
 * German Market übernimmt laut Changelog 4.3.1 die Kernfelder; einen eigenen Feldnamen konnten wir nicht belegen.
 * Das Basisland des Shops wird nie als Ursprung eingesetzt.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Lesen und Schreiben der Zollangaben.
 */
class Zoll_Agency_Felder {

	const WARENNUMMER = '_za_warennummer';
	const URSPRUNG    = '_za_ursprung';
	const EIGENMASSE  = '_za_eigenmasse';
	const INHALT      = '_za_inhalt';  // Liter je Stück (Plugin-Liter, Bernd 01.12.2026)
	const ALKOHOL     = '_za_alkohol'; // % vol
	// Plugin-Pflege (Bernd 01.12.2026): die Eigenmasse, die aus dem Inhalt geschätzt ist; solange sie gilt, steht der Hinweis
	// „geschätzt, bitte wiegen“ am Feld und im Kasten an der Bestellung
	const GESCHAETZT  = '_za_eigenmasse_geschaetzt';
	// Plugin-Meldungen (Bernd 02.12.2026): ab hier ist ein Inhalt je Stück in Litern meist in Millilitern gemeint (wie
	// assets/getraenk.js)
	const INHALT_SEHR_VIEL = 100;
	const VORSCHLAG   = 'zoll_agency_vorschlag_'; // Transient je Text und Inhalt

	/**
	 * Besondere Maßeinheiten der KN, für die das Plugin die Menge rechnet: Liter (Wein, Bier, Wasser) und Liter reinen
	 * Alkohols (Spirituosen). Welche Warennummer welche verlangt, sagt zoll.agency (POST /produktangaben).
	 */
	const LITER         = 'L';
	const LITER_ALKOHOL = 'L_ALC_100PCT';
	const EINHEITEN     = 'zoll_agency_einheit_'; // Transient je Warennummer

	/**
	 * Fremde Meta-Felder (nur lesen), je Angabe in dieser Reihenfolge.
	 */
	const FREMD = array(
		'warennummer' => array( '_hs_code', '_dhl_hs_code' ),
		'ursprung'    => array( '_manufacture_country', '_dhl_manufacture_country' ),
	);

	/**
	 * Warennummer nur aus Ziffern, höchstens 11 Stellen (8 KN, 10 TARIC, 11 Codenummer); leer, wenn keine Ziffer.
	 *
	 * @param string $roh Eingabe.
	 */
	public static function warennummer_bereinigen( string $roh ): string {
		return substr( preg_replace( '/\D+/', '', $roh ), 0, 11 );
	}

	/**
	 * ISO-Code eines Landes, das WooCommerce kennt, sonst leer.
	 *
	 * @param string $roh Eingabe.
	 */
	public static function land_bereinigen( string $roh ): string {
		$land = strtoupper( substr( trim( $roh ), 0, 2 ) );
		$alle = WC()->countries ? WC()->countries->get_countries() : array();
		return isset( $alle[ $land ] ) ? $land : '';
	}

	/**
	 * Eine Zahl aus einem eigenen Feld lesen (Plugin-Prüfung 0.1.7, F10, Bernd 02.12.2026: „1.000,5“ war im Browser keine
	 * Zahl und beim Speichern 1000,5). Dieselbe Regel wie ``zollAgencyZahl.lesen`` in assets/zahl.js: Komma oder Punkt
	 * als Dezimalzeichen, Leerzeichen egal; Punkt und Komma zugleich ist ein Tausenderpunkt und wird nicht still gelesen.
	 *
	 * @param string $roh     Eingabe.
	 * @param bool   $prozent „40 %“ erlaubt.
	 * @return array{wert:string,fehler:string} wert mit Punkt (leer, wenn keine Zahl); fehler leer, tausender oder
	 *                                          keine_zahl.
	 */
	public static function zahl_lesen( string $roh, bool $prozent = false ): array {
		$w = (string) preg_replace( $prozent ? '/[\s%]+/u' : '/\s+/u', '', $roh );
		if ( '' === $w ) {
			return array(
				'wert'   => '',
				'fehler' => '',
			);
		}
		if ( str_contains( $w, '.' ) && str_contains( $w, ',' ) ) {
			return array(
				'wert'   => '',
				'fehler' => 'tausender',
			);
		}
		$w = str_replace( ',', '.', $w );
		if ( ! preg_match( '/^\d*\.?\d+$/', $w ) ) {
			return array(
				'wert'   => '',
				'fehler' => 'keine_zahl',
			);
		}
		return array(
			'wert'   => '.' === $w[0] ? '0' . $w : $w,
			'fehler' => '',
		);
	}

	/**
	 * Eine Zahl für sichtbare Texte (Plugin-Prüfung 0.1.7, F3: „tragen Sie 0.7 ein“): mit dem Dezimalzeichen der Sprache
	 * von WordPress (deutsch: Komma), so viele Nachkommastellen wie nötig, höchstens sechs.
	 *
	 * @param float|string $wert Zahl (Zeichenkette mit Punkt).
	 */
	public static function zahl_text( $wert ): string {
		$text = rtrim( rtrim( number_format( (float) $wert, 6, '.', '' ), '0' ), '.' );
		$teil = strpos( $text, '.' );
		return number_format_i18n( (float) $text, false === $teil ? 0 : strlen( $text ) - $teil - 1 );
	}

	/**
	 * Das Skript für Zahlen (assets/zahl.js) anmelden; andere Skripte nennen „zoll-agency-zahl“ als Abhängigkeit.
	 */
	public static function zahl_skript(): void {
		global $wp_locale;
		if ( wp_script_is( 'zoll-agency-zahl', 'registered' ) ) {
			return;
		}
		wp_register_script( 'zoll-agency-zahl', ZOLL_AGENCY_URL . 'assets/zahl.js', array(), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-zahl',
			'zollAgencyZahlFormat',
			array(
				'dezimal'   => $wp_locale ? (string) $wp_locale->number_format['decimal_point'] : ',',
				'tausender' => $wp_locale ? (string) $wp_locale->number_format['thousands_sep'] : '.',
				'shop'      => wc_get_price_decimal_separator(),
			)
		);
	}

	/**
	 * Eigenmasse in kg als Zeichenkette mit Punkt, leer wenn keine Zahl größer 0.
	 *
	 * @param string $roh Eingabe (Komma oder Punkt).
	 */
	public static function masse_bereinigen( string $roh ): string {
		$zahl = self::zahl_lesen( $roh )['wert'];
		return ( '' !== $zahl && (float) $zahl > 0 ) ? $zahl : '';
	}

	/**
	 * Alkoholgehalt in % vol als Zeichenkette mit Punkt, leer wenn keine Zahl von 0 bis 100.
	 *
	 * @param string $roh Eingabe (Komma oder Punkt, „40 %“).
	 */
	public static function alkohol_bereinigen( string $roh ): string {
		$zahl = self::zahl_lesen( $roh, true )['wert'];
		return ( '' !== $zahl && (float) $zahl >= 0 && (float) $zahl <= 100 ) ? $zahl : '';
	}

	/**
	 * Die eigenen Felder eines Produkts oder einer Variante (ohne Rückfall).
	 *
	 * @param WC_Product $produkt Produkt.
	 */
	public static function eigene( WC_Product $produkt ): array {
		return array(
			'warennummer' => (string) $produkt->get_meta( self::WARENNUMMER ),
			'ursprung'    => (string) $produkt->get_meta( self::URSPRUNG ),
			'eigenmasse'  => (string) $produkt->get_meta( self::EIGENMASSE ),
			'inhalt'      => (string) $produkt->get_meta( self::INHALT ),
			'alkohol'     => (string) $produkt->get_meta( self::ALKOHOL ),
		);
	}

	/**
	 * Leere Angaben (Posten ohne Produkt).
	 *
	 * @return array{warennummer:string,ursprung:string,eigenmasse:string,inhalt:string,alkohol:string}
	 */
	public static function leer(): array {
		return array_fill_keys( array( 'warennummer', 'ursprung', 'eigenmasse', 'inhalt', 'alkohol' ), '' );
	}

	/**
	 * Was andere Felder sagen (Kern, Germanized/Shiptastic), mit Quelle; nur zum Anzeigen und als Rückfall.
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * @return array{warennummer:string,ursprung:string,quelle_warennummer:string,quelle_ursprung:string}
	 */
	public static function fremde( WC_Product $produkt ): array {
		$aus = array(
			'warennummer'        => '',
			'ursprung'           => '',
			'quelle_warennummer' => '',
			'quelle_ursprung'    => '',
		);
		if ( is_callable( array( $produkt, 'get_customs_commodity_code' ) ) ) {
			$aus['warennummer'] = self::warennummer_bereinigen( (string) $produkt->get_customs_commodity_code() );
			if ( '' !== $aus['warennummer'] ) {
				$aus['quelle_warennummer'] = 'WooCommerce';
			}
		}
		if ( is_callable( array( $produkt, 'get_customs_country_of_origin' ) ) ) {
			$aus['ursprung'] = self::land_bereinigen( (string) $produkt->get_customs_country_of_origin() );
			if ( '' !== $aus['ursprung'] ) {
				$aus['quelle_ursprung'] = 'WooCommerce';
			}
		}
		$eltern = $produkt->get_parent_id() ? wc_get_product( $produkt->get_parent_id() ) : null;
		foreach ( array_filter( array( $produkt, $eltern ) ) as $p ) {
			foreach ( self::FREMD['warennummer'] as $schluessel ) {
				$wert = self::warennummer_bereinigen( (string) $p->get_meta( $schluessel ) );
				if ( '' === $aus['warennummer'] && '' !== $wert ) {
					$aus['warennummer']        = $wert;
					$aus['quelle_warennummer'] = 'Germanized';
				}
			}
			foreach ( self::FREMD['ursprung'] as $schluessel ) {
				$wert = self::land_bereinigen( (string) $p->get_meta( $schluessel ) );
				if ( '' === $aus['ursprung'] && '' !== $wert ) {
					$aus['ursprung']        = $wert;
					$aus['quelle_ursprung'] = 'Germanized';
				}
			}
		}
		return $aus;
	}

	/**
	 * Ob WooCommerce eigene Zollfelder hat (ab 11.3: Warencode und Ursprungsland im Reiter „Versand“, Abschnitt „Zoll“).
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 */
	public static function kern_da( WC_Product $produkt ): bool {
		return is_callable( array( $produkt, 'set_customs_commodity_code' ) ) && is_callable( array( $produkt, 'set_customs_country_of_origin' ) );
	}

	/**
	 * Was genau an diesem Produkt bzw. dieser Variante in den Zollfeldern von WooCommerce steht (ohne Vererbung): der
	 * Warencode nur aus Ziffern (bis 14, wie WooCommerce ihn erlaubt), das Ursprungsland als ISO-Code.
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * @return array{warennummer:string,ursprung:string}
	 */
	public static function kern( WC_Product $produkt ): array {
		if ( ! self::kern_da( $produkt ) ) {
			return array(
				'warennummer' => '',
				'ursprung'    => '',
			);
		}
		return array(
			'warennummer' => substr( (string) preg_replace( '/\D+/', '', (string) $produkt->get_customs_commodity_code( 'edit' ) ), 0, 14 ),
			'ursprung'    => self::land_bereinigen( (string) $produkt->get_customs_country_of_origin( 'edit' ) ),
		);
	}

	/**
	 * Ob WooCommerce diesen Wert in sein Zollfeld nimmt: der Warencode mit 6 bis 14 Ziffern
	 * (CustomsDataValidator::normalize_commodity_code in WooCommerce 11.3.1), das Land als ISO-Code, den WooCommerce kennt.
	 *
	 * @param string $name warennummer oder ursprung.
	 * @param string $wert Wert aus dem eigenen Feld (bereinigt).
	 */
	private static function kern_nimmt( string $name, string $wert ): bool {
		return 'warennummer' === $name ? (bool) preg_match( '/^\d{6,14}$/', $wert ) : '' !== self::land_bereinigen( $wert );
	}

	/**
	 * Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026: die Nummer landete nicht im Feld „Warencode“, das DHL- und
	 * andere Versand-Plugins lesen): Warennummer und Ursprungsland, die das Plugin gespeichert hat, auch in die Zollfelder
	 * von WooCommerce schreiben, an der Variante an der Variante. Die Zollfelder sind Kern von WooCommerce, kein fremdes
	 * Plugin; in Felder anderer Plugins (Germanized, Shiptastic) schreibt das Plugin weiter nie.
	 *
	 * Die Regel: Das Zollfeld folgt dem Plugin, solange der Händler dort nichts anderes gepflegt hat. Geschrieben wird,
	 * wenn das Zollfeld leer ist oder den bisherigen Wert des Plugins enthält (also vom Plugin stammt oder mit ihm
	 * übereinstimmte). Steht dort ein anderer Wert, hat ihn der Händler selbst eingetragen; er bleibt, und der Reiter
	 * „Zoll“ zeigt den Unterschied mit einem Knopf zum Übernehmen (``kern_hinweis``). Ein geleertes eigenes Feld leert das
	 * Zollfeld nicht (andere Plugins lesen es weiter). Ohne Zollfelder (WooCommerce vor 11.3) geschieht nichts.
	 *
	 * Gespeichert wird mit dem Produkt (``save()`` des Aufrufers).
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * @param array      $vorher  Die eigenen Felder vor dem Speichern (``eigene``).
	 * @return bool Ob ein Zollfeld geändert wurde.
	 */
	public static function kern_schreiben( WC_Product $produkt, array $vorher ): bool {
		if ( ! self::kern_da( $produkt ) ) {
			return false;
		}
		$jetzt  = self::eigene( $produkt );
		$kern   = self::kern( $produkt );
		$setzen = array(
			'warennummer' => 'set_customs_commodity_code',
			'ursprung'    => 'set_customs_country_of_origin',
		);
		$anders = false;
		foreach ( $setzen as $name => $methode ) {
			$wert = $jetzt[ $name ];
			if ( '' === $wert || $kern[ $name ] === $wert || ! self::kern_nimmt( $name, $wert ) ) {
				continue;
			}
			if ( '' !== $kern[ $name ] && $kern[ $name ] !== (string) ( $vorher[ $name ] ?? '' ) ) {
				continue; // selbst gepflegt: bleibt, der Reiter „Zoll“ zeigt den Unterschied
			}
			try {
				$produkt->$methode( $wert );
				$anders = true;
			} catch ( WC_Data_Exception $e ) {
				continue; // WooCommerce nimmt den Wert nicht; das eigene Feld bleibt gespeichert
			}
		}
		return $anders;
	}

	/**
	 * Was in den Zollfeldern von WooCommerce anders steht als im eigenen Feld (beide gefüllt) und sich übernehmen ließe:
	 * je Angabe der Wert im Zollfeld, sonst leer.
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * @return array{warennummer:string,ursprung:string}
	 */
	public static function kern_anders( WC_Product $produkt ): array {
		$aus = array(
			'warennummer' => '',
			'ursprung'    => '',
		);
		if ( ! self::kern_da( $produkt ) ) {
			return $aus;
		}
		$eigen = self::eigene( $produkt );
		foreach ( self::kern( $produkt ) as $name => $wert ) {
			if ( '' !== $wert && '' !== $eigen[ $name ] && $wert !== $eigen[ $name ] && self::kern_nimmt( $name, $eigen[ $name ] ) ) {
				$aus[ $name ] = $wert;
			}
		}
		return $aus;
	}

	/**
	 * Der Knopf am Hinweis (``kern_anders``): die eigenen Werte in die Zollfelder von WooCommerce, auch über einen selbst
	 * gepflegten Wert. Gespeichert wird hier.
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * @return bool Ob etwas geändert wurde.
	 */
	public static function kern_uebernehmen( WC_Product $produkt ): bool {
		$vorher = self::kern( $produkt );
		if ( ! self::kern_schreiben( $produkt, $vorher ) ) {
			return false;
		}
		$produkt->save();
		return true;
	}

	/**
	 * Was fremde Felder genau an diesem Produkt bzw. dieser Variante sagen, ohne Vererbung vom Elternprodukt.
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * @return array{warennummer:string,ursprung:string}
	 */
	public static function fremde_eigene( WC_Product $produkt ): array {
		$aus = array(
			'warennummer' => is_callable( array( $produkt, 'get_customs_commodity_code' ) ) ? self::warennummer_bereinigen( (string) $produkt->get_customs_commodity_code( 'edit' ) ) : '',
			'ursprung'    => is_callable( array( $produkt, 'get_customs_country_of_origin' ) ) ? self::land_bereinigen( (string) $produkt->get_customs_country_of_origin( 'edit' ) ) : '',
		);
		foreach ( self::FREMD as $name => $schluessel_liste ) {
			foreach ( $schluessel_liste as $schluessel ) {
				$wert = 'warennummer' === $name ? self::warennummer_bereinigen( (string) $produkt->get_meta( $schluessel ) ) : self::land_bereinigen( (string) $produkt->get_meta( $schluessel ) );
				if ( '' === $aus[ $name ] && '' !== $wert ) {
					$aus[ $name ] = $wert;
				}
			}
		}
		return $aus;
	}

	/**
	 * Die geltenden Angaben einer Position: eigenes Feld der Variante, dann was WooCommerce oder Germanized genau an der
	 * Variante sagen, dann das Elternprodukt, dann fremde Felder. Plugin-QA (Bernd 01.12.2026): ein Warencode, der im
	 * Abschnitt „Zoll“ der Variante steht, galt vorher nicht, sobald das Elternprodukt eine eigene Warennummer hatte.
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * Inhalt und Alkoholgehalt erbt die Variante vom Elternprodukt wie die Eigenmasse (Plugin-Liter, Bernd 01.12.2026).
	 *
	 * @return array{warennummer:string,ursprung:string,eigenmasse:string,inhalt:string,alkohol:string}
	 */
	public static function geltend( WC_Product $produkt ): array {
		$werte  = self::eigene( $produkt );
		$eltern = $produkt->get_parent_id() ? wc_get_product( $produkt->get_parent_id() ) : null;
		if ( $eltern ) {
			foreach ( self::fremde_eigene( $produkt ) as $name => $wert ) {
				if ( '' === $werte[ $name ] ) {
					$werte[ $name ] = $wert;
				}
			}
			foreach ( self::eigene( $eltern ) as $name => $wert ) {
				if ( '' === $werte[ $name ] ) {
					$werte[ $name ] = $wert;
				}
			}
		}
		$fremd = self::fremde( $produkt );
		foreach ( array( 'warennummer', 'ursprung' ) as $name ) {
			if ( '' === $werte[ $name ] ) {
				$werte[ $name ] = $fremd[ $name ];
			}
		}
		return $werte;
	}

	/**
	 * Status der Produkte und Varianten in den Listen (Warennummern, Getränkeangaben).
	 */
	const LISTEN_STATUS = array( 'publish', 'private', 'draft', 'pending', 'future' );

	/**
	 * Alle einfachen Produkte und Varianten nach Name mit Warennummer, Inhalt, Alkoholgehalt und Eigenmasse nach derselben
	 * Regel wie ``geltend``, gelesen mit zwei Abfragen aus der Datenbank, ohne ein Produkt zu laden (Plugin 0.1.8
	 * Staging-Befunde, Bernd 06.12.2026: bei 1.522 Zeilen lud jedes ``wc_get_product`` das Produkt samt aller Metafelder in
	 * den Speicher, und die Seite brach mit „Allowed memory size of 268435456 bytes exhausted“ ab).
	 *
	 * ``stand`` ist die letzte Änderung von Zeile und Elternprodukt (WooCommerce setzt sie bei jedem Speichern). Damit
	 * merken sich die Listen, was sie je Zeile am geladenen Produkt geprüft haben, und laden nur geänderte Zeilen neu.
	 *
	 * Die Warennummer: eigenes Feld, Zollfeld des WooCommerce-Kerns (ab 11.3), Germanized (``FREMD``); bei einer Variante
	 * erst ihre eigenen Felder, dann die des Elternprodukts (der Kern vererbt sein Zollfeld an die Variante). Nicht
	 * berücksichtigt sind Filter anderer Plugins auf diese Werte; die Zeilen einer Seite prüft ``geltend`` danach noch
	 * einmal am Produkt.
	 *
	 * @return array<int,array{eltern:int,stand:string,warennummer:string,inhalt:string,alkohol:string,eigenmasse:string}> ID => Werte.
	 */
	public static function katalog(): array {
		global $wpdb;
		$status  = implode( ',', array_fill( 0, count( self::LISTEN_STATUS ), '%s' ) );
		$einfach = get_term_by( 'slug', 'simple', 'product_type' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- nur Platzhalter in $status; kein Zwischenspeicher, die Listen merken sich das Ergebnis selbst.
		$zeilen = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_parent, p.post_modified_gmt, e.post_modified_gmt AS eltern_stand FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->term_relationships} t ON t.object_id = p.ID AND t.term_taxonomy_id = %d
				LEFT JOIN {$wpdb->posts} e ON e.ID = p.post_parent AND p.post_parent > 0
				WHERE p.post_status IN ($status) AND ( p.post_type = 'product_variation' OR ( p.post_type = 'product' AND t.object_id IS NOT NULL ) )
				ORDER BY p.post_title ASC, p.ID ASC",
				array_merge( array( $einfach instanceof WP_Term ? (int) $einfach->term_taxonomy_id : 0 ), self::LISTEN_STATUS )
			),
			ARRAY_N
		);
		$kern       = method_exists( 'WC_Product', 'get_customs_commodity_code' );
		$nummer     = array_merge( array( self::WARENNUMMER ), $kern ? array( '_customs_commodity_code' ) : array(), self::FREMD['warennummer'] );
		$schluessel = array_merge( $nummer, array( self::INHALT, self::ALKOHOL, self::EIGENMASSE ) );
		$liste      = implode( ',', array_fill( 0, count( $schluessel ), '%s' ) );
		$meta       = array();
		foreach ( (array) $wpdb->get_results(
			$wpdb->prepare(
				"SELECT m.post_id, m.meta_key, m.meta_value FROM {$wpdb->postmeta} m
				INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
				WHERE p.post_type IN ('product', 'product_variation') AND m.meta_key IN ($liste)
				ORDER BY m.meta_id ASC",
				$schluessel
			),
			ARRAY_N
		) as $m ) {
			// das erste Feld je Schlüssel gilt wie bei get_meta
			if ( ! isset( $meta[ (int) $m[0] ][ $m[1] ] ) ) {
				$meta[ (int) $m[0] ][ $m[1] ] = (string) $m[2];
			}
		}
		// phpcs:enable
		$aus = array();
		foreach ( (array) $zeilen as $z ) {
			$id      = (int) $z[0];
			$eltern  = (int) $z[1];
			$quellen = array( $meta[ $id ] ?? array() );
			if ( $eltern ) {
				$quellen[] = $meta[ $eltern ] ?? array();
			}
			$werte = array(
				'eltern'      => $eltern,
				'stand'       => $z[2] . '|' . $z[3],
				'warennummer' => '',
				'inhalt'      => '',
				'alkohol'     => '',
				'eigenmasse'  => '',
			);
			foreach ( $quellen as $q ) {
				foreach ( $nummer as $s ) {
					if ( '' === $werte['warennummer'] ) {
						$werte['warennummer'] = self::warennummer_bereinigen( (string) ( $q[ $s ] ?? '' ) );
					}
				}
				foreach ( array( 'inhalt' => self::INHALT, 'alkohol' => self::ALKOHOL, 'eigenmasse' => self::EIGENMASSE ) as $name => $s ) {
					if ( '' === $werte[ $name ] ) {
						$werte[ $name ] = (string) ( $q[ $s ] ?? '' );
					}
				}
			}
			$aus[ $id ] = $werte;
		}
		return $aus;
	}

	/**
	 * Eine Prüfung, die das Produkt laden muss (gilt der gemerkte Vorschlag noch, schlägt zoll.agency etwas vor), für
	 * viele Zeilen: je Zeile gemerkt mit ihrem Stand (``katalog``), neu geprüft wird nur, was neu ist oder sich geändert
	 * hat, in Stapeln zu 100 mit Freigabe des Speichers danach (Plugin 0.1.8 Staging-Befunde, Bernd 06.12.2026: 5.000
	 * Produkte zu laden dauert Sekunden). Gemerkt einen Tag, nicht, solange zoll.agency eben nicht erreichbar war.
	 *
	 * @param string   $transient Name des Transients.
	 * @param array    $zeilen    ID => Stand (ändert sich der Stand, wird neu geprüft).
	 * @param callable $pruefen   Bekommt die Produkte eines Stapels (ID => WC_Product), gibt die IDs zurück, für die die
	 *                            Prüfung zutrifft.
	 * @param float    $hoechstens_s Zeitbudget in Sekunden (0: ohne); danach kein neuer Stapel, das Geprüfte bleibt
	 *                            gemerkt und der nächste Aufruf macht weiter.
	 * @param bool     $vollstaendig Gesetzt: ob alle Zeilen geprüft sind.
	 * @return int[] IDs, für die die Prüfung zutrifft, in der Reihenfolge von $zeilen (bei unvollständiger Prüfung nur
	 *               die geprüften).
	 */
	public static function je_zeile_gemerkt( string $transient, array $zeilen, callable $pruefen, float $hoechstens_s = 0, ?bool &$vollstaendig = null ): array {
		$beginn  = microtime( true );
		$gemerkt = get_transient( $transient );
		$gemerkt = is_array( $gemerkt ) ? $gemerkt : array();
		$offen   = array();
		foreach ( $zeilen as $id => $stand ) {
			if ( ! isset( $gemerkt[ $id ] ) || $gemerkt[ $id ][0] !== (string) $stand ) {
				$offen[] = (int) $id;
			}
		}
		$vollstaendig = true;
		foreach ( array_chunk( $offen, 100 ) as $stapel ) {
			if ( $hoechstens_s > 0 && microtime( true ) - $beginn > $hoechstens_s ) {
				$vollstaendig = false;
				break;
			}
			$produkte = array();
			foreach ( $stapel as $id ) {
				$p = wc_get_product( $id );
				if ( $p instanceof WC_Product ) {
					$produkte[ $id ] = $p;
				}
			}
			$ja = array_flip( array_map( 'intval', (array) $pruefen( $produkte ) ) );
			foreach ( $stapel as $id ) {
				$gemerkt[ $id ] = array( (string) $zeilen[ $id ], isset( $ja[ $id ] ) );
			}
			unset( $produkte, $p );
			self::speicher_freigeben();
		}
		$gemerkt = array_intersect_key( $gemerkt, $zeilen );
		if ( $offen && ! get_transient( self::EINHEITEN . 'fehler' ) ) {
			set_transient( $transient, $gemerkt, DAY_IN_SECONDS );
		}
		$aus = array();
		foreach ( $zeilen as $id => $stand ) {
			if ( ! empty( $gemerkt[ $id ][1] ) && $gemerkt[ $id ][0] === (string) $stand ) {
				$aus[] = (int) $id;
			}
		}
		return $aus;
	}

	/**
	 * Gemerkte Objekte von WordPress im Speicher dieses Aufrufs verwerfen (zwischen Stapeln geladener Produkte), nur wo der
	 * Objektzwischenspeicher das kann; ein dauerhafter Zwischenspeicher (Redis) bleibt.
	 */
	public static function speicher_freigeben(): void {
		if ( function_exists( 'wp_cache_supports' ) && wp_cache_supports( 'flush_runtime' ) ) {
			wp_cache_flush_runtime();
		}
	}

	/**
	 * Eigene Felder speichern (bereinigt; leer löscht). Plugin-Meldungen (Bernd 02.12.2026): eine Eingabe, die keine gültige
	 * Zahl ist („450“ % vol, „abc“), löscht den bisherigen Wert nicht mehr still, sondern bleibt ungespeichert und kommt als
	 * Meldung zurück; ein Inhalt ab 100 Litern wird gespeichert, mit Meldung.
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 * @param array      $roh     warennummer, ursprung, eigenmasse, inhalt, alkohol aus dem Formular.
	 * @return string[] Meldungen für den Händler (leer, wenn alles gespeichert ist).
	 */
	public static function speichern( WC_Product $produkt, array $roh ): array {
		$werte = array(
			self::WARENNUMMER => self::warennummer_bereinigen( (string) ( $roh['warennummer'] ?? '' ) ),
			self::URSPRUNG    => self::land_bereinigen( (string) ( $roh['ursprung'] ?? '' ) ),
			self::EIGENMASSE  => self::masse_bereinigen( (string) ( $roh['eigenmasse'] ?? '' ) ),
			self::INHALT      => self::masse_bereinigen( (string) ( $roh['inhalt'] ?? '' ) ),
			self::ALKOHOL     => self::alkohol_bereinigen( (string) ( $roh['alkohol'] ?? '' ) ),
		);
		$felder = array(
			self::WARENNUMMER => array( 'warennummer', __( 'Warennummer', 'zoll-agency' ), __( 'bitte nur Ziffern eintragen, etwa 4901 99 00.', 'zoll-agency' ) ),
			self::EIGENMASSE  => array( 'eigenmasse', __( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' ), __( 'bitte das Gewicht ohne Verpackung in kg eintragen, etwa 0,75.', 'zoll-agency' ) ),
			self::INHALT      => array( 'inhalt', __( 'Inhalt je Stück (Liter)', 'zoll-agency' ), __( 'bitte eine Zahl größer als 0 in Litern eintragen, etwa 0,7 für 700 ml.', 'zoll-agency' ) ),
			self::ALKOHOL     => array( 'alkohol', __( 'Alkoholgehalt (% vol)', 'zoll-agency' ), __( 'bitte eine Zahl von 0 bis 100 eintragen, wie auf dem Etikett, etwa 40.', 'zoll-agency' ) ),
		);
		$meldungen = array();
		foreach ( $werte as $schluessel => $wert ) {
			$eingabe = trim( (string) ( $roh[ $felder[ $schluessel ][0] ?? '' ] ?? '' ) );
			if ( '' === $wert && '' !== $eingabe && isset( $felder[ $schluessel ] ) ) {
				$bisher      = (string) $produkt->get_meta( $schluessel );
				$richtig     = $felder[ $schluessel ][2];
				// Plugin-Prüfung 0.1.7 (F10): Punkt und Komma zugleich wird nicht still gelesen
				if ( 'tausender' === self::zahl_lesen( $eingabe, self::ALKOHOL === $schluessel )['fehler'] ) {
					/* translators: %s: die Eingabe ohne Tausenderpunkt, etwa 1000,5 */
					$richtig = sprintf( __( 'bitte ohne Tausenderpunkt eintragen, etwa %s.', 'zoll-agency' ), str_replace( '.', '', $eingabe ) );
				}
				$meldungen[] = sprintf(
					/* translators: 1: Feldname, 2: Eingabe, 3: was richtig wäre, 4: was weiter gilt */
					__( '%1$s „%2$s“ ist nicht gespeichert: %3$s %4$s', 'zoll-agency' ),
					$felder[ $schluessel ][1],
					$eingabe,
					$richtig,
					'' !== $bisher
						/* translators: %s: bisheriger Wert */
						? sprintf( __( 'Es gilt weiter %s.', 'zoll-agency' ), self::WARENNUMMER === $schluessel ? $bisher : self::zahl_text( $bisher ) )
						: __( 'Das Feld bleibt leer.', 'zoll-agency' )
				);
				continue;
			}
			if ( '' === $wert ) {
				$produkt->delete_meta_data( $schluessel );
			} else {
				$produkt->update_meta_data( $schluessel, $wert );
			}
		}
		if ( '' !== $werte[ self::INHALT ] && (float) $werte[ self::INHALT ] >= self::INHALT_SEHR_VIEL ) {
			$meldungen[] = sprintf(
				/* translators: 1: Inhalt in Litern, 2: dieselbe Zahl als Milliliter in Litern */
				__( 'Inhalt je Stück (Liter): %1$s Liter ist gespeichert, aber sehr viel. Der Inhalt gilt in Litern; sind %1$s ml gemeint, tragen Sie %2$s ein.', 'zoll-agency' ),
				self::zahl_text( $werte[ self::INHALT ] ),
				self::zahl_text( (float) $werte[ self::INHALT ] / 1000 )
			);
		}
		// die Schätzung aus dem Formular (Vorschlag im Reiter „Zoll“) gilt als solche nur, solange der Wert gleich bleibt
		$geschaetzt = self::masse_bereinigen( (string) ( $roh['eigenmasse_geschaetzt'] ?? '' ) );
		if ( '' !== $geschaetzt && $geschaetzt === $werte[ self::EIGENMASSE ] ) {
			$produkt->update_meta_data( self::GESCHAETZT, $geschaetzt );
		} elseif ( ! self::geschaetzt( $produkt ) ) {
			$produkt->delete_meta_data( self::GESCHAETZT );
		}
		return $meldungen;
	}

	/**
	 * Ob die eigene Eigenmasse die aus dem Inhalt geschätzte ist (noch nicht gewogen).
	 *
	 * @param WC_Product $produkt Produkt oder Variante.
	 */
	public static function geschaetzt( WC_Product $produkt ): bool {
		$wert = (string) $produkt->get_meta( self::EIGENMASSE );
		return '' !== $wert && (string) $produkt->get_meta( self::GESCHAETZT ) === $wert;
	}

	/**
	 * Besondere Maßeinheit je Warennummer (8 Stellen) laut zoll.agency: L, L_ALC_100PCT, PST … oder leer (keine). Ein Tag
	 * gemerkt je Nummer; was zoll.agency nicht beantwortet, fehlt im Ergebnis (unbekannt, nicht „keine“).
	 *
	 * @param string[] $nummern Warennummern.
	 * @return array<string,string> Nummer => Einheit.
	 */
	public static function einheiten( array $nummern ): array {
		$aus   = array();
		$offen = array();
		foreach ( array_unique( array_map( 'strval', $nummern ) ) as $roh ) {
			$nummer = substr( self::warennummer_bereinigen( $roh ), 0, 8 );
			if ( 8 !== strlen( $nummer ) ) {
				continue;
			}
			$gemerkt = get_transient( self::EINHEITEN . $nummer );
			if ( is_array( $gemerkt ) ) {
				$aus[ $nummer ] = (string) ( $gemerkt['einheit'] ?? '' );
			} else {
				$offen[] = $nummer;
			}
		}
		// Plugin-Pflege: in Stapeln zu 100 (die Liste der Getränke fragt bei großen Shops viele Nummern auf einmal)
		foreach ( array_chunk( $offen, 100 ) as $stapel ) {
			$aus = self::einheiten_merken( self::produktangaben( $stapel, array() )['warennummern'] ) + $aus;
		}
		return $aus;
	}

	/**
	 * Einheiten aus einer Antwort von zoll.agency einen Tag merken (``einheiten`` liest sie).
	 *
	 * @param array $warennummern Liste aus warennummer, einheit, gueltig.
	 * @return array<string,string> Nummer => Einheit.
	 */
	public static function einheiten_merken( array $warennummern ): array {
		$aus = array();
		foreach ( $warennummern as $w ) {
			$aus[ $w['warennummer'] ] = $w['einheit'];
			set_transient(
				self::EINHEITEN . $w['warennummer'],
				array(
					'einheit' => $w['einheit'],
					'gueltig' => $w['gueltig'],
				),
				DAY_IN_SECONDS
			);
		}
		return $aus;
	}

	/**
	 * Einheiten und Vorschläge für den Reiter „Zoll“ in einer Abfrage (Plugin-Befunde2, Bernd 02.12.2026, A2: zwei
	 * Abfragen nacheinander ließen die Felder auf Staging 6 bis 15 Sekunden nach „Übernehmen“ erscheinen). Gemerkte
	 * Einheiten fragt sie nicht noch einmal.
	 *
	 * @param string[] $nummern Warennummern.
	 * @param string[] $texte   Name und Eigenschaften je Produkt oder Variante.
	 * @param array    $inhalte Je Text der Inhalt im Formular (für die Schätzung der Eigenmasse).
	 * @return array{einheiten:array<string,string>,vorschlaege:array}
	 */
	public static function angaben( array $nummern, array $texte, array $inhalte = array() ): array {
		$gemerkt = array();
		$offen   = array();
		foreach ( array_unique( $nummern ) as $nummer ) {
			$nummer = substr( self::warennummer_bereinigen( (string) $nummer ), 0, 8 );
			if ( 8 !== strlen( $nummer ) ) {
				continue;
			}
			$g = get_transient( self::EINHEITEN . $nummer );
			if ( is_array( $g ) ) {
				$gemerkt[ $nummer ] = (string) ( $g['einheit'] ?? '' );
			} else {
				$offen[] = $nummer;
			}
		}
		if ( ! $offen && ! $texte ) {
			return array(
				'einheiten'   => $gemerkt,
				'vorschlaege' => array(),
			);
		}
		$a = self::produktangaben( array_slice( $offen, 0, 100 ), $texte, $inhalte );
		return array(
			'einheiten'   => self::einheiten_merken( $a['warennummern'] ) + $gemerkt,
			'vorschlaege' => $a['vorschlaege'],
		);
	}

	/**
	 * Ob es die Warennummer (8 Stellen) im Zolltarif gibt, laut der letzten Antwort von zoll.agency (``einheiten`` fragt und
	 * merkt). Unbekannt gilt als gültig: dann fragt zoll.agency bei der Anmeldung nach.
	 *
	 * @param string $nummer Warennummer.
	 */
	public static function gueltig( string $nummer ): bool {
		$gemerkt = get_transient( self::EINHEITEN . substr( self::warennummer_bereinigen( $nummer ), 0, 8 ) );
		return ! is_array( $gemerkt ) || false !== ( $gemerkt['gueltig'] ?? true );
	}

	/**
	 * POST /produktangaben (ohne Schlüssel): Maßeinheit je Warennummer und Vorschlag für Inhalt und Alkoholgehalt je Text,
	 * geprüft und auf bekannte Felder beschränkt. Bei einem Fehler leer.
	 *
	 * @param string[] $nummern Warennummern.
	 * @param string[] $texte   Name und Eigenschaften je Produkt.
	 * @param array    $inhalte Je Text der bekannte Inhalt in Litern oder leer (für die Schätzung der Eigenmasse).
	 * @return array{warennummern:array,vorschlaege:array}
	 */
	public static function produktangaben( array $nummern, array $texte, array $inhalte = array() ): array {
		$aus = array(
			'warennummern' => array(),
			'vorschlaege'  => array(),
		);
		// nur, wenn der Shop zoll.agency nutzt (Suche eingeschaltet oder Schlüssel eingetragen; readme „External
		// services“); nach einem Fehler 5 Minuten nicht erneut, damit Produkt- und Bestellseite nicht jedes Mal warten
		if ( ( ! $nummern && ! $texte ) || get_transient( self::EINHEITEN . 'fehler' )
			|| ! ( Zoll_Agency_Einstellungen::werkzeuge_an() || Zoll_Agency_Api::hat_schluessel() ) ) {
			return $aus;
		}
		$daten = array(
			'warennummern' => array_slice( array_values( $nummern ), 0, 100 ),
			'texte'        => array_map(
				static function ( $t ) {
					return mb_substr( (string) $t, 0, 2000 );
				},
				array_slice( array_values( $texte ), 0, 100 )
			),
		);
		if ( $inhalte ) {
			$daten['inhalte'] = array_map(
				static function ( $i ) {
					$i = self::masse_bereinigen( (string) $i );
					return '' !== $i ? $i : null;
				},
				array_slice( array_values( $inhalte ), 0, 100 )
			);
		}
		$a = Zoll_Agency_Api::aufruf(
			'POST',
			'/produktangaben',
			$daten,
			false,
			array(),
			10
		);
		if ( '' !== $a['fehler'] || ! is_array( $a['json'] ) ) {
			set_transient( self::EINHEITEN . 'fehler', 1, 5 * MINUTE_IN_SECONDS );
			return $aus;
		}
		foreach ( (array) ( $a['json']['warennummern'] ?? array() ) as $w ) {
			$nummer = is_array( $w ) ? self::warennummer_bereinigen( (string) ( $w['warennummer'] ?? '' ) ) : '';
			if ( 8 === strlen( $nummer ) ) {
				$aus['warennummern'][] = array(
					'warennummer' => $nummer,
					'einheit'     => preg_match( '/^[A-Z0-9_]{1,20}$/', (string) ( $w['einheit'] ?? '' ) ) ? (string) $w['einheit'] : '',
					// Plugin-Meldungen (Bernd 02.12.2026): eine Nummer, die es im Zolltarif nicht gibt, schon vor dem Senden nennen
					'gueltig'     => false !== ( $w['gueltig'] ?? true ),
				);
			}
		}
		foreach ( (array) ( $a['json']['vorschlaege'] ?? array() ) as $v ) {
			$aus['vorschlaege'][] = array(
				'inhalt'     => is_array( $v ) ? self::masse_bereinigen( (string) ( $v['inhalt_liter'] ?? '' ) ) : '',
				'alkohol'    => is_array( $v ) ? self::alkohol_bereinigen( (string) ( $v['alkohol_vol'] ?? '' ) ) : '',
				'eigenmasse' => is_array( $v ) ? self::masse_bereinigen( (string) ( $v['eigenmasse_kg'] ?? '' ) ) : '',
			);
		}
		return $aus;
	}

	/**
	 * Vorschläge für Produkte und Varianten mit Liter bzw. Liter reinen Alkohols, nur für Felder, die (auch mit Vererbung vom
	 * Elternprodukt) leer sind: Inhalt, Alkoholgehalt (nur bei Liter reinen Alkohols) und die aus dem Inhalt geschätzte
	 * Eigenmasse. Je Text und Inhalt einen Tag gemerkt; was fehlt, in Stapeln zu höchstens 100 über POST /produktangaben.
	 *
	 * @param array $produkte Liste aus (WC_Product, Einheit der geltenden Warennummer).
	 * @return array<int,array{inhalt:string,alkohol:string,eigenmasse:string}> Produkt-ID => nur vorgeschlagene Felder; ohne
	 *                                                                         Vorschlag fehlt die ID.
	 */
	public static function vorschlaege( array $produkte ): array {
		$fragen = array();
		foreach ( $produkte as $eintrag ) {
			list( $p, $einheit ) = $eintrag;
			if ( ! $p instanceof WC_Product || ! in_array( $einheit, array( self::LITER, self::LITER_ALKOHOL ), true ) ) {
				continue;
			}
			$w = self::geltend( $p );
			if ( '' !== $w['inhalt'] && ( '' !== $w['alkohol'] || self::LITER_ALKOHOL !== $einheit ) && '' !== $w['eigenmasse'] ) {
				continue;
			}
			$text     = Zoll_Agency_Produkt::produkt_text( $p );
			$fragen[] = array( $p, $einheit, $w, $text, md5( $text . '|' . $w['inhalt'] ) );
		}
		$gemerkt = array();
		$offen   = array();
		foreach ( $fragen as $f ) {
			$v = get_transient( self::VORSCHLAG . $f[4] );
			if ( is_array( $v ) ) {
				$gemerkt[ $f[4] ] = $v;
			} else {
				$offen[ $f[4] ] = $f;
			}
		}
		foreach ( array_chunk( array_values( $offen ), 100 ) as $stapel ) {
			$antwort = self::produktangaben(
				array(),
				array_column( $stapel, 3 ),
				array_map(
					static function ( $f ) {
						return $f[2]['inhalt'];
					},
					$stapel
				)
			)['vorschlaege'];
			foreach ( $stapel as $i => $f ) {
				if ( isset( $antwort[ $i ] ) ) {
					$gemerkt[ $f[4] ] = $antwort[ $i ];
					set_transient( self::VORSCHLAG . $f[4], $antwort[ $i ], DAY_IN_SECONDS );
				}
			}
		}
		$aus = array();
		foreach ( $fragen as $f ) {
			list( $p, $einheit, $w ) = $f;
			$v = $gemerkt[ $f[4] ] ?? null;
			if ( ! is_array( $v ) ) {
				continue;
			}
			$vorschlag = array();
			if ( '' === $w['inhalt'] && '' !== (string) ( $v['inhalt'] ?? '' ) ) {
				$vorschlag['inhalt'] = (string) $v['inhalt'];
			}
			if ( self::LITER_ALKOHOL === $einheit && '' === $w['alkohol'] && '' !== (string) ( $v['alkohol'] ?? '' ) ) {
				$vorschlag['alkohol'] = (string) $v['alkohol'];
			}
			// die Eigenmasse nur zum Inhalt, der dann gilt (eigener oder vorgeschlagener)
			if ( '' === $w['eigenmasse'] && '' !== (string) ( $v['eigenmasse'] ?? '' ) && ( '' !== $w['inhalt'] || isset( $vorschlag['inhalt'] ) ) ) {
				$vorschlag['eigenmasse'] = (string) $v['eigenmasse'];
			}
			if ( $vorschlag ) {
				$aus[ $p->get_id() ] = $vorschlag;
			}
		}
		return $aus;
	}

	/**
	 * Einen Vorschlag ins Produkt bzw. die Variante schreiben, nur in Felder, die leer sind (auch nicht vom Elternprodukt
	 * geerbt); nie überschreiben. Die Eigenmasse wird als geschätzt markiert.
	 *
	 * @param WC_Product $p         Produkt oder Variante.
	 * @param array      $vorschlag inhalt, alkohol, eigenmasse (aus ``vorschlaege``).
	 * @return string[] Die geschriebenen Felder.
	 */
	public static function uebernehmen( WC_Product $p, array $vorschlag ): array {
		$w       = self::geltend( $p );
		$felder  = array(
			'inhalt'     => array( self::INHALT, 'masse_bereinigen' ),
			'alkohol'    => array( self::ALKOHOL, 'alkohol_bereinigen' ),
			'eigenmasse' => array( self::EIGENMASSE, 'masse_bereinigen' ),
		);
		$gesetzt = array();
		foreach ( $felder as $name => $feld ) {
			$wert = call_user_func( array( __CLASS__, $feld[1] ), (string) ( $vorschlag[ $name ] ?? '' ) );
			if ( '' === $wert || '' !== $w[ $name ] || '' !== (string) $p->get_meta( $feld[0] ) ) {
				continue;
			}
			$p->update_meta_data( $feld[0], $wert );
			if ( 'eigenmasse' === $name ) {
				$p->update_meta_data( self::GESCHAETZT, $wert );
			}
			$gesetzt[] = $name;
		}
		if ( $gesetzt ) {
			$p->save();
		}
		return $gesetzt;
	}

	/**
	 * Ein Vorschlag als kurzer Text, etwa „0,7 l, 45 % vol, Eigenmasse geschätzt 0,7 kg“.
	 *
	 * @param array $vorschlag inhalt, alkohol, eigenmasse.
	 */
	public static function vorschlag_text( array $vorschlag ): string {
		$zahl  = array( self::class, 'zahl_text' );
		$teile = array();
		if ( ! empty( $vorschlag['inhalt'] ) ) {
			/* translators: %s: Inhalt in Litern */
			$teile[] = sprintf( __( '%s l', 'zoll-agency' ), $zahl( (string) $vorschlag['inhalt'] ) );
		}
		if ( isset( $vorschlag['alkohol'] ) && '' !== (string) $vorschlag['alkohol'] ) {
			/* translators: %s: Alkoholgehalt */
			$teile[] = sprintf( __( '%s %% vol', 'zoll-agency' ), $zahl( (string) $vorschlag['alkohol'] ) );
		}
		if ( ! empty( $vorschlag['eigenmasse'] ) ) {
			/* translators: %s: Eigenmasse in kg */
			$teile[] = sprintf( __( 'Gewicht ohne Verpackung geschätzt %s kg', 'zoll-agency' ), $zahl( (string) $vorschlag['eigenmasse'] ) );
		}
		return implode( ', ', $teile );
	}

	/**
	 * Was für die Menge in der Maßeinheit am Produkt fehlt (Namen der Felder im Reiter „Zoll“).
	 *
	 * @param array  $w       Angaben (geltend).
	 * @param string $einheit L oder L_ALC_100PCT.
	 * @return string[]
	 */
	public static function getraenk_fehlt( array $w, string $einheit ): array {
		$fehlt = array();
		if ( in_array( $einheit, array( self::LITER, self::LITER_ALKOHOL ), true ) && '' === $w['inhalt'] ) {
			$fehlt[] = __( 'Inhalt je Stück (Liter)', 'zoll-agency' );
		}
		if ( self::LITER_ALKOHOL === $einheit && '' === $w['alkohol'] ) {
			$fehlt[] = __( 'Alkoholgehalt (% vol)', 'zoll-agency' );
		}
		return $fehlt;
	}

	/**
	 * Menge der ganzen Position in der Maßeinheit der Warennummer: Liter = Stück × Inhalt; Liter reiner Alkohol = Liter ×
	 * % vol ÷ 100. Höchstens 6 Nachkommastellen, ohne Nullen am Ende; leer, wenn etwas fehlt oder die Einheit eine
	 * andere ist.
	 *
	 * @param array  $w       Angaben (geltend).
	 * @param float  $menge   Stückzahl.
	 * @param string $einheit Einheit der Warennummer.
	 */
	public static function menge_besonders( array $w, float $menge, string $einheit ): string {
		if ( self::getraenk_fehlt( $w, $einheit ) || ! in_array( $einheit, array( self::LITER, self::LITER_ALKOHOL ), true ) ) {
			return '';
		}
		$liter = $menge * (float) $w['inhalt'];
		$wert  = self::LITER_ALKOHOL === $einheit ? $liter * (float) $w['alkohol'] / 100 : $liter;
		$text  = rtrim( rtrim( number_format( $wert, 6, '.', '' ), '0' ), '.' );
		return (float) $text > 0 ? $text : '';
	}
}
