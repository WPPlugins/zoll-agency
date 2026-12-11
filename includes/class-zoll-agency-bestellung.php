<?php
/**
 * Kasten „Zoll.Agency“ an der Bestellung (Lieferland außerhalb der EU): Ausfuhranmeldung anlegen, Rückfragen,
 * verbindlich erzeugen, Datei und Positionsliste herunterladen.
 *
 * Der Stand der Anmeldung liegt an der Bestellung (Meta _zoll_agency_anmeldung, HPOS über WC_Order). Die Dateien
 * bleiben bei zoll.agency und werden bei jedem Herunterladen über den Server geholt und durchgereicht: Der Schlüssel
 * erreicht nie den Browser, und im Shop liegt keine Zolldatei offen im Upload-Ordner.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Ausfuhranmeldung an der Bestellung.
 */
class Zoll_Agency_Bestellung {

	const META      = '_zoll_agency_anmeldung';
	const FIRMA     = '_zoll_agency_empfaenger_firma'; // ja/nein, im Kasten für diese Bestellung beantwortet
	const GEWICHT_OK = '_zoll_agency_gewicht_ok'; // F9: Posten-ID => bestätigtes Gewicht (Reiter Versand, wie gespeichert)
	const ROH_VIELFACH     = 10; // F9: Gewicht mit Verpackung mindestens so viel mal das ohne Verpackung …
	const ROH_AB_JE_STUECK = 2.0; // … und über so viel kg je Stück
	const AKTION    = 'zoll_agency_bestellung';
	const DATEI     = 'zoll_agency_datei';
	const MELDUNG   = 'zoll_agency_meldung_';
	const SCHRITTE  = array( 'anlegen', 'pruefen', 'erzeugen', 'vorschlag', 'einstellung' );
	const FORMATE   = array( 'datei', 'csv', 'xlsx' );
	const POSITIONEN_HOECHSTENS = 99;

	/**
	 * Haken setzen.
	 */
	public static function starten(): void {
		add_action( 'add_meta_boxes', array( __CLASS__, 'kasten_anmelden' ), 30, 2 );
		add_action( 'admin_post_' . self::AKTION, array( __CLASS__, 'schritt' ) );
		add_action( 'admin_post_' . self::DATEI, array( __CLASS__, 'herunterladen' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'skript' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'reiter_skript' ) );
	}

	// -- Anzeige -------------------------------------------------------------------------------------------------

	/**
	 * Bestellung aus dem Objekt des Bildschirms (Beitrag bei alter Ablage, WC_Order bei HPOS).
	 *
	 * @param mixed $objekt WP_Post oder WC_Order.
	 */
	private static function bestellung_aus( $objekt ): ?WC_Order {
		if ( $objekt instanceof WC_Order ) {
			return $objekt;
		}
		if ( $objekt instanceof WP_Post ) {
			$o = wc_get_order( $objekt->ID );
			return $o instanceof WC_Order ? $o : null;
		}
		return null;
	}

	/**
	 * Lieferland (sonst Rechnungsland) in Großbuchstaben.
	 *
	 * @param WC_Order $o Bestellung.
	 */
	public static function lieferland( WC_Order $o ): string {
		return strtoupper( (string) ( $o->get_shipping_country() ? $o->get_shipping_country() : $o->get_billing_country() ) );
	}

	/**
	 * Gebiete mit eigener Zollregel, die WooCommerce als Teil eines EU-Landes oder Großbritanniens führt, nach Land und
	 * Anfang der Postleitzahl (Plugin-QA, Bernd 01.12.2026; wie zoll.agency in fach/richtung.py und fach/laender.toml):
	 * Code, den zoll.agency dafür nimmt, und Name für den Kasten.
	 */
	const GEBIETE = array(
		'DE' => array(
			'78266' => array( 'CH', 'Büsingen am Hochrhein (Zollgebiet der Schweiz)' ),
			'27498' => array( 'XH', 'Helgoland' ),
		),
		'ES' => array(
			'35' => array( 'IC', 'Kanarische Inseln' ),
			'38' => array( 'IC', 'Kanarische Inseln' ),
			'51' => array( 'XC', 'Ceuta' ),
			'52' => array( 'XL', 'Melilla' ),
		),
		'GB' => array(
			'BT' => array( 'XI', 'Nordirland' ),
		),
	);

	/**
	 * Gebiete in äußerster Randlage, die WooCommerce als eigene Länder außerhalb der EU führt (Plugin-Meldungen, Bernd
	 * 02.12.2026: „Lieferung nach Réunion (außerhalb der EU)“ stimmte nicht). Sie gehören zur EU, aber nicht zu ihrem
	 * Mehrwertsteuergebiet (Art. 6 MwStSystRL).
	 */
	const AEUSSERSTE = array( 'GP', 'MQ', 'GF', 'RE', 'YT', 'MF' );

	/**
	 * Wohin die Ware zollrechtlich geht: das Lieferland, bei Büsingen, Helgoland, Kanaren, Ceuta, Melilla und Nordirland
	 * der Code des Gebiets (CH, XH, IC, XC, XL, XI). Dazu der Name, wenn es ein solches Gebiet ist, sonst leer.
	 *
	 * @param WC_Order $o Bestellung.
	 * @return array{0:string,1:string}
	 */
	public static function zielgebiet( WC_Order $o ): array {
		$land = self::lieferland( $o );
		$plz  = strtoupper( str_replace( ' ', '', (string) ( '' !== (string) $o->get_shipping_country() ? $o->get_shipping_postcode() : $o->get_billing_postcode() ) ) );
		foreach ( self::GEBIETE[ $land ] ?? array() as $anfang => $gebiet ) {
			if ( '' !== $plz && 0 === strpos( $plz, (string) $anfang ) ) {
				return $gebiet;
			}
		}
		return array( $land, '' );
	}

	/**
	 * Ob die Ware das Zollgebiet oder das Steuergebiet der EU verlässt: Lieferland außerhalb der EU (Liste der
	 * Mitgliedstaaten aus WooCommerce) oder eines der Gebiete aus GEBIETE.
	 *
	 * @param WC_Order $o Bestellung.
	 */
	public static function ausserhalb_der_eu( WC_Order $o ): bool {
		$land = self::zielgebiet( $o )[0];
		return '' !== $land && ! in_array( $land, WC()->countries->get_european_union_countries(), true );
	}

	/**
	 * Kasten nur an Bestellungen mit Lieferland außerhalb der EU.
	 *
	 * @param string $bildschirm Bildschirm.
	 * @param mixed  $objekt     Beitrag oder Bestellung.
	 */
	public static function kasten_anmelden( $bildschirm, $objekt = null ): void {
		if ( ! current_user_can( Zoll_Agency_Einstellungen::RECHT ) ) {
			return;
		}
		$ziel = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		if ( $bildschirm !== $ziel && 'shop_order' !== $bildschirm ) {
			return;
		}
		$o = self::bestellung_aus( $objekt );
		// Plugin-Befunde2 (Bernd 02.12.2026, B14): ganz ohne Lieferland (auch ohne Rechnungsland) ein kleiner Hinweis, wenn
		// es Artikel gibt; sonst nur außerhalb der EU
		if ( ! $o || ! ( self::ausserhalb_der_eu( $o ) || ( '' === self::lieferland( $o ) && $o->get_items() ) ) ) {
			return;
		}
		add_meta_box( 'zoll-agency-bestellung', __( 'Zoll.Agency', 'zoll-agency' ), array( __CLASS__, 'kasten' ), $bildschirm, 'side', 'high' );
	}

	/**
	 * Nächster Werktag (Montag bis Freitag) in der Zeitzone der Website als JJJJ-MM-TT.
	 */
	public static function naechster_werktag(): string {
		$tag = new DateTimeImmutable( 'tomorrow', wp_timezone() );
		while ( (int) $tag->format( 'N' ) >= 6 ) {
			$tag = $tag->modify( '+1 day' );
		}
		return $tag->format( 'Y-m-d' );
	}

	/**
	 * Inhalt des Kastens.
	 *
	 * @param mixed $objekt Beitrag oder Bestellung.
	 */
	public static function kasten( $objekt ): void {
		$o = self::bestellung_aus( $objekt );
		if ( ! $o ) {
			return;
		}
		$stand   = $o->get_meta( self::META );
		$stand   = is_array( $stand ) ? $stand : array();
		$zustand = (string) ( $stand['zustand'] ?? '' );
		$meldung = get_transient( self::MELDUNG . get_current_user_id() . '_' . $o->get_id() );
		$laender = WC()->countries->get_countries();
		list( $land, $gebiet ) = self::zielgebiet( $o );
		echo '<div id="zoll-agency-kasten" data-zustand="' . esc_attr( '' === $zustand ? 'neu' : $zustand ) . '">';
		if ( '' === $land ) {
			echo '<p class="description" id="zoll-agency-ohne-land">' . esc_html__( 'Kein Lieferland angegeben – ob eine Ausfuhranmeldung nötig ist, zeigt sich, sobald die Lieferadresse eingetragen ist.', 'zoll-agency' ) . '</p></div>';
			return;
		}
		printf(
			'<p id="zoll-agency-ziel">%s</p>',
			esc_html(
				'' !== $gebiet
					/* translators: %s: Gebiet, etwa Kanarische Inseln */
					? sprintf( __( 'Lieferung nach %s: eigene Zollregeln.', 'zoll-agency' ), $gebiet )
					/* translators: %s: Land */
					: ( in_array( $land, self::AEUSSERSTE, true )
						/* translators: %s: Gebiet, etwa Réunion */
						? sprintf( __( 'Lieferung nach %s: gehört zur EU, aber nicht zu ihrem Gebiet für die Mehrwertsteuer.', 'zoll-agency' ), $laender[ $land ] ?? $land )
						/* translators: %s: Land */
						: sprintf( __( 'Lieferung nach %s (außerhalb der EU).', 'zoll-agency' ), $laender[ $land ] ?? $land ) )
			)
		);
		if ( is_array( $meldung ) ) {
			delete_transient( self::MELDUNG . get_current_user_id() . '_' . $o->get_id() );
			self::meldung_zeigen( $meldung );
		}
		// Plugin-Meldungen (Bernd 02.12.2026): erst nach dem Klick hieß es „keine Artikel, die versendet werden“;
		// Plugin-Befunde2 (B15): vor allem anderen, ohne Knopf und ohne Packtag, auch ohne Schlüssel
		if ( '' === $zustand && ! self::posten( $o ) ) {
			echo '<p id="zoll-agency-nichts-zu-versenden">' . esc_html( self::nur_ohne_versand() ) . '</p></div>';
			return;
		}
		if ( ! Zoll_Agency_Api::hat_schluessel() ) {
			echo '<p id="zoll-agency-ohne-schluessel">';
			printf(
				/* translators: 1: Link zum Konto, 2: Link zu den Einstellungen */
				wp_kses_post( __( 'Für Ausfuhranmeldungen braucht der Shop einen Registrierungsschlüssel. <a href="%1$s" target="_blank" rel="noopener">Schlüssel bei zoll.agency anlegen</a> und unter <a href="%2$s">Einstellungen › Zoll.Agency</a> eintragen. Danach steht hier „Ausfuhranmeldung erstellen“.', 'zoll-agency' ) ),
				esc_url( Zoll_Agency_Api::link( '/konto/schluessel' ) ),
				esc_url( Zoll_Agency_Einstellungen::adresse_der_seite() )
			);
			echo '</p></div>';
			return;
		}
		$nonce = wp_create_nonce( self::AKTION . '_' . $o->get_id() );
		echo '<div id="zoll-agency-daten" data-bestellung="' . esc_attr( (string) $o->get_id() ) . '" data-nonce="' . esc_attr( $nonce ) . '"></div>';
		// Plugin-Befunde2 (Bernd 02.12.2026, B12): solange zoll.agency den Schlüssel abweist, gelten die Rückfragen der letzten
		// Prüfung nicht als geprüft; statt ihrer der Weg zum richtigen Schlüssel
		if ( Zoll_Agency_Api::schluessel_abgewiesen() && 'erzeugt' !== $zustand ) {
			if ( ! is_array( $meldung ) || 'schluessel' !== ( $meldung['quelle'] ?? '' ) ) {
				echo '<div id="zoll-agency-schluessel-abgewiesen" style="border-left:4px solid #b32d2e;padding:4px 8px;margin:8px 0;background:#f6f7f7;"><p>' . esc_html__( 'zoll.agency hat den Registrierungsschlüssel dieses Shops nicht angenommen (unbekannt oder gesperrt). Tragen Sie unter Einstellungen › Zoll.Agency den richtigen Schlüssel ein; einen neuen legen Sie im Konto bei zoll.agency an. Ist er dort wieder freigegeben, klicken Sie in den Einstellungen „Verbindung prüfen“. Bis dahin sendet der Shop nichts.', 'zoll-agency' ) . '</p>';
				echo '<p><a id="zoll-agency-schluessel-einstellungen" href="' . esc_url( Zoll_Agency_Einstellungen::adresse_der_seite() ) . '">' . esc_html__( 'Einstellungen › Zoll.Agency öffnen (Schlüssel eintragen)', 'zoll-agency' ) . '</a><br />';
				echo '<a href="' . esc_url( Zoll_Agency_Api::link( '/konto/schluessel' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Registrierungsschlüssel im Konto anlegen', 'zoll-agency' ) . '</a></p></div>';
			}
			if ( in_array( $zustand, array( 'rueckfrage', 'bereit' ), true ) ) {
				echo '<p class="description" id="zoll-agency-nicht-geprueft">' . esc_html__( 'Die offenen Angaben der letzten Prüfung sind ausgeblendet: Sie sind nicht geprüft, solange der Schlüssel nicht angenommen ist. Mit dem richtigen Schlüssel steht hier wieder „Erneut prüfen“.', 'zoll-agency' ) . '</p>';
			}
			echo '</div>';
			return;
		}

		// Plugin-QA (Bernd 01.12.2026): nach „Ausfuhranmeldung erstellen“ geänderte Bestellung (Menge, Artikel, Anschrift)
		$geaendert = self::geaendert( $o, $stand );
		if ( $geaendert && in_array( $zustand, array( 'rueckfrage', 'bereit' ), true ) ) {
			echo '<p id="zoll-agency-geaendert" style="border-left:4px solid #996800;padding:4px 8px;background:#f6f7f7;">' . esc_html__( 'Die Bestellung wurde seit der letzten Prüfung geändert (Artikel, Mengen, Preise, Zollangaben oder Empfänger). „Erneut prüfen“ übernimmt die Änderung; erst danach können Sie erzeugen.', 'zoll-agency' ) . '</p>';
		}
		switch ( $zustand ) {
			case 'rueckfrage':
				$vorab = self::vorab_hinweise( $o, true, (array) ( $stand['rueckfragen'] ?? array() ) );
				self::packtag_feld( $stand, self::rueckfragen_zeigen( $o, $stand ) );
				self::knopf( 'pruefen', __( 'Erneut prüfen', 'zoll-agency' ), 'button', self::inhalt_nachfrage( $vorab, 'pruefen' ), array_keys( $vorab['gewicht'] ) );
				echo '<p class="description">' . esc_html__( 'Erneut prüfen übernimmt, was Sie inzwischen an Produkten, Bestellung oder Einstellungen ergänzt haben.', 'zoll-agency' ) . '</p>';
				break;
			case 'bereit':
				if ( $geaendert ) {
					self::knopf( 'pruefen', __( 'Erneut prüfen', 'zoll-agency' ), 'button button-primary' );
					break;
				}
				echo '<p><strong>' . esc_html__( 'Bereit zum Erzeugen.', 'zoll-agency' ) . '</strong></p>';
				$vorab = self::vorab_hinweise( $o, true );
				self::preis_zeigen( $stand );
				$frage = self::inhalt_nachfrage( $vorab, 'erzeugen' );
				self::knopf( 'erzeugen', __( 'Verbindlich erzeugen', 'zoll-agency' ), 'button button-primary', '' !== $frage ? $frage : __( 'Die Ausfuhranmeldung jetzt verbindlich erzeugen? Sie wird wie angezeigt gebucht.', 'zoll-agency' ) );
				echo ' ';
				self::knopf( 'pruefen', __( 'Erneut prüfen', 'zoll-agency' ), 'button' );
				break;
			case 'erzeugt':
				self::erzeugt_zeigen( $o, $stand );
				if ( $geaendert ) {
					echo '<p id="zoll-agency-geaendert" style="border-left:4px solid #b32d2e;padding:4px 8px;background:#f6f7f7;">' . esc_html__( 'Achtung: Die Bestellung wurde nach dem Erzeugen geändert (Artikel, Mengen, Preise oder Empfänger). Die Datei für das Zollportal enthält noch den Stand beim Erzeugen und passt nicht mehr zur Bestellung.', 'zoll-agency' ) . '</p>';
				}
				break;
			case 'ende':
				$grund = (string) ( $stand['ende']['grund'] ?? '' );
				echo '<p id="zoll-agency-ende">' . esc_html( self::ende_text( $stand, $laender[ $land ] ?? $land ) ) . wp_kses_post( Zoll_Agency_Info::knopf( array( 'ausschluss' => 'sanktionen', 'land_unbekannt' => 'gebiet', 'beschraenkt' => 'beschraenkt' )[ $grund ] ?? '' ) ) . '</p>';
				self::knopf( 'pruefen', __( 'Erneut prüfen', 'zoll-agency' ), 'button' );
				echo '<p class="description">' . esc_html__( '„Erneut prüfen“ hilft nur, wenn Sie inzwischen die Lieferadresse oder die Artikel der Bestellung geändert haben.', 'zoll-agency' ) . '</p>';
				break;
			default:
				$vorab = self::vorab_hinweise( $o );
				self::packtag_feld( $stand );
				self::knopf( 'anlegen', __( 'Ausfuhranmeldung erstellen', 'zoll-agency' ), 'button button-primary', self::inhalt_nachfrage( $vorab, 'anlegen' ), array_keys( $vorab['gewicht'] ) );
				echo '<p class="description">' . esc_html__( 'Sendet Empfänger, Artikel und Ihre Angaben aus den Einstellungen an zoll.agency und prüft sie. Noch nichts wird gebucht.', 'zoll-agency' ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Satz für Bestellungen nur mit Artikeln ohne Versand (Gutscheine, Downloads; B15, Wortlaut Bernd 02.12.2026).
	 */
	private static function nur_ohne_versand(): string {
		return __( 'Keine Ausfuhranmeldung nötig: Die Bestellung enthält nur Artikel ohne Versand.', 'zoll-agency' );
	}

	/**
	 * Warum zoll.agency keine Anmeldung erstellt (Plugin-Meldungen, Bernd 02.12.2026): bei Sanktionsländern und Gebieten
	 * ohne Bestimmungsland mit dem Namen des Landes und dem nächsten Schritt; sonst der Satz von zoll.agency.
	 *
	 * @param array  $stand Stand.
	 * @param string $land  Name des Lieferlands.
	 */
	private static function ende_text( array $stand, string $land ): string {
		$grund = (string) ( $stand['ende']['grund'] ?? '' );
		if ( 'ausschluss' === $grund ) {
			return sprintf(
				/* translators: %s: Land */
				__( 'Nach %s erstellt zoll.agency keine Ausfuhranmeldung: Für dieses Land gelten umfassende Beschränkungen der EU (Sanktionen). Bevor Sie dorthin versenden, fragen Sie Ihr Zollamt, ob und wie das geht.', 'zoll-agency' ),
				$land
			);
		}
		if ( 'land_unbekannt' === $grund ) {
			return sprintf(
				/* translators: %s: Land oder Gebiet */
				__( 'Für %s erstellt zoll.agency keine Ausfuhranmeldung: Das Gebiet steht nicht in der Liste der Länder, für die der Zoll Ausfuhranmeldungen annimmt. Wie Sie dorthin versenden, sagt Ihnen Ihr Zollamt.', 'zoll-agency' ),
				$land
			);
		}
		if ( 'beschraenkt' === $grund ) {
			return __( 'Für mindestens eine Ware dieser Bestellung ist die Ausfuhr verboten oder braucht eine Genehmigung. Solche Ausfuhranmeldungen erstellt zoll.agency nicht über das Plugin; legen Sie sie im Konto bei zoll.agency an.', 'zoll-agency' );
		}
		$text = (string) ( $stand['ende']['text'] ?? '' );
		return '' !== $text ? self::alltag( $text ) : __( 'Für diese Bestellung erstellt zoll.agency keine Ausfuhranmeldung.', 'zoll-agency' );
	}

	/**
	 * Sätze von zoll.agency in den Wörtern des Shops (Sprache der Oberfläche, Bernd 02.12.2026): die Website spricht vom
	 * Feld „in IAA-Plus“, von „Liter reiner Alkohol“ und „TARIC-Daten“, das Plugin vom Zollportal, von Litern Alkohol und
	 * vom Zolltarif.
	 *
	 * @param string $text Satz von zoll.agency.
	 */
	private static function alltag( string $text ): string {
		return str_replace(
			array( 'Zugang zum Zoll-Portal (IAA-Plus)', 'für das Feld in IAA-Plus', 'die IAA-Plus nicht annimmt', 'Zoll-Portal', 'Liter reiner Alkohol', 'Bestimmungsländer', 'Bestimmungsland', 'TARIC-Daten' ),
			array( 'Zugang zum Zollportal', 'für das Feld im Zollportal', 'die das Zollportal nicht annimmt', 'Zollportal', 'Liter Alkohol', 'Lieferländer', 'Lieferland', 'Daten des Zolltarifs' ),
			$text
		);
	}

	/**
	 * Meldung über dem Kasten (Fehler, Hinweis mit Link).
	 *
	 * @param array $m text, art (fehler|hinweis|ok), link, link_text, felder.
	 */
	private static function meldung_zeigen( array $m ): void {
		$farbe = array(
			'fehler'  => '#b32d2e',
			'hinweis' => '#996800',
			'ok'      => '#007017',
		);
		$art   = (string) ( $m['art'] ?? 'fehler' );
		echo '<div id="zoll-agency-meldung" class="zoll-agency-' . esc_attr( $art ) . '" style="border-left:4px solid ' . esc_attr( $farbe[ $art ] ?? '#b32d2e' ) . ';padding:4px 8px;margin:8px 0;background:#f6f7f7;">';
		echo '<p>' . esc_html( (string) ( $m['text'] ?? '' ) ) . '</p>';
		if ( ! empty( $m['felder'] ) && is_array( $m['felder'] ) ) {
			echo '<ul style="list-style:disc;margin-left:1.2em;">';
			foreach ( $m['felder'] as $f ) {
				// Plugin-Prüfung 0.1.7 (F2): je Feld ein Satz, was nicht stimmt, und der Weg dorthin
				$f = is_array( $f ) ? $f : array( 'text' => (string) $f );
				echo '<li>' . esc_html( (string) ( $f['text'] ?? '' ) );
				if ( ! empty( $f['link'] ) ) {
					echo ' <a class="zoll-agency-feld-link" href="' . esc_url( (string) $f['link'] ) . '"' . ( ! empty( $f['neu'] ) ? ' target="_blank"' : '' ) . '>' . esc_html( (string) ( $f['link_text'] ?? '' ) ) . '</a>';
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		if ( ! empty( $m['nachher'] ) ) {
			echo '<p>' . esc_html( (string) $m['nachher'] ) . '</p>';
		}
		if ( ! empty( $m['link'] ) ) {
			echo '<p><a id="zoll-agency-meldung-link" href="' . esc_url( (string) $m['link'] ) . '" target="_blank" rel="noopener">' . esc_html( (string) ( $m['link_text'] ?? $m['link'] ) ) . '</a></p>';
		}
		// Plugin-Befunde2 (B12): beim abgewiesenen Schlüssel auch der Weg in die Einstellungen (im selben Fenster)
		if ( ! empty( $m['link2'] ) ) {
			echo '<p><a id="zoll-agency-meldung-link2" href="' . esc_url( (string) $m['link2'] ) . '">' . esc_html( (string) ( $m['link2_text'] ?? $m['link2'] ) ) . '</a></p>';
		}
		echo '</div>';
	}

	/**
	 * Was vor dem Senden schon auffällt: Produkte ohne Warennummer, Ursprung, Eigenmasse, bei Getränken ohne Inhalt oder
	 * Alkoholgehalt, und Eigenmasse über dem Gewicht im Reiter Versand, je Produkt mit Link auf den Reiter „Zoll“.
	 *
	 * @param WC_Order $o           Bestellung.
	 * @param bool     $nur_eigene  Nur, was zoll.agency nicht selbst prüft (mit Anmeldung).
	 * @param array    $rueckfragen Rückfragen von zoll.agency (Stand), damit nichts doppelt dasteht.
	 * @return array{inhalt:string[],gewicht:array<int,string>} Nachfrage vor dem Senden: Namen der Artikel mit einem Inhalt
	 *         je Stück ab 100 Litern (Plugin-Befunde2, B5) und, je Posten-ID, mit einem Gewicht mit Verpackung ab dem
	 *         Zehnfachen (F9).
	 */
	private static function vorab_hinweise( WC_Order $o, bool $nur_eigene = false, array $rueckfragen = array() ): array {
		$sehr_viel = array();
		$schwer    = array();
		$gefragt   = array();
		$gewogen   = array();
		foreach ( $rueckfragen as $r ) {
			// Plugin-Befunde2 (B5): fragt zoll.agency selbst nach den Litern je Stück, steht der Satz nur einmal da
			if ( is_array( $r ) && preg_match( '/^positionen\.(\d+)\.menge_besonders$/', (string) ( $r['feld'] ?? '' ), $m ) && 0 === strpos( (string) ( $r['grund'] ?? '' ), 'inhalt_' ) ) {
				$gefragt[ (int) $m[1] ] = true;
			}
			// F9: ebenso beim Gewicht
			if ( is_array( $r ) && preg_match( '/^positionen\.(\d+)\.rohmasse$/', (string) ( $r['feld'] ?? '' ), $m ) && 'rohmasse_vielfach' === ( $r['grund'] ?? '' ) ) {
				$gewogen[ (int) $m[1] ] = true;
			}
		}
		$fehlt      = array();
		$zu_pruefen = array();
		$einheiten  = self::einheiten( $o );
		$vorschlaege = $nur_eigene ? array() : self::vorschlaege( $o );
		$getraenke   = false;
		foreach ( self::posten( $o ) as $nr => $posten ) {
			list( , $item, , $p ) = $posten;
			$w   = $p ? Zoll_Agency_Felder::geltend( $p ) : Zoll_Agency_Felder::leer();
			$was    = array();
			$pruefen = array();
			$nummer  = substr( $w['warennummer'], 0, 8 );
			// Sprache der Oberfläche (Bernd 02.12.2026): je Feld der Info-Knopf „i“ mit dem Zollbegriff; Zeilen als HTML
			if ( '' === $w['warennummer'] ) {
				$was[] = esc_html__( 'Warennummer', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'warennummer' );
			} elseif ( strlen( $w['warennummer'] ) < 8 ) {
				// Plugin-Meldungen (Bernd 02.12.2026): „Warennummer“ fehlte, obwohl „4901“ eingetragen war
				$was[] = esc_html(
					sprintf(
						/* translators: 1: Warennummer, 2: Zahl der Ziffern */
						_n( 'Warennummer (eingetragen ist „%1$s“ mit %2$d Ziffer; nötig sind 8)', 'Warennummer (eingetragen ist „%1$s“ mit %2$d Ziffern; nötig sind 8)', strlen( $w['warennummer'] ), 'zoll-agency' ),
						$w['warennummer'],
						strlen( $w['warennummer'] )
					)
				) . Zoll_Agency_Info::knopf( 'warennummer' );
			} elseif ( ! Zoll_Agency_Felder::gueltig( $nummer ) ) {
				$pruefen['nummer'] = esc_html(
					sprintf(
						/* translators: %s: Warennummer, etwa 1234 56 78 */
						__( 'Die Warennummer %s gibt es im aktuellen Zolltarif nicht (vertippt oder veraltet). Die passende finden Sie im Reiter „Zoll“ mit „Warennummer suchen“.', 'zoll-agency' ),
						self::nummer_lesbar( $nummer )
					)
				) . Zoll_Agency_Info::knopf( 'warennummer' );
			}
			if ( '' === $w['ursprung'] ) {
				$was[] = esc_html__( 'Ursprungsland', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'ursprung' );
			}
			if ( '' === $w['eigenmasse'] ) {
				$was[] = esc_html__( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'eigenmasse' );
			} elseif ( $p && (float) $p->get_weight() > 0 && (float) $w['eigenmasse'] > (float) wc_get_weight( (float) $p->get_weight(), 'kg' ) ) {
				$pruefen['masse'] = esc_html( self::masse_satz( $p, (float) $w['eigenmasse'] ) ) . Zoll_Agency_Info::knopf( 'gewicht' );
			} elseif ( $p && self::gewicht_vielfach( $p, (float) $w['eigenmasse'] ) && ! self::gewicht_bestaetigt( $o, (int) $posten[0], $p ) ) {
				// Plugin-Prüfung 0.1.7 (F9, Bernd 02.12.2026): „0,75“ im Gewicht eines Shops, der mit Punkt rechnet, ist 75 kg
				$schwer[ (int) $posten[0] ] = $item->get_name();
				if ( empty( $gewogen[ $nr ] ) ) {
					$pruefen['vielfach'] = esc_html( self::vielfach_satz( $p, (float) $w['eigenmasse'] ) ) . Zoll_Agency_Info::knopf( 'gewicht' );
				}
			}
			// Plugin-Meldungen (Bernd 02.12.2026): „700“ (ml) im Feld „Inhalt je Stück (Liter)“ ging als 2.100 Liter durch
			if ( '' !== $w['inhalt'] && (float) $w['inhalt'] >= Zoll_Agency_Felder::INHALT_SEHR_VIEL ) {
				$sehr_viel[] = $item->get_name();
				if ( empty( $gefragt[ $nr ] ) ) {
					$pruefen['inhalt'] = esc_html( self::inhalt_satz( (float) $w['inhalt'] ) ) . Zoll_Agency_Info::knopf( 'inhalt' );
				}
			}
			// Plugin-Liter (Bernd 01.12.2026): Wein, Bier (Liter) und Spirituosen (Liter reiner Alkohol)
			$getraenk = Zoll_Agency_Felder::getraenk_fehlt( $w, $einheiten[ $nummer ] ?? '' );
			$getraenke = $getraenke || $getraenk;
			foreach ( $getraenk as $feld ) {
				$was[] = esc_html( $feld ) . Zoll_Agency_Info::knopf( __( 'Alkoholgehalt (% vol)', 'zoll-agency' ) === $feld ? 'alkohol' : 'inhalt' );
			}
			if ( $was && ! $nur_eigene ) {
				$fehlt[] = array( esc_html( $item->get_name() ) . ': ' . implode( ', ', $was ), $p, $p ? ( $vorschlaege[ $p->get_id() ] ?? array() ) : array() );
			}
			// Plugin-Pflege (Bernd 01.12.2026): eine aus dem Inhalt geschätzte Eigenmasse bleibt sichtbar, bis sie gewogen ist
			if ( $p && '' !== $w['eigenmasse'] && self::eigenmasse_geschaetzt( $p ) ) {
				$pruefen['geschaetzt'] = esc_html(
					sprintf(
						/* translators: %s: Gewicht ohne Verpackung in kg */
						__( 'Gewicht ohne Verpackung je Stück (%s kg) ist aus dem Inhalt geschätzt. Bitte ein Stück ohne Flasche wiegen und den Wert im Reiter „Zoll“ eintragen.', 'zoll-agency' ),
						self::zahl_text( (float) $w['eigenmasse'] )
					)
				) . Zoll_Agency_Info::knopf( 'eigenmasse' );
			}
			// Mit Anmeldung fragt zoll.agency nach Warennummer und Gewicht selbst; was es nicht prüft, steht weiter hier
			if ( $nur_eigene ) {
				$pruefen = array_intersect_key( $pruefen, array_flip( array( 'inhalt', 'geschaetzt', 'vielfach' ) ) );
			}
			foreach ( $pruefen as $art => $satz ) {
				// F9: das Gewicht mit Verpackung steht im Reiter Versand
				$zu_pruefen[] = array( esc_html( $item->get_name() ) . ': ' . $satz, $p, array(), 'vielfach' === $art ? 'versand' : 'zoll' );
			}
		}
		// Plugin-Befunde2 (B9): fehlender Absender schon vor dem Senden
		$absender = $nur_eigene ? array() : self::absender_vorab();
		if ( $absender ) {
			echo '<div id="zoll-agency-vorab-absender"><p class="description">' . esc_html__( 'Ihr Unternehmen (Absender), Einstellungen › Zoll.Agency:', 'zoll-agency' ) . '</p><ul style="list-style:disc;margin-left:1.2em;">';
			foreach ( $absender as $art => $zeile ) {
				echo '<li data-feld="' . esc_attr( $art ) . '">' . esc_html( $zeile ) . ( 'eori' === $art ? wp_kses_post( Zoll_Agency_Info::knopf( 'eori' ) ) : '' );
				if ( 'eori' === $art ) {
					self::eori_links();
				}
				echo '</li>';
			}
			echo '</ul><p><a class="zoll-agency-link" id="zoll-agency-vorab-absender-link" href="' . esc_url( Zoll_Agency_Einstellungen::adresse_der_seite() . '#zoll-agency-absender' ) . '">' . esc_html__( 'In den Einstellungen ergänzen (Absender)', 'zoll-agency' ) . '</a></p></div>';
		}
		// Plugin-Staging (Bernd 01.12.2026): „Am Produkt fehlt“ listete „Eigenmasse größer als Gewicht“; das fehlt nicht.
		// Je Art eine Überschrift
		self::vorab_liste( 'zoll-agency-vorab', __( 'Am Produkt fehlt (Reiter „Zoll“):', 'zoll-agency' ), $fehlt );
		// Plugin-Pflege (Bernd 01.12.2026): bei vielen Getränken alle Vorschläge auf einer Seite
		if ( $getraenke && ! $nur_eigene && Zoll_Agency_Getraenke::an() && current_user_can( Zoll_Agency_Getraenke::RECHT ) ) {
			echo '<p class="description" id="zoll-agency-getraenke-link"><a href="' . esc_url( Zoll_Agency_Getraenke::adresse() ) . '" target="_blank">' . esc_html__( 'Getränkeangaben aller Produkte auf einmal übernehmen', 'zoll-agency' ) . '</a></p>';
		}
		self::vorab_liste( 'zoll-agency-vorab-pruefen', __( 'Am Produkt zu prüfen:', 'zoll-agency' ), $zu_pruefen );
		return array(
			'inhalt'  => $sehr_viel,
			'gewicht' => $schwer,
		);
	}

	/**
	 * Gewicht mit Verpackung (Reiter Versand) mindestens das Zehnfache des Gewichts ohne Verpackung und über 2 kg je Stück
	 * (Plugin-Prüfung 0.1.7, F9): meist fehlt ein Komma oder Punkt.
	 *
	 * @param WC_Product $p     Produkt oder Variante.
	 * @param float      $eigen Gewicht ohne Verpackung je Stück in kg.
	 */
	public static function gewicht_vielfach( WC_Product $p, float $eigen ): bool {
		$roh = (float) wc_get_weight( (float) $p->get_weight(), 'kg' );
		return $eigen > 0 && $roh > self::ROH_AB_JE_STUECK && $roh >= self::ROH_VIELFACH * $eigen;
	}

	/**
	 * Hat der Händler das Gewicht dieses Postens mit „OK“ in der Nachfrage bzw. „Gewicht stimmt so“ bestätigt (F9)? Gilt,
	 * solange das Gewicht im Reiter Versand dasselbe ist.
	 *
	 * @param WC_Order   $o       Bestellung.
	 * @param int        $item_id Posten.
	 * @param WC_Product $p       Produkt des Postens.
	 */
	private static function gewicht_bestaetigt( WC_Order $o, int $item_id, WC_Product $p ): bool {
		$ok = $o->get_meta( self::GEWICHT_OK );
		return is_array( $ok ) && isset( $ok[ $item_id ] ) && (string) $ok[ $item_id ] === (string) $p->get_weight();
	}

	/**
	 * Satz zu einem Gewicht mit Verpackung ab dem Zehnfachen (F9).
	 *
	 * @param WC_Product $p     Produkt.
	 * @param float      $eigen Gewicht ohne Verpackung je Stück in kg.
	 */
	private static function vielfach_satz( WC_Product $p, float $eigen ): string {
		return sprintf(
			/* translators: 1: Gewicht mit Einheit des Shops, 2: Gewicht ohne Verpackung in kg */
			__( 'Gewicht im Reiter Versand (%1$s) ist mindestens zehnmal so viel wie Gewicht ohne Verpackung je Stück (%2$s kg, Reiter „Zoll“). Oft fehlt ein Komma oder Punkt, etwa 75 statt 0,75.', 'zoll-agency' ),
			self::gewicht_text( $p ),
			self::zahl_text( $eigen )
		);
	}

	/**
	 * Nachfrage vor dem Senden, wenn ein Inhalt je Stück 100 Liter oder mehr ist (Plugin-Befunde2, Bernd 02.12.2026, B5:
	 * „700“ statt „0,7“ ging auf Staging ungefragt als 1.400 Liter an zoll.agency) oder das Gewicht mit Verpackung
	 * mindestens das Zehnfache ist (Plugin-Prüfung 0.1.7, F9: „0,75“ wurde 75 kg). „OK“ bestätigt dieses Gewicht.
	 *
	 * @param array  $vorab   Ergebnis von vorab_hinweise.
	 * @param string $schritt anlegen, pruefen, erzeugen.
	 */
	private static function inhalt_nachfrage( array $vorab, string $schritt ): string {
		$saetze = array();
		if ( ! empty( $vorab['inhalt'] ) ) {
			$saetze[] = sprintf(
				/* translators: %s: Artikelnamen */
				__( 'Bei „%s“ ist der Inhalt je Stück 100 Liter oder mehr (siehe „Am Produkt zu prüfen“). Meist sind Milliliter gemeint, etwa 700 statt 0,7.', 'zoll-agency' ),
				implode( '“, „', array_unique( $vorab['inhalt'] ) )
			);
		}
		if ( ! empty( $vorab['gewicht'] ) ) {
			$saetze[] = sprintf(
				/* translators: %s: Artikelnamen */
				__( 'Bei „%s“ ist das Gewicht im Reiter Versand mindestens zehnmal so viel wie ohne Verpackung (siehe „Am Produkt zu prüfen“). Oft fehlt ein Komma oder Punkt, etwa 75 statt 0,75.', 'zoll-agency' ),
				implode( '“, „', array_unique( $vorab['gewicht'] ) )
			);
		}
		if ( ! $saetze ) {
			return '';
		}
		// B5: beim Inhalt wie bisher; ein Gewicht ab dem Zehnfachen bestätigt „OK“ (F9)
		$frage = 'erzeugen' === $schritt
			? __( 'Trotzdem verbindlich erzeugen? Mit „Abbrechen“ berichtigen Sie es zuerst am Produkt und klicken danach „Erneut prüfen“.', 'zoll-agency' )
			: __( 'Trotzdem an zoll.agency senden? Mit „Abbrechen“ berichtigen Sie es zuerst am Produkt.', 'zoll-agency' );
		return implode( ' ', $saetze ) . ' ' . $frage;
	}

	/**
	 * Satz zu einem Inhalt je Stück von 100 Litern und mehr: meist Milliliter im Feld für Liter.
	 *
	 * @param float $inhalt Inhalt je Stück in Litern.
	 */
	public static function inhalt_satz( float $inhalt ): string {
		return sprintf(
			/* translators: 1: Inhalt in Litern, 2: dieselbe Zahl als Milliliter in Litern */
			__( 'Inhalt je Stück (%1$s Liter) ist sehr viel. Der Inhalt gilt in Litern: Sind %1$s ml gemeint, tragen Sie im Reiter „Zoll“ %2$s ein.', 'zoll-agency' ),
			self::zahl_text( $inhalt ),
			self::zahl_text( $inhalt / 1000 )
		);
	}

	/**
	 * Warennummer zum Lesen: „1234 56 78“.
	 *
	 * @param string $nummer Acht Ziffern.
	 */
	private static function nummer_lesbar( string $nummer ): string {
		return trim( substr( $nummer, 0, 4 ) . ' ' . substr( $nummer, 4, 2 ) . ' ' . substr( $nummer, 6, 2 ) );
	}

	/**
	 * Eine Liste der Vorab-Hinweise mit Überschrift, je Zeile der Link aufs Produkt.
	 *
	 * @param string $id     HTML-Id der Überschrift.
	 * @param string $titel  Überschrift.
	 * @param array  $zeilen (HTML der Zeile, schon maskiert, mit Info-Knöpfen; Produkt oder null; Vorschlag; Reiter).
	 */
	private static function vorab_liste( string $id, string $titel, array $zeilen ): void {
		if ( ! $zeilen ) {
			return;
		}
		echo '<p class="description" id="' . esc_attr( $id ) . '">' . esc_html( $titel ) . '</p><ul style="list-style:disc;margin-left:1.2em;">';
		foreach ( $zeilen as $zeile ) {
			echo '<li>' . wp_kses_post( $zeile[0] );
			if ( $zeile[1] ) {
				echo ' <a class="zoll-agency-produkt-link" href="' . esc_url( self::produkt_link( $zeile[1], $zeile[3] ?? 'zoll' ) ) . '" target="_blank">' . esc_html__( 'Produkt bearbeiten', 'zoll-agency' ) . '</a>';
				self::vorschlag_knopf( $zeile[1], $zeile[2] ?? array() );
			}
			echo '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Vorschläge für die Produkte der Bestellung mit Liter bzw. Liter reinen Alkohols (ein Aufruf, gemerkt).
	 *
	 * @param WC_Order $o Bestellung.
	 * @return array<int,array> Produkt-ID => Vorschlag (``Zoll_Agency_Felder::vorschlaege``).
	 */
	private static function vorschlaege( WC_Order $o ): array {
		$einheiten = self::einheiten( $o );
		$produkte  = array();
		foreach ( self::posten( $o ) as $posten ) {
			if ( $posten[3] ) {
				$produkte[] = array( $posten[3], $einheiten[ substr( Zoll_Agency_Felder::geltend( $posten[3] )['warennummer'], 0, 8 ) ] ?? '' );
			}
		}
		return Zoll_Agency_Felder::vorschlaege( $produkte );
	}

	/**
	 * Knopf „Vorschlag übernehmen (0,7 l, 45 % vol)“ (Plugin-Pflege, Bernd 01.12.2026): schreibt den Vorschlag ins Produkt
	 * bzw. die Variante, nur in leere Felder, ohne das Produkt zu öffnen. Bei einer geschätzten Eigenmasse steht der Hinweis
	 * darunter.
	 *
	 * @param WC_Product $p         Produkt oder Variante.
	 * @param array      $vorschlag Vorschlag oder leer.
	 */
	private static function vorschlag_knopf( WC_Product $p, array $vorschlag ): void {
		if ( ! $vorschlag || ! current_user_can( 'edit_product', $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() ) ) {
			return;
		}
		printf(
			'<br /><button type="button" class="button button-small zoll-agency-schritt zoll-agency-vorschlag" data-schritt="vorschlag" data-produkt="%1$s" style="white-space:normal;height:auto;margin-top:2px;">%2$s</button>',
			esc_attr( (string) $p->get_id() ),
			esc_html(
				sprintf(
					/* translators: %s: Vorschlag, etwa „0,7 l, 45 % vol“ */
					__( 'Vorschlag übernehmen (%s)', 'zoll-agency' ),
					Zoll_Agency_Felder::vorschlag_text( $vorschlag )
				)
			)
		);
		echo '<span class="description zoll-agency-vorschlag-hinweis" style="display:block;">' . esc_html( self::vorschlag_hinweis( $vorschlag ) ) . '</span>';
	}

	/**
	 * Der Satz unter dem Vorschlag: woher er kommt, und bei der Eigenmasse, dass sie geschätzt ist.
	 *
	 * @param array $vorschlag Vorschlag.
	 */
	public static function vorschlag_hinweis( array $vorschlag ): string {
		$satz = isset( $vorschlag['inhalt'] ) || isset( $vorschlag['alkohol'] )
			? __( 'Gelesen aus Name und Eigenschaften des Produkts. Nur leere Felder werden gefüllt.', 'zoll-agency' )
			: __( 'Nur leere Felder werden gefüllt.', 'zoll-agency' );
		if ( ! empty( $vorschlag['eigenmasse'] ) ) {
			$satz .= ' ' . __( 'Das Gewicht ohne Verpackung ist geschätzt (1 kg je Liter Inhalt) und gilt ohne Flasche. Bitte ein Stück wiegen und den Wert später im Reiter „Zoll“ eintragen.', 'zoll-agency' );
		}
		return $satz;
	}

	/**
	 * Ob die geltende Eigenmasse die aus dem Inhalt geschätzte ist (an der Variante oder, wenn sie erbt, am Elternprodukt).
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function eigenmasse_geschaetzt( WC_Product $p ): bool {
		if ( '' === (string) $p->get_meta( Zoll_Agency_Felder::EIGENMASSE ) && $p->get_parent_id() ) {
			$eltern = wc_get_product( $p->get_parent_id() );
			return $eltern instanceof WC_Product && Zoll_Agency_Felder::geschaetzt( $eltern );
		}
		return Zoll_Agency_Felder::geschaetzt( $p );
	}

	/**
	 * Satz zu einer Eigenmasse über dem Gewicht im Reiter Versand. Plugin-Staging (Bernd 01.12.2026, 1,3 gegen 1,26 kg):
	 * „Oft stimmt die Einheit nicht (g statt kg)“ nur, wenn die Eigenmasse mindestens das Hundertfache ist; sonst, dass
	 * die Eigenmasse ohne Flasche, Dose oder Schachtel gilt.
	 *
	 * @param WC_Product $p      Produkt.
	 * @param float      $eigen  Eigenmasse je Stück in kg.
	 */
	private static function masse_satz( WC_Product $p, float $eigen ): string {
		$gewicht = (float) wc_get_weight( (float) $p->get_weight(), 'kg' );
		$hinweis = $gewicht > 0 && $eigen / $gewicht >= 100
			? __( 'Oft stimmt die Einheit nicht (g statt kg).', 'zoll-agency' )
			: __( 'Eine der beiden Angaben stimmt nicht: Gewicht ohne Verpackung heißt ohne Flasche, Dose oder Schachtel; das Gewicht im Reiter Versand ist mit Verpackung. Abgrenzen hilft der Rechner für Gewicht mit und ohne Verpackung auf zoll.agency.', 'zoll-agency' );
		return sprintf(
			/* translators: 1: Gewicht ohne Verpackung in kg, 2: Gewicht mit Einheit des Shops */
			__( 'Gewicht ohne Verpackung je Stück (%1$s kg, Reiter „Zoll“) ist größer als das Gewicht im Reiter Versand (%2$s).', 'zoll-agency' ),
			self::zahl_text( $eigen ),
			self::gewicht_text( $p )
		) . ' ' . $hinweis;
	}

	/**
	 * Zahl zum Lesen: Komma, höchstens 3 Nachkommastellen, ohne Nullen am Ende („1,26“, nicht „1,260“).
	 *
	 * @param float $zahl Zahl.
	 */
	private static function zahl_text( float $zahl ): string {
		return Zoll_Agency_Felder::zahl_text( self::zahl( $zahl ) );
	}

	/**
	 * Feld Packtag (Tag, an dem die Ware bereitsteht). Plugin-Staging (Bernd 01.12.2026: „Ware steht bereit am“ zweimal
	 * im Kasten): die Rückfrage zum Tag steht unter dem Feld, nicht als eigene Gruppe mit derselben Überschrift.
	 *
	 * @param array $stand       Stand.
	 * @param array $rueckfragen Zeilen der Rückfrage zum Tag (``rueckfragen_zeigen``).
	 */
	private static function packtag_feld( array $stand, array $rueckfragen = array() ): void {
		// Plugin-Liter (Bernd 01.12.2026, S4): vorbelegt ist der früheste Tag laut zoll.agency (dieselbe Regel wie die
		// Prüfung, keine eigene Fristrechnung); ohne Antwort wie bisher der nächste Werktag. Ein gewählter Tag bleibt
		// stehen, auch wenn er zu früh ist; dann die Meldung mit dem Knopf, nie still verschoben.
		$info  = self::packtag_info();
		$frueh = (string) ( $info['fruehester'] ?? '' );
		$wert  = (string) ( $stand['packtag'] ?? '' );
		if ( '' === $wert || $wert < wp_date( 'Y-m-d' ) ) {
			$wert = '' !== $frueh ? $frueh : self::naechster_werktag();
		}
		echo '<p><label for="zoll-agency-packtag">' . esc_html__( 'Ware steht bereit am', 'zoll-agency' ) . wp_kses_post( Zoll_Agency_Info::knopf( 'packtag' ) ) . '</label><br />';
		printf(
			'<input type="date" id="zoll-agency-packtag" value="%1$s" min="%2$s" data-fruehester="%3$s" aria-describedby="zoll-agency-packtag-grund zoll-agency-packtag-satz" /></p>',
			esc_attr( $wert ),
			esc_attr( wp_date( 'Y-m-d' ) ),
			esc_attr( $frueh )
		);
		// Plugin-Befunde2 (Bernd 02.12.2026, B8): Samstag oder Sonntag schon bei der Eingabe, mit dem nächsten Werktag zum
		// Eintragen; es steht immer nur ein Hinweis da (assets/bestellung.js). Vor Production (Bernd 04.12.2026): das
		// Wochenende geht vor „zu früh“, wie bei zoll.agency (kein_werktag vor frist_vorbei); der Tag zum Eintragen ist
		// dann der früheste (werktag_ab)
		$wochenende = (int) gmdate( 'N', (int) strtotime( $wert . ' 12:00 UTC' ) ) >= 6;
		$zu_frueh   = ! $wochenende && '' !== $frueh && $wert < $frueh;
		$werktag    = $wochenende ? self::werktag_ab( $wert, $frueh ) : '';
		echo '<p id="zoll-agency-packtag-wochenende" role="alert" style="margin:0 0 4px;color:#b32d2e;' . ( $wochenende ? '' : 'display:none;' ) . '">';
		echo esc_html__( 'Am Wochenende arbeitet der Zoll nicht. Packen können Sie trotzdem am Wochenende; hier gehört der Werktag hin, an dem die Ware für den Zoll bereitsteht:', 'zoll-agency' ) . ' ';
		echo '<span id="zoll-agency-packtag-werktag">' . esc_html( '' !== $werktag ? self::tag_lesbar( $werktag ) : '' ) . '</span>. ';
		echo '<button type="button" class="button button-small" id="zoll-agency-packtag-werktag-eintragen" data-tag="' . esc_attr( $werktag ) . '">' . esc_html__( 'Diesen Tag eintragen', 'zoll-agency' ) . '</button></p>';
		if ( '' !== $frueh ) {
			echo '<p id="zoll-agency-packtag-frueh" role="alert" style="margin:0 0 4px;color:#b32d2e;' . ( $zu_frueh ? '' : 'display:none;' ) . '">';
			/* translators: %s: Tag, etwa „Donnerstag, 3. Dezember“ */
			echo esc_html( sprintf( __( 'Dieser Tag ist zu früh: frühestens %s.', 'zoll-agency' ), (string) $info['lesbar'] ) ) . ' ';
			echo '<button type="button" class="button button-small" id="zoll-agency-packtag-eintragen">' . esc_html__( 'Diesen Tag eintragen', 'zoll-agency' ) . '</button></p>';
			echo '<p class="description" id="zoll-agency-packtag-grund" style="margin:0;">' . esc_html( self::packtag_grund( $info ) );
			// Plugin-Pflege (Bernd 01.12.2026): welches Zollamt gilt (Firmensitz oder Ort, an dem gepackt wird)
			if ( '' !== (string) ( $info['zollstelle'] ?? '' ) ) {
				/* translators: %s: Name des Zollamts */
				echo ' ' . esc_html( sprintf( __( 'Zuständig: %s.', 'zoll-agency' ), (string) $info['zollstelle'] ) );
			}
			echo '</p>';
		}
		// Rückfragen von zoll.agency gelten dem gesendeten Tag; das Skript blendet sie aus, sobald ein anderer Tag gewählt ist
		// oder ein eigener Hinweis dasteht (nie zwei widersprüchliche Meldungen)
		foreach ( $rueckfragen as $zeile ) {
			$zeile = is_array( $zeile ) ? $zeile : array( 'text' => (string) $zeile );
			$text  = (string) $zeile['text'];
			$tag   = (string) ( $zeile['tag'] ?? '' );
			echo '<p class="zoll-agency-packtag-rueckfrage" data-tag="' . esc_attr( (string) ( $stand['packtag'] ?? '' ) ) . '" style="margin:0;color:#b32d2e;' . ( $zu_frueh || $wochenende ? 'display:none;' : '' ) . '">';
			if ( '' !== $tag ) {
				// Plugin-Prüfung 0.1.7 (F4, Bernd 02.12.2026): wie am Wochenende der nächste Arbeitstag zum Eintragen
				// („frühestens …“ nennt den Tag schon)
				if ( ! str_contains( $text, (string) $zeile['lesbar'] ) ) {
					$text = preg_replace( '/\s*Bitte wählen Sie einen anderen Tag\.?$/u', '', $text );
					/* translators: %s: Tag, etwa „Montag, 28. Dezember“ */
					$text = rtrim( $text, '.' ) . '. ' . sprintf( __( 'Nächster Arbeitstag des Zollamts: %s.', 'zoll-agency' ), (string) $zeile['lesbar'] );
				}
				echo esc_html( $text ) . ' ';
				echo '<button type="button" class="button button-small zoll-agency-packtag-vorschlag" data-tag="' . esc_attr( $tag ) . '">' . esc_html__( 'Diesen Tag eintragen', 'zoll-agency' ) . '</button>';
			} else {
				echo esc_html( $text );
			}
			echo '</p>';
		}
		echo '<p class="description" id="zoll-agency-packtag-satz">' . esc_html__( 'Der Tag, an dem Sie packen. Die Anmeldung muss am Arbeitstag davor bis 2 Stunden vor Dienstschluss beim Zollamt für Ihren Firmensitz (oder den Ort, an dem Sie packen) gesendet sein.', 'zoll-agency' ) . '</p>';
	}

	/**
	 * Der nächste Werktag (Montag bis Freitag) ab einem Tag, nicht vor dem frühesten (B8).
	 *
	 * @param string $tag    JJJJ-MM-TT.
	 * @param string $frueh  Frühester Tag oder leer.
	 */
	public static function werktag_ab( string $tag, string $frueh = '' ): string {
		$d = new DateTimeImmutable( $tag . ' 12:00', new DateTimeZone( 'UTC' ) );
		while ( (int) $d->format( 'N' ) >= 6 ) {
			$d = $d->modify( '+1 day' );
		}
		$aus = $d->format( 'Y-m-d' );
		return '' !== $frueh && $frueh > $aus ? $frueh : $aus;
	}

	/**
	 * Ein Tag zum Lesen: „Montag, 7. Dezember“.
	 *
	 * @param string $tag JJJJ-MM-TT.
	 */
	private static function tag_lesbar( string $tag ): string {
		global $wp_locale;
		$t = (int) strtotime( $tag . ' 12:00 UTC' );
		/* translators: 1: Wochentag, 2: Tag, 3: Monat */
		return sprintf( __( '%1$s, %2$s. %3$s', 'zoll-agency' ), $wp_locale->get_weekday( (int) gmdate( 'w', $t ) ), gmdate( 'j', $t ), $wp_locale->get_month( (int) gmdate( 'n', $t ) ) );
	}

	/**
	 * Frühester Tag laut zoll.agency (GET /packtag mit der Postleitzahl des Orts, an dem gepackt wird, sonst des Absenders
	 * aus den Einstellungen), gemerkt bis zu seiner Frist (``gilt_bis``), höchstens eine Stunde. Leer, wenn zoll.agency ihn
	 * nicht nennt.
	 *
	 * @return array{fruehester?:string,lesbar?:string,gilt_bis?:string,verpasst?:string|null,zollstelle?:string}
	 */
	public static function packtag_info(): array {
		// Plugin-Pflege (Bernd 01.12.2026): packt der Shop woanders (Lager), gilt das Zollamt dort
		$plz    = Zoll_Agency_Einstellungen::packort()['plz'] ?? preg_replace( '/\D/', '', Zoll_Agency_Einstellungen::absender( 'plz' ) );
		// Plugin-Meldungen (Bernd 02.12.2026): mit der Adresse, sonst galt nach einer falschen Adresse noch der leere Merker
		$merker = 'zoll_agency_packtag_' . md5( $plz . '|' . Zoll_Agency_Api::schluessel_anfang() . '|' . Zoll_Agency_Api::adresse() );
		$info   = get_transient( $merker );
		if ( is_array( $info ) ) {
			return $info;
		}
		$a    = Zoll_Agency_Api::aufruf( 'GET', '/packtag' . ( '' !== $plz ? '?plz=' . rawurlencode( $plz ) : '' ), null, true, array(), 10 );
		$json = is_array( $a['json'] ) ? $a['json'] : array();
		$info = array();
		if ( '' === $a['fehler'] && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $json['fruehester'] ?? '' ) ) ) {
			$info = array(
				'fruehester' => (string) $json['fruehester'],
				'lesbar'     => sanitize_text_field( (string) ( $json['lesbar'] ?? $json['fruehester'] ) ),
				'gilt_bis'   => sanitize_text_field( (string) ( $json['gilt_bis'] ?? '' ) ),
				'verpasst'   => isset( $json['verpasst'] ) ? sanitize_text_field( (string) $json['verpasst'] ) : null,
				'zollstelle' => sanitize_text_field( (string) ( $json['zollstelle'] ?? '' ) ),
			);
		}
		$bis = '' !== ( $info['gilt_bis'] ?? '' ) ? strtotime( $info['gilt_bis'] ) : false;
		// ohne Antwort nur kurz merken, damit die Bestellseite nicht bei jedem Aufruf wartet
		$dauer = $info ? ( $bis ? min( HOUR_IN_SECONDS, max( 1, $bis - time() ) ) : 5 * MINUTE_IN_SECONDS ) : 2 * MINUTE_IN_SECONDS;
		set_transient( $merker, $info, $dauer );
		return $info;
	}

	/**
	 * Der Satz unter dem Feld, warum dieser Tag der früheste ist (Bernd 01.12.2026: „Frühester Tag nach der Frist von
	 * heute, … Uhr“).
	 *
	 * @param array $info Ergebnis von packtag_info.
	 */
	private static function packtag_grund( array $info ): string {
		$zone = new DateTimeZone( 'Europe/Berlin' );
		$uhr  = static function ( string $zeit ) use ( $zone ): string {
			return wp_date( 'H:i', (int) strtotime( $zeit ), $zone );
		};
		if ( ! empty( $info['verpasst'] ) ) {
			return sprintf(
				/* translators: 1: Uhrzeit, 2: Tag */
				__( 'Frühester Tag nach der Frist von heute, %1$s Uhr: %2$s.', 'zoll-agency' ),
				$uhr( $info['verpasst'] ),
				$info['lesbar']
			);
		}
		if ( '' === ( $info['gilt_bis'] ?? '' ) ) {
			/* translators: %s: Tag */
			return sprintf( __( 'Frühester Tag: %s.', 'zoll-agency' ), $info['lesbar'] );
		}
		$bis   = (int) strtotime( $info['gilt_bis'] );
		$heute = wp_date( 'Y-m-d', $bis, $zone ) === wp_date( 'Y-m-d', null, $zone );
		return sprintf(
			/* translators: 1: Tag, 2: Tag der Frist („heute“ oder Wochentag mit Datum), 3: Uhrzeit */
			__( 'Frühester Tag: %1$s, wenn die Anmeldung bis %2$s, %3$s Uhr gesendet ist.', 'zoll-agency' ),
			$info['lesbar'],
			$heute ? __( 'heute', 'zoll-agency' ) : wp_date( 'l, j. F', $bis, $zone ),
			$uhr( $info['gilt_bis'] )
		);
	}

	/**
	 * Ein Knopf; das Skript schickt ihn als eigenes Formular an admin-post.php (der Kasten steht im Formular der
	 * Bestellung, dort darf kein zweites Formular stehen).
	 *
	 * @param string $schritt  anlegen, pruefen, erzeugen.
	 * @param string $text     Beschriftung.
	 * @param string $klasse   CSS-Klassen.
	 * @param string $nachfrage Bestätigung vor dem Absenden.
	 * @param int[]  $gewicht   Posten, deren Gewicht „OK“ in der Nachfrage bestätigt (F9).
	 */
	private static function knopf( string $schritt, string $text, string $klasse, string $nachfrage = '', array $gewicht = array() ): void {
		printf(
			'<button type="button" class="%1$s zoll-agency-schritt" id="zoll-agency-%2$s" data-schritt="%2$s" data-nachfrage="%3$s"%5$s>%4$s</button>',
			esc_attr( $klasse ),
			esc_attr( $schritt ),
			esc_attr( $nachfrage ),
			esc_html( $text ),
			$gewicht ? ' data-gewicht="' . esc_attr( implode( ',', array_map( 'intval', $gewicht ) ) ) . '"' : ''
		);
	}

	/**
	 * Feldnamen, wie sie in WooCommerce heißen (Reiter „Zoll“ und „Versand“, Einstellungen, Adresse der Bestellung), und
	 * ein Zusatz, was gemeint ist. Was hier fehlt, nennt die Schnittstelle selbst (bezeichnung).
	 *
	 * @param string $schluessel Feldpfad ohne Positionsnummer, etwa positionen.eigenmasse.
	 * @return array{0:string,1:string}
	 */
	private static function feldname( string $schluessel ): array {
		$namen = array(
			'positionen.eigenmasse'        => array( __( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' ), __( 'ohne Flasche, Dose oder Schachtel', 'zoll-agency' ) ),
			'positionen.rohmasse'          => array( __( 'Gewicht (Reiter Versand)', 'zoll-agency' ), __( 'Gewicht mit Verpackung', 'zoll-agency' ) ),
			'positionen.warennummer'       => array( __( 'Warennummer', 'zoll-agency' ), '' ),
			'positionen.ursprung'          => array( __( 'Ursprungsland', 'zoll-agency' ), '' ),
			'positionen.beschreibung'      => array( __( 'Produktname', 'zoll-agency' ), '' ),
			// Plugin-Prüfung 0.1.7 (F1): jedes Feld, das der Shop sendet, hat einen Namen; sonst hieß die Rückfrage „nur im
			// Konto“
			'positionen.menge'             => array( __( 'Menge (an der Bestellung)', 'zoll-agency' ), '' ),
			'positionen.wert'              => array( __( 'Preis (an der Bestellung)', 'zoll-agency' ), '' ),
			'positionen.artikelnummer'     => array( __( 'Artikelnummer', 'zoll-agency' ), '' ),
			'empfaenger.kontakt'           => array( __( 'Name des Empfängers', 'zoll-agency' ), '' ),
			'kopf.waehrung'                => array( __( 'Währung des Shops', 'zoll-agency' ), '' ),
			'kopf.rechnungsnummer'         => array( __( 'Bestellnummer', 'zoll-agency' ), '' ),
			'warenort.firma'               => array( __( 'Name am Packort (Lager oder Dienstleister)', 'zoll-agency' ), '' ),
			'beschraenkt.nichts'           => array( __( 'Waren mit Ausfuhrverbot oder Genehmigung', 'zoll-agency' ), '' ),
			'absender.firma'               => array( __( 'Firma', 'zoll-agency' ), '' ),
			'absender.strasse'             => array( __( 'Straße', 'zoll-agency' ), '' ),
			'absender.hausnummer'          => array( __( 'Hausnummer', 'zoll-agency' ), '' ),
			'absender.plz'                 => array( __( 'Postleitzahl', 'zoll-agency' ), '' ),
			'absender.ort'                 => array( __( 'Ort', 'zoll-agency' ), '' ),
			'absender.eori'                => array( __( 'EORI-Nummer', 'zoll-agency' ), __( 'Nummer Ihres Unternehmens beim Zoll, etwa DE123456789012345', 'zoll-agency' ) ),
			'vorpruefung.eori'             => array( __( 'EORI-Nummer', 'zoll-agency' ), __( 'Nummer Ihres Unternehmens beim Zoll, etwa DE123456789012345', 'zoll-agency' ) ),
			'absender.vorname'             => array( __( 'Ansprechpartner für Rückfragen des Zolls', 'zoll-agency' ), __( 'Vor- und Nachname', 'zoll-agency' ) ),
			'absender.nachname'            => array( __( 'Ansprechpartner für Rückfragen des Zolls', 'zoll-agency' ), __( 'Vor- und Nachname', 'zoll-agency' ) ),
			'absender.telefon'             => array( __( 'Telefon für Rückfragen', 'zoll-agency' ), '' ),
			// Plugin-Pflege (Bernd 01.12.2026): Einstellungen › Ort, an dem gepackt wird
			'warenort.strasse'             => array( __( 'Straße, wo gepackt wird', 'zoll-agency' ), '' ),
			'warenort.hausnummer'          => array( __( 'Hausnummer, wo gepackt wird', 'zoll-agency' ), '' ),
			'warenort.plz'                 => array( __( 'Postleitzahl, wo gepackt wird', 'zoll-agency' ), '' ),
			'warenort.ort'                 => array( __( 'Ort, wo gepackt wird', 'zoll-agency' ), '' ),
			'empfaenger.name'              => array( __( 'Name oder Firma', 'zoll-agency' ), '' ),
			'empfaenger.strasse'           => array( __( 'Straße', 'zoll-agency' ), '' ),
			'empfaenger.hausnummer'        => array( __( 'Hausnummer', 'zoll-agency' ), '' ),
			'empfaenger.plz'               => array( __( 'Postleitzahl', 'zoll-agency' ), '' ),
			'empfaenger.ort'               => array( __( 'Ort', 'zoll-agency' ), '' ),
			'kopf.bestimmungsland'         => array( __( 'Lieferland', 'zoll-agency' ), '' ),
			'vorpruefung.portal'           => array( __( 'Ihr Zugang zum Zollportal', 'zoll-agency' ), '' ),
			'vorpruefung.empfaenger_firma' => array( __( 'Empfänger ist eine Firma', 'zoll-agency' ), '' ),
			'vorpruefung.rueckkehr'        => array( __( 'Ware kommt zurück', 'zoll-agency' ), '' ),
			'beschraenkt.antwort'          => array( __( 'Waren mit Ausfuhrverbot oder Genehmigung', 'zoll-agency' ), '' ),
			'versand.versandweg'           => array( __( 'Versand mit', 'zoll-agency' ), '' ),
			'versand.packstueckart'        => array( __( 'Verpackung der Sendung', 'zoll-agency' ), '' ),
			'versand.paketdienst'          => array( __( 'Versand mit', 'zoll-agency' ), '' ),
			'versand.zahlungsart'          => array( __( 'Wie wird der Versand bezahlt?', 'zoll-agency' ), '' ),
			'lieferbedingung.incoterm'     => array( __( 'Wer zahlt Zoll und Versand im Zielland?', 'zoll-agency' ), '' ),
		);
		return $namen[ $schluessel ] ?? array( '', '' );
	}

	/**
	 * Der Info-Knopf zu einem Feld der Schnittstelle (Sprache der Oberfläche, Bernd 02.12.2026), leer, wenn es keinen gibt.
	 *
	 * @param string $feld  Feldpfad, auch mit Positionsnummer.
	 * @param string $grund Grund der Rückfrage.
	 */
	private static function info_knopf( string $feld, string $grund = '' ): string {
		$schluessel = preg_replace( '/^positionen\.\d+\./', 'positionen.', $feld );
		if ( 'kleiner_als_eigenmasse' === $grund ) {
			return Zoll_Agency_Info::knopf( 'gewicht' );
		}
		if ( 0 === strpos( $schluessel, 'warenort.' ) ) {
			return Zoll_Agency_Info::knopf( 'packort' );
		}
		$info = array(
			'positionen.warennummer'       => 'warennummer',
			'positionen.ursprung'          => 'ursprung',
			'positionen.eigenmasse'        => 'eigenmasse',
			'positionen.rohmasse'          => 'gewicht',
			'positionen.menge_besonders'   => 'inhalt',
			'absender.eori'                => 'eori',
			'vorpruefung.eori'             => 'eori',
			'vorpruefung.portal'           => 'zoll_portal',
			'vorpruefung.empfaenger_firma' => 'empfaenger_firma',
			'vorpruefung.rueckkehr'        => 'ware_zurueck',
			'beschraenkt.antwort'          => 'beschraenkt',
			'versand.versandweg'           => 'versandweg',
			'versand.paketdienst'          => 'versandweg',
			'versand.zahlungsart'          => 'zahlungsart',
			'versand.packstueckart'        => 'verpackung',
			'lieferbedingung.incoterm'     => 'incoterm',
			'zeitfenster.packtag'          => 'packtag',
		);
		return isset( $info[ $schluessel ] ) ? Zoll_Agency_Info::knopf( $info[ $schluessel ] ) : '';
	}

	/**
	 * Satz zur fehlenden EORI-Nummer (B9): was sie ist, wo man sie bekommt, wo sie hingehört.
	 */
	private static function eori_satz(): string {
		return __( 'EORI-Nummer fehlt – Nummer Ihres Unternehmens beim Zoll, etwa DE123456789012345. Ohne sie gibt es keine Ausfuhranmeldung. Der Zoll vergibt sie kostenlos; beantragt wird sie online im Zollportal. Danach tragen Sie sie unter Einstellungen › Zoll.Agency › Absender ein.', 'zoll-agency' );
	}

	/**
	 * Links zur EORI-Nummer unter der Zeile (B9): Ratgeber zum Beantragen und unser Werkzeug zum Prüfen.
	 */
	private static function eori_links(): void {
		echo '<br /><a class="zoll-agency-eori-beantragen" href="' . esc_url( Zoll_Agency_Api::link( '/eori-nummer-beantragen' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'EORI-Nummer beantragen: Schritt für Schritt (zoll.agency)', 'zoll-agency' ) . '</a>';
		echo '<br /><a class="zoll-agency-eori-pruefen" href="' . esc_url( Zoll_Agency_Api::link( '/eori-nummer-pruefen' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Schon eine Nummer? Mit „EORI-Nummer prüfen“ auf zoll.agency sehen, ob sie gilt', 'zoll-agency' ) . '</a>';
	}

	/**
	 * Was am Absender fehlt, schon vor dem Senden (B9). Die EORI-Nummer kommt nur aus den Einstellungen; Firma und
	 * Anschrift nimmt zoll.agency sonst aus dem Konto (GET /konto nennt, welche dort stehen, 10 Minuten gemerkt). Ohne
	 * Antwort von zoll.agency steht nur die EORI-Nummer da.
	 *
	 * @return string[] Zeilen.
	 */
	private static function absender_vorab(): array {
		$im_konto = self::absender_im_konto();
		$zeilen = array();
		if ( '' === trim( Zoll_Agency_Einstellungen::wert( 'eori' ) ) ) {
			$zeilen['eori'] = self::eori_satz();
		}
		$fehlt = array();
		foreach ( array(
			'firma'      => __( 'Firma', 'zoll-agency' ),
			'strasse'    => __( 'Straße', 'zoll-agency' ),
			'hausnummer' => __( 'Hausnummer', 'zoll-agency' ),
			'plz'        => __( 'Postleitzahl', 'zoll-agency' ),
			'ort'        => __( 'Ort', 'zoll-agency' ),
		) as $name => $titel ) {
			if ( null !== $im_konto && '' === Zoll_Agency_Einstellungen::absender( $name ) && ! in_array( $name, $im_konto, true ) ) {
				$fehlt[] = $titel;
			}
		}
		if ( $fehlt ) {
			$zeilen['anschrift'] = sprintf(
				/* translators: %s: Felder, etwa „Firma, Straße“ */
				_n( '%s fehlt, hier und in Ihrem Konto bei zoll.agency. Ohne Anschrift des Absenders gibt es keine Ausfuhranmeldung.', '%s fehlen, hier und in Ihrem Konto bei zoll.agency. Ohne Anschrift des Absenders gibt es keine Ausfuhranmeldung.', count( $fehlt ), 'zoll-agency' ),
				implode( ', ', $fehlt )
			);
		}
		return $zeilen;
	}

	/**
	 * Welche Angaben zum Absender das Konto bei zoll.agency hat (GET /konto, 10 Minuten gemerkt je Adresse und Schlüssel);
	 * null, wenn unbekannt (keine Antwort, älterer Stand von zoll.agency).
	 *
	 * @return string[]|null
	 */
	private static function absender_im_konto(): ?array {
		$merker = 'zoll_agency_konto_' . md5( Zoll_Agency_Api::adresse() . '|' . (string) get_option( Zoll_Agency_Api::OPTION_SCHLUESSEL, '' ) );
		$k      = get_transient( $merker );
		if ( ! is_array( $k ) ) {
			$a = Zoll_Agency_Api::aufruf( 'GET', '/konto', null, true, array(), 5 );
			if ( '' !== $a['fehler'] || ! is_array( $a['json'] ) || ! isset( $a['json']['absender_im_konto'] ) || ! is_array( $a['json']['absender_im_konto'] ) ) {
				return null;
			}
			$k = array_values( array_intersect( array( 'firma', 'strasse', 'hausnummer', 'plz', 'ort' ), array_map( 'strval', $a['json']['absender_im_konto'] ) ) );
			set_transient( $merker, $k, 10 * MINUTE_IN_SECONDS );
		}
		return $k;
	}

	/**
	 * Was eine Angabe für jede Ausfuhranmeldung bedeutet (Plugin-Befunde2, Bernd 02.12.2026, B10: „IAA-Plus, Ware kommt
	 * zurück, Incoterm, Verbote und Beschränkungen, Versand mit: nicht festgelegt“ verstand ohne Zollwissen niemand).
	 *
	 * @param string $schluessel Feldpfad, etwa lieferbedingung.incoterm.
	 */
	private static function angabe_erklaerung( string $schluessel ): string {
		$texte = array(
			'vorpruefung.portal'       => __( 'Gemeint ist das Internetportal des Zolls, in das Sie die Datei von zoll.agency hochladen; dafür braucht Ihre Firma dort ein Konto.', 'zoll-agency' ),
			'vorpruefung.rueckkehr'    => __( 'Gemeint ist Ware, die nur vorübergehend ins Ausland geht, etwa Messeware oder ein Gerät zur Reparatur. Verkaufte Ware kommt nicht zurück, auch wenn Kunden einzelne Stücke zurückschicken.', 'zoll-agency' ),
			'lieferbedingung.incoterm' => __( 'Gemeint ist, bis wohin Sie Versand und Risiko tragen und wer Zoll und Einfuhrsteuern im Lieferland zahlt. Zahlt Ihr Kunde sie bei der Zustellung selbst, passt meist „Ihr Kunde zahlt Zoll und Steuern“.', 'zoll-agency' ),
			'beschraenkt.antwort'      => __( 'Gemeint sind Waren, die für die Ausfuhr eine Genehmigung brauchen oder verboten sind, etwa Waffen, Arzneimittel, Kulturgüter oder Teile, die auch militärisch nutzbar sind. Ob das auf Ihre Waren zutrifft, wissen nur Sie: Trifft es auf keine zu, setzen Sie in den Einstellungen den Haken; sonst fragt zoll.agency bei jeder Anmeldung nach.', 'zoll-agency' ),
			'versand.versandweg'       => __( 'Gemeint ist, wer die Sendung befördert; danach richtet sich, wo sie die EU verlässt.', 'zoll-agency' ),
			'versand.paketdienst'      => __( 'Gemeint ist, wer die Sendung befördert; danach richtet sich, wo sie die EU verlässt.', 'zoll-agency' ),
			'versand.zahlungsart'      => __( 'Gemeint ist, wie Sie den Paketdienst oder die Spedition bezahlen, nicht wie Ihr Kunde bezahlt.', 'zoll-agency' ),
		);
		return $texte[ $schluessel ] ?? '';
	}

	/**
	 * Vorschlag für eine Angabe, der für einen Onlinehändler meist passt, mit einem Klick als Einstellung für alle
	 * Bestellungen übernehmbar (B10), und ein Link zu unserem Ratgeber oder Werkzeug. Kein Vorschlag, wo nur der Händler
	 * es wissen kann (Zugang zum Zoll-Portal) oder die Ware den Einzelfall entscheidet (Verbote und Beschränkungen).
	 *
	 * @param WC_Order $o          Bestellung.
	 * @param string   $schluessel Feldpfad.
	 * @return array{option:string,wert:string,text:string,link:string,link_text:string}|null
	 */
	private static function angabe_vorschlag( WC_Order $o, string $schluessel ): ?array {
		$leer = array(
			'option'    => '',
			'wert'      => '',
			'text'      => '',
			'link'      => '',
			'link_text' => '',
		);
		switch ( $schluessel ) {
			case 'vorpruefung.portal':
				return array(
					'option'    => 'zoll_portal',
					'wert'      => 'ja',
					'text'      => __( 'Wir haben einen Zugang: für alle Bestellungen übernehmen', 'zoll-agency' ),
					'link'      => Zoll_Agency_Api::link( '/hilfe/zugang-iaa-plus' ),
					'link_text' => __( 'Noch kein Zugang? So richten Sie ihn ein (zoll.agency)', 'zoll-agency' ),
				);
			case 'vorpruefung.rueckkehr':
				return array(
					'option'    => 'ware_kommt_zurueck',
					'wert'      => 'nein',
					'text'      => __( 'Vorschlag für alle Bestellungen übernehmen: Nein, die Ware wird verkauft', 'zoll-agency' ),
					'link'      => Zoll_Agency_Api::link( '/voruebergehende-ausfuhr-rueckware' ),
					'link_text' => __( 'Vorübergehende Ausfuhr erklärt (zoll.agency)', 'zoll-agency' ),
				);
			case 'lieferbedingung.incoterm':
				return array(
					'option'    => 'incoterm',
					'wert'      => 'DAP',
					/* translators: %s: Lieferbedingung in Alltagssprache */
					'text'      => sprintf( __( 'Vorschlag für alle Bestellungen übernehmen: %s', 'zoll-agency' ), Zoll_Agency_Einstellungen::incoterm_namen()['DAP'] ),
					'link'      => Zoll_Agency_Api::link( '/incoterms-ausfuhr' ),
					// der Name des Werkzeugs („Welche Incoterms®-Klausel passt?“) steht im Info-Knopf
					'link_text' => __( 'Anders mit Ihrem Kunden abgemacht? Die passende Wahl zeigt der Wähler auf zoll.agency', 'zoll-agency' ),
				);
			case 'beschraenkt.antwort':
				return array(
					'link'      => Zoll_Agency_Api::link( '/dual-use-gueter' ),
					'link_text' => __( 'Waren, die auch militärisch nutzbar sind: erklärt auf zoll.agency', 'zoll-agency' ),
				) + $leer;
			case 'versand.versandweg':
			case 'versand.paketdienst':
				$wert = self::versandweg_der_bestellung( $o );
				if ( '' === $wert ) {
					return null;
				}
				return array(
					'option' => 'versandweg',
					'wert'   => $wert,
					'text'   => sprintf(
						/* translators: 1: Versandweg, etwa DHL Paket, 2: Versandart der Bestellung */
						__( 'Vorschlag für alle Bestellungen übernehmen: %1$s (aus der Versandart „%2$s“)', 'zoll-agency' ),
						self::VERSANDWEG_NAMEN[ $wert ] ?? $wert,
						$o->get_shipping_method()
					),
				) + $leer;
		}
		return null;
	}

	/**
	 * Namen der Versandwege wie in den Einstellungen („Versand mit“).
	 */
	const VERSANDWEG_NAMEN = array(
		'dhl_paket'   => 'DHL Paket',
		'DHL_Express' => 'DHL Express',
		'DPD'         => 'DPD',
		'GLS'         => 'GLS',
		'UPS'         => 'UPS',
		'FedEx'       => 'FedEx',
	);

	/**
	 * Versandweg aus dem Namen der Versandart der Bestellung („DHL Paket International“ → dhl_paket), leer, wenn er sich
	 * nicht eindeutig ablesen lässt.
	 *
	 * @param WC_Order $o Bestellung.
	 */
	private static function versandweg_der_bestellung( WC_Order $o ): string {
		$name    = strtolower( (string) $o->get_shipping_method() );
		$treffer = array();
		foreach ( array(
			'DHL_Express' => '/\bdhl\b.*\bexpress\b|\bexpress\b.*\bdhl\b/',
			'dhl_paket'   => '/\bdhl\b/',
			'DPD'         => '/\bdpd\b/',
			'GLS'         => '/\bgls\b/',
			'UPS'         => '/\bups\b/',
			'FedEx'       => '/\bfedex\b/',
		) as $wert => $muster ) {
			if ( preg_match( $muster, $name ) ) {
				$treffer[] = $wert;
			}
		}
		if ( in_array( 'DHL_Express', $treffer, true ) ) {
			$treffer = array_diff( $treffer, array( 'dhl_paket' ) );
		}
		return 1 === count( $treffer ) ? (string) reset( $treffer ) : '';
	}

	/**
	 * Wohin eine Rückfrage gehört, wenn die Schnittstelle keinen bereich nennt (Stand aus älteren Fassungen).
	 *
	 * @param string $feld Feldpfad.
	 */
	private static function bereich( string $feld ): string {
		$anfaenge = array(
			'absender'             => 'absender',
			'vorpruefung.eori'     => 'absender',
			'warenort'             => 'absender',
			'empfaenger'           => 'empfaenger',
			'kopf.bestimmungsland' => 'empfaenger',
			'positionen'           => 'position',
			'versand'              => 'versand',
			'lieferbedingung'      => 'versand',
			'zeitfenster'          => 'versand',
			'vorpruefung'          => 'erklaerung',
			'beschraenkt'          => 'erklaerung',
		);
		foreach ( $anfaenge as $anfang => $bereich ) {
			if ( $feld === $anfang || 0 === strpos( $feld, $anfang . '.' ) ) {
				return $bereich;
			}
		}
		return 'sendung';
	}

	/**
	 * Gewicht im Reiter Versand als Text mit der Einheit des Shops, etwa „1,2 kg“ oder „700 g“.
	 *
	 * @param WC_Product $p Produkt.
	 */
	private static function gewicht_text( WC_Product $p ): string {
		$einheit = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		return self::zahl_text( (float) $p->get_weight() ) . ' ' . $einheit;
	}

	/**
	 * Eine Zeile zu einer Rückfrage: „Eigenmasse je Stück (kg) fehlt – Gewicht ohne Verpackung“ statt „Bitte tragen Sie
	 * eine Zahl ein.“ (Bernd 01.12.2026).
	 *
	 * @param array           $r       Rückfrage der Schnittstelle.
	 * @param WC_Product|null $p       Produkt der Position.
	 * @param string          $bereich Bereich der Rückfrage.
	 * @param string          $wert    Was der Shop für das Feld gesendet hat (leer, wenn nichts).
	 */
	private static function zeile( array $r, ?WC_Product $p, string $bereich, string $wert = '' ): string {
		$feld       = (string) ( $r['feld'] ?? '' );
		$schluessel = preg_replace( '/^positionen\.\d+\./', 'positionen.', $feld );
		$grund      = (string) ( $r['grund'] ?? '' );
		$text       = (string) ( $r['text'] ?? '' );
		list( $name, $zusatz ) = self::feldname( $schluessel );
		// Plugin-Liter (Bernd 01.12.2026): statt „Menge in Liter reiner Alkohol“ die Felder im Reiter „Zoll“, aus denen
		// das Plugin sie rechnet
		if ( 'positionen.menge_besonders' === $schluessel && 'fehlt' === $grund && $p ) {
			$fehlt = Zoll_Agency_Felder::getraenk_fehlt( Zoll_Agency_Felder::geltend( $p ), self::einheit_von( $p ) );
			if ( $fehlt ) {
				/* translators: %s: Felder im Reiter „Zoll“ */
				return sprintf( _n( '%s fehlt', '%s fehlen', count( $fehlt ), 'zoll-agency' ), implode( __( ' und ', 'zoll-agency' ), $fehlt ) );
			}
		}
		// Plugin-Meldungen (Bernd 02.12.2026): bei einer Nummer, die es nicht gibt, auch, wo man die richtige findet
		if ( 'positionen.warennummer' === $schluessel && in_array( $grund, array( 'kn_unbekannt', 'sechsstellig' ), true ) && $p ) {
			return $name . ': ' . rtrim( $text ) . ' ' . __( 'Die passende finden Sie im Reiter „Zoll“ mit „Warennummer suchen“.', 'zoll-agency' );
		}
		// Plugin-Befunde2 (B5): Liter je Stück passen nicht zur Warennummer oder sind sehr viel; das Plugin rechnet sie aus
		// dem Inhalt im Reiter „Zoll“
		if ( 'positionen.menge_besonders' === $schluessel && 0 === strpos( $grund, 'inhalt_' ) && $p ) {
			$w = Zoll_Agency_Felder::geltend( $p );
			// Sprache der Oberfläche (Bernd 02.12.2026): der erste Satz von zoll.agency nennt die Menge, bei Spirituosen in
			// „Liter reiner Alkohol“; im Shop zählt der Inhalt je Stück aus dem Reiter „Zoll“
			if ( 'inhalt_unplausibel' === $grund ) {
				return self::inhalt_satz( (float) $w['inhalt'] );
			}
			return sprintf(
				/* translators: 1: Inhalt je Stück in Litern, 2: Text von zoll.agency */
				__( 'Inhalt je Stück (Reiter „Zoll“, eingetragen %1$s Liter): %2$s', 'zoll-agency' ),
				self::zahl_text( (float) $w['inhalt'] ),
				str_replace( ' gilt aber nur ', ' gilt nur ', preg_replace( '/^Das sind [^.]*? je Stück[^.]*\.\s*/u', '', $text ) )
			);
		}
		// Plugin-Prüfung 0.1.7 (F1): „bereit ab“ und Abholung rechnet zoll.agency aus dem Tag; im Shop gibt es nur den Tag
		if ( 0 === strpos( $schluessel, 'zeitfenster.' ) && 'vergangenheit' === $grund ) {
			return __( 'Dieser Tag ist schon vorbei. Bitte einen späteren Tag eintragen.', 'zoll-agency' );
		}
		if ( 0 === strpos( $schluessel, 'zeitfenster.' ) && 'zu_weit' === $grund ) {
			return __( 'Dieser Tag liegt zu weit in der Zukunft: höchstens 7 Tage ab heute.', 'zoll-agency' );
		}
		if ( 'kleiner_als_eigenmasse' === $grund && $p ) {
			$w = Zoll_Agency_Felder::geltend( $p );
			return self::masse_satz( $p, (float) $w['eigenmasse'] );
		}
		// Plugin-Prüfung 0.1.7 (F9): Gewicht ab dem Zehnfachen; „Gewicht stimmt so“ steht darunter (gruppe_zeigen)
		if ( 'rohmasse_vielfach' === $grund && $p ) {
			return self::vielfach_satz( $p, (float) Zoll_Agency_Felder::geltend( $p )['eigenmasse'] );
		}
		// Plugin-QA: „Bitte bestätigen Sie … „Stimmt““ meint einen Knopf der Website; im Shop ist es eine Einstellung
		if ( in_array( $grund, array( 'keine_eori', 'zahlungsart_bestaetigen' ), true ) ) {
			$grund = 'fehlt';
		}
		// Plugin-Befunde2 (Bernd 02.12.2026, B9): was die EORI-Nummer ist und wo es sie gibt
		if ( in_array( $schluessel, array( 'absender.eori', 'vorpruefung.eori' ), true ) && 'fehlt' === $grund ) {
			return self::eori_satz();
		}
		if ( 'kein_portal' === $grund ) {
			return __( 'Ihr Zugang zum Zollportal: Für die Datei brauchen Sie einen Zugang. Ohne ihn erstellt zoll.agency keine Ausfuhranmeldung.', 'zoll-agency' );
		}
		if ( '' !== $name && 'fehlt' === $grund && in_array( $bereich, array( 'versand', 'erklaerung' ), true ) ) {
			// Plugin-Befunde2 (Bernd 02.12.2026, B10): je Punkt ein Halbsatz, was gemeint ist
			$erklaerung = self::angabe_erklaerung( $schluessel );
			if ( '?' === substr( $name, -1 ) ) {
				/* translators: %s: Frage der Einstellung, etwa „Wie wird der Versand bezahlt?“ */
				return trim( sprintf( __( '%s Nicht festgelegt', 'zoll-agency' ), $name ) . ( '' !== $erklaerung ? '. ' . $erklaerung : '' ) );
			}
			/* translators: %s: Name der Einstellung */
			return trim( sprintf( __( '%s: nicht festgelegt', 'zoll-agency' ), $name ) . ( '' !== $erklaerung ? '. ' . $erklaerung : '' ) );
		}
		if ( '' !== $name && 'fehlt' === $grund ) {
			return '' !== $zusatz
				/* translators: 1: Feldname, 2: was gemeint ist */
				? sprintf( __( '%1$s fehlt – %2$s', 'zoll-agency' ), $name, $zusatz )
				/* translators: %s: Feldname */
				: sprintf( __( '%s fehlt', 'zoll-agency' ), $name );
		}
		// Plugin-Meldungen (Bernd 02.12.2026): „Postleitzahl: Bitte prüfen Sie die Eingabe.“ sagte nicht, was falsch ist;
		// mit dem gesendeten Wert sieht man es
		if ( '' !== $name && '' !== $wert && in_array( $grund, array( 'format', 'zu_gross', 'zu_lang', 'steuerzeichen', 'ganzzahl' ), true ) ) {
			/* translators: 1: Feldname, 2: eingetragener Wert, 3: Text von zoll.agency */
			return sprintf( __( '%1$s „%2$s“: %3$s', 'zoll-agency' ), $name, $wert, self::alltag( $text ) );
		}
		if ( '' !== $name ) {
			return $name . ': ' . self::alltag( $text );
		}
		return self::alltag( $text );
	}

	/**
	 * Besondere Maßeinheit der geltenden Warennummer eines Produkts (gemerkt), leer, wenn keine oder unbekannt.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function einheit_von( WC_Product $p ): string {
		$nummer = substr( Zoll_Agency_Felder::geltend( $p )['warennummer'], 0, 8 );
		return '' !== $nummer ? ( Zoll_Agency_Felder::einheiten( array( $nummer ) )[ $nummer ] ?? '' ) : '';
	}

	/**
	 * Gibt es das Feld in WooCommerce (Produkt, Einstellungen, Bestellung)? Sonst nur im Konto bei zoll.agency.
	 *
	 * @param string          $feld    Feldpfad.
	 * @param string          $bereich Bereich.
	 * @param WC_Product|null $p       Produkt der Position.
	 */
	private static function in_woocommerce( string $feld, string $bereich, ?WC_Product $p = null ): bool {
		// Plugin-Prüfung 0.1.7 (F1, Bernd 02.12.2026): alles zum Tag (auch „bereit ab“ und Abholung, die zoll.agency aus
		// dem Tag rechnet) steht im Kasten unter „Ware steht bereit am“, nie „nur im Konto“
		if ( 0 === strpos( $feld, 'zeitfenster.' ) ) {
			return true;
		}
		$schluessel = preg_replace( '/^positionen\.\d+\./', 'positionen.', $feld );
		if ( 'sendung' === $bereich ) {
			return '' !== self::feldname( $schluessel )[0];
		}
		// Plugin-Liter: Liter und Liter reiner Alkohol rechnet das Plugin aus dem Reiter „Zoll“; andere Einheiten
		// (Stück, Quadratmeter …) gibt es nur im Konto
		if ( preg_match( '/^positionen\.\d+\.menge_besonders$/', $feld ) ) {
			return $p && in_array( self::einheit_von( $p ), array( Zoll_Agency_Felder::LITER, Zoll_Agency_Felder::LITER_ALKOHOL ), true );
		}
		list( $name ) = self::feldname( $schluessel );
		return '' !== $name || in_array( $bereich, array( 'absender', 'empfaenger' ), true );
	}

	/**
	 * Adresse zum Bearbeiten eines Produkts, direkt auf dem Reiter „Zoll“ (Variante: ihre Felder unter „Variationen“)
	 * oder „Versand“ (assets/reiter.js).
	 *
	 * @param WC_Product $p      Produkt oder Variante.
	 * @param string     $reiter zoll oder versand.
	 */
	public static function produkt_link( WC_Product $p, string $reiter = 'zoll' ): string {
		$eltern = $p->get_parent_id();
		$basis  = admin_url( 'post.php?post=' . ( $eltern ? $eltern : $p->get_id() ) . '&action=edit' );
		if ( $eltern ) {
			return $basis . '#zoll-agency-variante-' . $p->get_id();
		}
		return $basis . ( 'versand' === $reiter ? '#zoll-agency-versand' : '#zoll-agency' );
	}

	/**
	 * Offene Punkte, gruppiert nach dem Ort, an dem man sie in WooCommerce ergänzt (Bernd 01.12.2026: „Es sollte
	 * eigentlich alles auf WooCommerce ablaufen“): Ihr Unternehmen (Einstellungen › Absender), Empfänger (Adresse der
	 * Bestellung), je Produkt (Reiter „Zoll“), Angaben für jede Anmeldung (Einstellungen). Der Link ins Konto bei
	 * zoll.agency nur für das, was es in WooCommerce nicht gibt.
	 *
	 * @param WC_Order $o     Bestellung.
	 * @param array    $stand Stand.
	 * @return array Die Zeilen zum Tag, an dem die Ware bereitsteht; sie stehen unter dem Feld (``packtag_feld``).
	 */
	private static function rueckfragen_zeigen( WC_Order $o, array $stand ): array {
		$posten  = self::posten( $o );
		$vorschlaege = self::vorschlaege( $o );
		$gesendet    = self::anmeldung_daten( $o, (string) ( $stand['packtag'] ?? '' ) )['felder'];
		$gruppen = array();
		$konto   = array();
		foreach ( (array) ( $stand['rueckfragen'] ?? array() ) as $r ) {
			if ( ! is_array( $r ) ) {
				continue;
			}
			$feld    = (string) ( $r['feld'] ?? '' );
			$bereich = (string) ( $r['bereich'] ?? self::bereich( $feld ) );
			$nr      = preg_match( '/^positionen\.(\d+)\./', $feld, $m ) ? (int) $m[1] : -1;
			$p       = $nr >= 0 && isset( $posten[ $nr ] ) ? $posten[ $nr ][3] : null;
			// Plugin-Liter: „frühestens …“ mit dem Knopf steht schon unter dem Feld (packtag_feld)
			if ( 'zeitfenster.packtag' === $feld && 'frist_vorbei' === ( $r['grund'] ?? '' ) && ! empty( self::packtag_info()['fruehester'] ) ) {
				continue;
			}
			// Plugin-Prüfung 0.1.7 (F1): „bereit ab ist vorbei“ neben einer Rückfrage zum Tag ist dieselbe Sache (ältere
			// zoll.agency schicken beide)
			if ( 0 === strpos( $feld, 'zeitfenster.' ) && 'zeitfenster.packtag' !== $feld && in_array( 'zeitfenster.packtag', array_column( array_filter( (array) ( $stand['rueckfragen'] ?? array() ), 'is_array' ), 'feld' ), true ) ) {
				continue;
			}
			if ( 0 === strpos( $feld, 'zeitfenster.' ) ) {
				$gruppe = 'packtag';
			} elseif ( 'position' === $bereich ) {
				$gruppe = 'position-' . $nr;
			} elseif ( in_array( $bereich, array( 'versand', 'erklaerung' ), true ) ) {
				$gruppe = 'angaben';
			} else {
				$gruppe = $bereich;
			}
			$zeile = self::zeile( $r, $p, $bereich, (string) ( $gesendet[ $feld ] ?? '' ) );
			$woo   = self::in_woocommerce( $feld, $bereich, $p );
			if ( ! $woo ) {
				$zeile   = rtrim( $zeile, '.' ) . ' ' . __( '(nur im Konto bei zoll.agency)', 'zoll-agency' );
				$konto[] = (string) ( $r['bezeichnung'] ?? $feld );
			}
			if ( ! isset( $gruppen[ $gruppe ] ) ) {
				$gruppen[ $gruppe ] = array(
					'nr'     => $nr,
					'p'      => $p,
					'ware'   => (string) ( $r['ware'] ?? '' ),
					'zeilen' => array(),
					'felder' => array(),
					'woo'    => false,
				);
			}
			$gruppen[ $gruppe ]['woo'] = $gruppen[ $gruppe ]['woo'] || $woo;
			// Plugin-Pflege: Inhalt, Alkoholgehalt oder Eigenmasse fehlen und zoll.agency hat einen Vorschlag
			if ( $p && preg_match( '/^positionen\.\d+\.(menge_besonders|eigenmasse)$/', $feld ) ) {
				$gruppen[ $gruppe ]['vorschlag'] = $vorschlaege[ $p->get_id() ] ?? array();
			}
			if ( ! in_array( $zeile, $gruppen[ $gruppe ]['zeilen'], true ) ) {
				$gruppen[ $gruppe ]['zeilen'][ $feld ]  = $zeile;
				$gruppen[ $gruppe ]['gruende'][ $feld ] = (string) ( $r['grund'] ?? '' );
				// Plugin-Prüfung 0.1.7 (F4): zum Tag am Feiertag nennt zoll.agency den nächsten Arbeitstag des Zollamts
				if ( 'packtag' === $gruppe && preg_match( '/^\d{4}-\d{2}-\d{2}$/', (string) ( $r['vorschlag'] ?? '' ) ) ) {
					$gruppen[ $gruppe ]['vorschlag_tag'][ $feld ] = array( (string) $r['vorschlag'], sanitize_text_field( (string) ( $r['vorschlag_lesbar'] ?? $r['vorschlag'] ) ) );
				}
			}
			$gruppen[ $gruppe ]['felder'][] = $feld;
		}

		$packtag = array();
		foreach ( $gruppen['packtag']['zeilen'] ?? array() as $feld => $zeile ) {
			$tag       = $gruppen['packtag']['vorschlag_tag'][ $feld ] ?? array( '', '' );
			$packtag[] = array(
				'text'   => $zeile,
				'tag'    => $tag[0],
				'lesbar' => $tag[1],
			);
		}
		unset( $gruppen['packtag'] );
		echo '<div id="zoll-agency-rueckfragen">';
		if ( $gruppen ) {
			echo '<p><strong>' . esc_html__( 'Für die Ausfuhranmeldung fehlt noch:', 'zoll-agency' ) . '</strong></p>';
		}
		$reihenfolge = array_merge(
			array( 'absender', 'empfaenger' ),
			array_values( array_filter( array_keys( $gruppen ), static function ( $g ) {
				return 0 === strpos( $g, 'position-' );
			} ) ),
			array( 'angaben', 'sendung' )
		);
		foreach ( $reihenfolge as $g ) {
			if ( empty( $gruppen[ $g ] ) ) {
				continue;
			}
			self::gruppe_zeigen( $o, $g, $gruppen[ $g ], $stand );
		}
		echo '</div>';
		if ( $konto && ! empty( $stand['ergaenzen_url'] ) ) {
			echo '<p><a class="button" id="zoll-agency-ergaenzen" style="white-space:normal;height:auto;line-height:1.4;padding:4px 10px;" href="' . esc_url( (string) $stand['ergaenzen_url'] ) . '" target="_blank" rel="noopener">' . esc_html(
				sprintf(
					/* translators: %s: Felder, die es nur im Konto gibt */
					__( 'Im Konto bei zoll.agency ergänzen: %s', 'zoll-agency' ),
					implode( ', ', array_unique( $konto ) )
				)
			) . '</a></p>';
		}
		return $packtag;
	}

	/**
	 * Eine Gruppe der offenen Punkte mit Überschrift, Zeilen und dem Weg zum Ergänzen.
	 *
	 * @param WC_Order $o      Bestellung.
	 * @param string   $g      absender, empfaenger, position-N, angaben, sendung.
	 * @param array    $gruppe nr, p, ware, zeilen, felder, woo (etwas davon geht in WooCommerce).
	 * @param array    $stand  Stand.
	 */
	private static function gruppe_zeigen( WC_Order $o, string $g, array $gruppe, array $stand ): void {
		$p = $gruppe['p'];
		if ( 0 === strpos( $g, 'position-' ) ) {
			$name = $p ? $p->get_name() : (string) ( $stand['namen'][ $gruppe['nr'] ] ?? $gruppe['ware'] );
			/* translators: %s: Produktname */
			$titel = sprintf( __( 'Produkt: %s', 'zoll-agency' ), $name );
			if ( $p && $p->get_sku() ) {
				$titel .= ' (' . $p->get_sku() . ')';
			}
		} else {
			$titel = array(
				'absender'   => __( 'Ihr Unternehmen (Absender)', 'zoll-agency' ),
				'empfaenger' => __( 'Empfänger', 'zoll-agency' ),
				'angaben'    => __( 'Angaben für jede Ausfuhranmeldung', 'zoll-agency' ),
				'sendung'    => __( 'Weitere Angaben', 'zoll-agency' ),
			)[ $g ] ?? $g;
		}
		// Plugin-QA (Bernd 01.12.2026): „Empfänger ist eine Firma: nicht festgelegt“ bei einer Privatanschrift führte in die
		// Einstellungen, wo „Ja, wenn die Lieferanschrift einen Firmennamen hat“ schon stand; die Antwort gehört zur Bestellung
		$firma_frage = 'angaben' === $g && isset( $gruppe['zeilen']['vorpruefung.empfaenger_firma'] );
		unset( $gruppe['zeilen']['vorpruefung.empfaenger_firma'] );
		echo '<div class="zoll-agency-gruppe" id="zoll-agency-gruppe-' . esc_attr( $g ) . '" style="margin:0 0 10px;">';
		echo '<p style="margin:0;"><strong>' . esc_html( $titel ) . '</strong></p>';
		if ( $gruppe['zeilen'] ) {
			echo '<ul style="list-style:disc;margin:2px 0 4px 1.2em;">';
			foreach ( $gruppe['zeilen'] as $feld => $zeile ) {
				echo '<li data-feld="' . esc_attr( (string) $feld ) . '">' . esc_html( $zeile ) . wp_kses_post( self::info_knopf( (string) $feld, (string) ( $gruppe['gruende'][ $feld ] ?? '' ) ) );
				if ( 'angaben' === $g ) {
					self::angabe_vorschlag_zeigen( $o, (string) $feld );
				}
				if ( in_array( (string) $feld, array( 'absender.eori', 'vorpruefung.eori' ), true ) ) {
					self::eori_links();
				}
				// Plugin-Prüfung 0.1.7 (F9): eine leichte Ware in schwerer Kiste gibt es; dann bestätigt der Händler das Gewicht
				$posten = 'rohmasse_vielfach' === ( $gruppe['gruende'][ $feld ] ?? '' ) ? ( self::posten( $o )[ $gruppe['nr'] ] ?? null ) : null;
				if ( $posten ) {
					printf(
						'<br /><button type="button" class="button button-small zoll-agency-schritt zoll-agency-gewicht-ok" data-schritt="pruefen" data-gewicht="%1$s" style="white-space:normal;height:auto;margin-top:2px;">%2$s</button>',
						esc_attr( (string) (int) $posten[0] ),
						esc_html__( 'Gewicht stimmt so, erneut prüfen', 'zoll-agency' )
					);
				}
				echo '</li>';
			}
			echo '</ul>';
		}
		// Plugin-QA: den Weg in die Einstellungen nur, wenn dort etwas zu ergänzen ist (nicht bei „Warenwert der Lieferung“,
		// den es nur im Konto gibt)
		if ( 'absender' === $g || ( 'angaben' === $g && $gruppe['zeilen'] && $gruppe['woo'] ) ) {
			$anker = 'absender' === $g ? '#zoll-agency-absender' : '#zoll-agency-angaben';
			// Plugin-Pflege: fehlt nur etwas am Ort, an dem gepackt wird, direkt dorthin
			if ( 'absender' === $g && ! preg_grep( '/^warenort\./', $gruppe['felder'], PREG_GREP_INVERT ) ) {
				$anker = '#zoll-agency-packort';
			}
			$text  = 'absender' === $g ? __( 'In den Einstellungen ergänzen (Absender)', 'zoll-agency' ) : __( 'In den Einstellungen festlegen', 'zoll-agency' );
			echo '<a class="zoll-agency-link" id="zoll-agency-link-' . esc_attr( $g ) . '" href="' . esc_url( Zoll_Agency_Einstellungen::adresse_der_seite() . $anker ) . '">' . esc_html( $text ) . '</a>';
		} elseif ( 'empfaenger' === $g ) {
			$welche = '' !== (string) $o->get_shipping_country() ? __( 'Lieferadresse', 'zoll-agency' ) : __( 'Rechnungsadresse', 'zoll-agency' );
			echo '<p class="description" id="zoll-agency-hinweis-empfaenger" style="margin:0;">' . esc_html(
				sprintf(
					/* translators: %s: Lieferadresse oder Rechnungsadresse */
					__( 'Ergänzen Sie die %s dieser Bestellung (Stift neben der Überschrift), speichern Sie die Bestellung und klicken Sie „Erneut prüfen“.', 'zoll-agency' ),
					$welche
				)
			) . '</p>';
		} elseif ( 0 === strpos( $g, 'position-' ) && $p && $gruppe['woo'] ) {
			// Plugin-QA: nicht, wenn alles in dieser Gruppe nur im Konto geht (Menge in Liter); das Produkt hilft dann nicht
			$nur_versand = ! array_diff( array_map( static function ( $f ) {
				return preg_replace( '/^positionen\.\d+\./', '', $f );
			}, $gruppe['felder'] ), array( 'rohmasse' ) );
			echo '<a class="zoll-agency-produkt-link" href="' . esc_url( self::produkt_link( $p, $nur_versand ? 'versand' : 'zoll' ) ) . '" target="_blank">' . esc_html__( 'Produkt bearbeiten', 'zoll-agency' ) . '</a>';
			self::vorschlag_knopf( $p, $gruppe['vorschlag'] ?? array() );
		}
		// die Frage nach Firma oder Privatperson unter dem Weg in die Einstellungen, der zu den Zeilen darüber gehört
		if ( $firma_frage ) {
			echo '<fieldset id="zoll-agency-firma-frage" style="margin:4px 0;"><legend>' . esc_html__( 'Ist der Empfänger dieser Bestellung eine Firma?', 'zoll-agency' ) . '</legend>';
			foreach ( array(
				'ja'   => __( 'Ja, eine Firma', 'zoll-agency' ),
				'nein' => __( 'Nein, eine Privatperson', 'zoll-agency' ),
			) as $wert => $text ) {
				echo '<label style="display:block;"><input type="radio" name="zoll-agency-empfaenger-firma" value="' . esc_attr( $wert ) . '" /> ' . esc_html( $text ) . '</label>';
			}
			echo '<span class="description">' . esc_html__( 'Gilt für diese Bestellung; danach „Erneut prüfen“. Für alle Bestellungen: Einstellungen › Empfänger ist eine Firma.', 'zoll-agency' ) . '</span></fieldset>';
		}
		echo '</div>';
	}

	/**
	 * Knopf „Vorschlag … übernehmen“ und Link unter einer Angabe für jede Ausfuhranmeldung (B10).
	 *
	 * @param WC_Order $o    Bestellung.
	 * @param string   $feld Feldpfad.
	 */
	private static function angabe_vorschlag_zeigen( WC_Order $o, string $feld ): void {
		$v = self::angabe_vorschlag( $o, $feld );
		if ( ! $v ) {
			return;
		}
		if ( '' !== $v['option'] ) {
			printf(
				'<br /><button type="button" class="button button-small zoll-agency-schritt zoll-agency-einstellung" data-schritt="einstellung" data-option="%1$s" data-wert="%2$s" style="white-space:normal;height:auto;margin-top:2px;">%3$s</button>',
				esc_attr( $v['option'] ),
				esc_attr( $v['wert'] ),
				esc_html( $v['text'] )
			);
		}
		if ( '' !== $v['link'] ) {
			echo '<br /><a class="zoll-agency-angabe-link" href="' . esc_url( $v['link'] ) . '" target="_blank" rel="noopener">' . esc_html( $v['link_text'] ) . '</a>';
		}
	}

	/**
	 * „Vorschlag … übernehmen“ (B10): die Einstellung für alle Bestellungen setzen, nur erlaubte Werte, danach neu prüfen.
	 *
	 * @param WC_Order $o       Bestellung.
	 * @param string   $option  Einstellung ohne Präfix.
	 * @param string   $wert    Wert.
	 * @param string   $packtag Packtag aus dem Kasten.
	 */
	private static function einstellung_uebernehmen( WC_Order $o, string $option, string $wert, string $packtag ): void {
		$erlaubt = array(
			'zoll_portal'        => array( 'ja' ),
			'ware_kommt_zurueck' => array( 'nein' ),
			'incoterm'           => array( 'DAP' ),
			'versandweg'         => array_keys( self::VERSANDWEG_NAMEN ),
		);
		$namen   = array(
			'zoll_portal'        => __( 'Ihr Zugang zum Zollportal: Ja', 'zoll-agency' ),
			'ware_kommt_zurueck' => __( 'Ware kommt zurück: Nein', 'zoll-agency' ),
			/* translators: %s: Lieferbedingung in Alltagssprache */
			'incoterm'           => sprintf( __( 'Wer zahlt Zoll und Versand im Zielland? %s', 'zoll-agency' ), Zoll_Agency_Einstellungen::incoterm_namen()['DAP'] ),
			/* translators: %s: Versandweg */
			'versandweg'         => sprintf( __( 'Versand mit: %s', 'zoll-agency' ), self::VERSANDWEG_NAMEN[ $wert ] ?? $wert ),
		);
		if ( ! in_array( $wert, $erlaubt[ $option ] ?? array(), true ) ) {
			return;
		}
		update_option( 'zoll_agency_' . $option, $wert );
		$stand = $o->get_meta( self::META );
		if ( is_array( $stand ) && in_array( $stand['zustand'] ?? '', array( 'rueckfrage', 'bereit' ), true ) ) {
			self::pruefen( $o, $packtag );
			if ( get_transient( self::MELDUNG . get_current_user_id() . '_' . $o->get_id() ) ) {
				return; // die Meldung der Prüfung (Fehler) geht vor
			}
		}
		self::melden(
			$o,
			array(
				'art'       => 'ok',
				'text'      => sprintf(
					/* translators: %s: Einstellung und Wert */
					__( 'Übernommen in die Einstellungen: %s. Das gilt ab jetzt für alle Bestellungen; ändern können Sie es unter Einstellungen › Zoll.Agency.', 'zoll-agency' ),
					$namen[ $option ]
				),
				'link'      => Zoll_Agency_Einstellungen::adresse_der_seite() . '#zoll-agency-angaben',
				'link_text' => __( 'Einstellungen › Zoll.Agency öffnen', 'zoll-agency' ),
			)
		);
	}

	/**
	 * Preiszeilen der Schnittstelle („Diese Anmeldung ist Ihre 4. von 5 im Abo.“, Preis).
	 *
	 * @param array $stand Stand.
	 */
	private static function preis_zeigen( array $stand ): void {
		echo '<div id="zoll-agency-preis">';
		foreach ( (array) ( $stand['preis'] ?? array() ) as $z ) {
			$text = (string) ( $z['text'] ?? '' );
			if ( '' === $text && isset( $z['netto_cent'] ) ) {
				/* translators: %s: Betrag */
				$text = sprintf( __( 'Preis: %s EUR netto', 'zoll-agency' ), number_format_i18n( ( (int) $z['netto_cent'] ) / 100, 2 ) );
			}
			if ( '' !== $text ) {
				// Sprache der Oberfläche (Bernd 02.12.2026): „Dazu 1 weitere Position“ der Kasse von zoll.agency heißt im
				// Shop Artikelzeile
				$zeile = str_replace( array( ' weitere Positionen', ' weitere Position' ), array( ' weitere Artikelzeilen', ' weitere Artikelzeile' ), $text );
				echo '<p>' . esc_html( $zeile ) . ( $zeile !== $text ? wp_kses_post( Zoll_Agency_Info::knopf( 'artikelzeile' ) ) : '' ) . '</p>';
			}
			// Plugin-QA (Bernd 01.12.2026): „… in Ihrem Konto unter „Ihr Abo““ ohne Weg dorthin; der Link kam erst nach dem
			// Fehlschlag beim Erzeugen
			if ( in_array( (string) ( $z['art'] ?? '' ), array( 'ohne_zahlart', 'abo_ueberfaellig' ), true ) ) {
				echo '<p><a id="zoll-agency-preis-link" href="' . esc_url( Zoll_Agency_Api::link( '/konto/abo' ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Abo oder Zahlart im Konto hinterlegen', 'zoll-agency' ) . '</a></p>';
			}
		}
		if ( (int) ( $stand['anmeldungen'] ?? 1 ) > 1 ) {
			/* translators: %d: Anzahl */
			echo '<p>' . esc_html( sprintf( __( 'Die Sendung braucht %d Anmeldungen.', 'zoll-agency' ), (int) $stand['anmeldungen'] ) ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Erzeugt: Nummer und Downloads.
	 *
	 * @param WC_Order $o     Bestellung.
	 * @param array    $stand Stand.
	 */
	private static function erzeugt_zeigen( WC_Order $o, array $stand ): void {
		echo '<p id="zoll-agency-erzeugt"><strong>' . esc_html(
			sprintf(
				/* translators: %s: Nummer bei zoll.agency */
				__( 'Ausfuhranmeldung erzeugt (Nr. %s).', 'zoll-agency' ),
				(string) ( $stand['bestellung'] ?? '' )
			)
		) . '</strong></p><ul id="zoll-agency-dateien">';
		$namen = array(
			'datei' => __( 'Datei für das Zollportal', 'zoll-agency' ),
			'csv'   => __( 'Artikelliste (CSV)', 'zoll-agency' ),
			'xlsx'  => __( 'Artikelliste (Excel)', 'zoll-agency' ),
		);
		foreach ( $namen as $art => $name ) {
			$link = wp_nonce_url(
				admin_url( 'admin-post.php?action=' . self::DATEI . '&bestellung=' . $o->get_id() . '&art=' . $art ),
				self::DATEI . '_' . $o->get_id()
			);
			echo '<li><a id="zoll-agency-datei-' . esc_attr( $art ) . '" href="' . esc_url( $link ) . '">' . esc_html( $name ) . '</a></li>';
		}
		echo '</ul><p class="description">' . esc_html__( 'Die Datei laden Sie im Zollportal hoch und senden sie dort an den Zoll. Sie bleibt auch in Ihrem Konto bei zoll.agency.', 'zoll-agency' ) . wp_kses_post( Zoll_Agency_Info::knopf( 'datei' ) ) . '</p>';
	}

	/**
	 * Skript für die Knöpfe, nur auf der Bestellseite.
	 */
	public static function skript(): void {
		$bildschirm = get_current_screen();
		$ziel       = function_exists( 'wc_get_page_screen_id' ) ? wc_get_page_screen_id( 'shop-order' ) : 'shop_order';
		if ( ! $bildschirm || ( $ziel !== $bildschirm->id && 'shop_order' !== $bildschirm->id ) ) {
			return;
		}
		wp_enqueue_script( 'zoll-agency-bestellung', ZOLL_AGENCY_URL . 'assets/bestellung.js', array(), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-bestellung',
			'zollAgencyBestellung',
			array(
				'ziel'   => admin_url( 'admin-post.php' ),
				'aktion' => self::AKTION,
				'warten' => __( 'Bitte warten …', 'zoll-agency' ),
				// Plugin-Befunde2 (B8): Tag im Satz „frühestens Montag, 7. Dezember“, in der Sprache der Website
				'tage'   => array_map( array( $GLOBALS['wp_locale'], 'get_weekday' ), range( 0, 6 ) ),
				'monate' => array_values( $GLOBALS['wp_locale']->month ),
				/* translators: 1: Wochentag, 2: Tag, 3: Monat */
				'datum'  => __( '%1$s, %2$s. %3$s', 'zoll-agency' ),
			)
		);
	}

	/**
	 * Auf der Produktseite: Links aus dem Kasten („Produkt bearbeiten“) öffnen den Reiter „Zoll“, „Versand“ oder die
	 * Felder der Variante (assets/reiter.js, Anker #zoll-agency…).
	 */
	public static function reiter_skript(): void {
		$bildschirm = get_current_screen();
		if ( ! $bildschirm || 'product' !== $bildschirm->id ) {
			return;
		}
		wp_enqueue_script( 'zoll-agency-reiter', ZOLL_AGENCY_URL . 'assets/reiter.js', array( 'jquery' ), ZOLL_AGENCY_VERSION, true );
	}

	// -- Daten der Anmeldung -------------------------------------------------------------------------------------

	/**
	 * Straße und Hausnummer aus einer Adresszeile („Bahnhofstrasse 1“, „Musterstr. 1a“, „Musterstr.1a“, „12 Main Street“);
	 * ohne Nummer alles als Straße.
	 *
	 * @param string $zeile Adresszeile.
	 * @return array{0:string,1:string}
	 */
	public static function strasse_hausnummer( string $zeile ): array {
		$zeile = trim( preg_replace( '/\s+/', ' ', $zeile ) );
		// Plugin-QA (Bernd 01.12.2026): „Atatürk Cad. No:15/3“, „Bağdat Cd. No. 123 D:4“, „Calle Mayor Nº 5“ (Türkei,
		// Spanien): die Nummer steht hinter „No“, „Nr“, „Nº“; was danach kommt (Wohnung), bleibt an der Straße
		if ( preg_match( '/^(.*?)[\s,]*\b(?:No|Nr|N°|Nº)(?![a-zäöüß])\s*[.:]?\s*(\d+[\w\-\/]*)\s*,?\s*(.*)$/iu', $zeile, $m ) && '' !== trim( $m[1] ) ) {
			return array( trim( $m[1] . ( '' !== $m[3] ? ', ' . $m[3] : '' ), ' ,' ), $m[2] );
		}
		// Mehrere Teile mit Komma („Flat 2, 10 Example Street“, „Bahnhofstrasse 1, 2. OG“): die Nummer im hintersten Teil,
		// der eine hat (vorn wie in England oder hinten wie in Deutschland); die anderen Teile bleiben an der Straße
		if ( str_contains( $zeile, ',' ) && ! preg_match( '/\s\d+[\w\-\/]*(?:\s?[a-zA-Z])?$/u', $zeile ) ) {
			$teile = array_map( 'trim', explode( ',', $zeile ) );
			for ( $i = count( $teile ) - 1; $i >= 0; $i-- ) {
				if ( preg_match( '/^(\d+[\w\-\/]*)\s+(\D.*)$/u', $teile[ $i ], $m ) ) {
					list( $nummer, $strasse ) = array( $m[1], $m[2] );
				} elseif ( preg_match( '/^(.*?\D)\s+(\d+[\w\-\/]*(?:\s?[a-zA-Z])?)$/u', $teile[ $i ], $m ) ) {
					list( $strasse, $nummer ) = array( $m[1], $m[2] );
				} else {
					continue;
				}
				$rest = array_merge( array_slice( $teile, 0, $i ), array_slice( $teile, $i + 1 ) );
				return array( trim( $strasse . ', ' . implode( ', ', array_filter( $rest ) ), ' ,' ), $nummer );
			}
		}
		if ( preg_match( '/^(.*?\D)\s*,?\s+(\d+[\w\-\/]*(?:\s?[a-zA-Z])?)$/u', $zeile, $m ) ) {
			return array( trim( $m[1], ' ,' ), $m[2] );
		}
		if ( preg_match( '/^(.*\.)\s*(\d+[\w\-\/]*)$/u', $zeile, $m ) ) {
			return array( trim( $m[1] ), $m[2] );
		}
		if ( preg_match( '/^(\d+[\w\-\/]*)\s*,?\s+(\D.*)$/u', $zeile, $m ) ) {
			return array( $m[2], $m[1] );
		}
		return array( $zeile, '' );
	}

	/**
	 * Die Posten, die als Positionen an zoll.agency gehen, in dieser Reihenfolge: Artikel mit Menge nach Erstattungen,
	 * ohne virtuelle Produkte (Gutschein, Download).
	 *
	 * @param WC_Order $o Bestellung.
	 * @return array<int,array{0:int,1:WC_Order_Item_Product,2:float,3:WC_Product|null}>
	 */
	private static function posten( WC_Order $o ): array {
		$aus = array();
		foreach ( $o->get_items() as $item_id => $item ) {
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}
			$menge = (float) $item->get_quantity() + (float) $o->get_qty_refunded_for_item( $item_id );
			if ( $menge <= 0 ) {
				continue;
			}
			$p = $item->get_product();
			// Plugin-QA (Bernd 01.12.2026): ein Gutschein per E-Mail oder ein Download wird nicht versendet; er kam als
			// Position mit Rückfragen nach Warennummer, Gewicht und Ursprung
			if ( $p instanceof WC_Product && $p->is_virtual() ) {
				continue;
			}
			$aus[] = array( (int) $item_id, $item, $menge, $p instanceof WC_Product ? $p : null );
		}
		return $aus;
	}

	/**
	 * Besondere Maßeinheit je Warennummer der Positionen (eine Anfrage, gemerkt; ``Zoll_Agency_Felder::einheiten``).
	 *
	 * @param WC_Order $o Bestellung.
	 * @return array<string,string>
	 */
	private static function einheiten( WC_Order $o ): array {
		$nummern = array();
		foreach ( self::posten( $o ) as $posten ) {
			if ( $posten[3] ) {
				$nummern[] = Zoll_Agency_Felder::geltend( $posten[3] )['warennummer'];
			}
		}
		return Zoll_Agency_Felder::einheiten( array_filter( $nummern ) );
	}

	/**
	 * Zahl mit Punkt für JSON (höchstens 3 Nachkommastellen, ohne Nullen am Ende).
	 *
	 * @param float $zahl Zahl.
	 */
	private static function zahl( float $zahl ): string {
		return rtrim( rtrim( number_format( $zahl, 3, '.', '' ), '0' ), '.' );
	}

	/**
	 * Die Bestellung im Schema „Bestellung“ der Schnittstelle, dazu die Positionen (Name, Posten) für spätere Rückfragen.
	 *
	 * @param WC_Order $o       Bestellung.
	 * @param string   $packtag JJJJ-MM-TT.
	 * @return array{daten:array,namen:array,felder:array}
	 */
	public static function anmeldung_daten( WC_Order $o, string $packtag ): array {
		$hat_lieferung = '' !== (string) $o->get_shipping_country();
		$feld          = static function ( string $name ) use ( $o, $hat_lieferung ): string {
			$methode = ( $hat_lieferung ? 'get_shipping_' : 'get_billing_' ) . $name;
			return trim( (string) $o->$methode() );
		};
		$person        = trim( $feld( 'first_name' ) . ' ' . $feld( 'last_name' ) );
		$firma         = $feld( 'company' );
		list( $strasse, $hausnummer ) = self::strasse_hausnummer( $feld( 'address_1' ) );
		if ( '' !== $feld( 'address_2' ) ) {
			$strasse = trim( $strasse . ', ' . $feld( 'address_2' ), ', ' );
		}
		$empfaenger = array_filter(
			array(
				'name'       => mb_substr( '' !== $firma ? $firma : $person, 0, 200 ),
				'kontakt'    => '' !== $firma && '' !== $person ? mb_substr( $person, 0, 200 ) : null,
				'strasse'    => mb_substr( $strasse, 0, 200 ),
				'hausnummer' => mb_substr( $hausnummer, 0, 20 ),
				'plz'        => mb_substr( $feld( 'postcode' ), 0, 20 ),
				'ort'        => mb_substr( $feld( 'city' ), 0, 100 ),
				'land'       => self::zielgebiet( $o )[0],
			),
			static function ( $w ) {
				return null !== $w && '' !== $w;
			}
		);

		$positionen = array();
		$namen      = array();
		$felder     = array();
		$einheiten  = self::einheiten( $o );
		foreach ( self::posten( $o ) as $posten ) {
			list( $item_id, $item, $menge, $p ) = $posten;
			$w     = $p ? Zoll_Agency_Felder::geltend( $p ) : Zoll_Agency_Felder::leer();
			$wert  = max( 0.0, (float) $item->get_total() - (float) $o->get_total_refunded_for_item( $item_id ) );
			$pos   = array(
				'beschreibung' => mb_substr( wp_strip_all_tags( $item->get_name() ), 0, 300 ),
				'menge'        => self::zahl( $menge ),
				'wert'         => number_format( $wert, 2, '.', '' ),
			);
			if ( $p && '' !== (string) $p->get_sku() ) {
				$pos['artikelnummer'] = mb_substr( (string) $p->get_sku(), 0, 60 );
			}
			$nummer = substr( $w['warennummer'], 0, 8 );
			if ( '' !== $nummer ) {
				$pos['warennummer'] = $nummer;
			}
			if ( '' !== $w['ursprung'] ) {
				$pos['ursprung'] = $w['ursprung'];
			}
			if ( '' !== $w['eigenmasse'] ) {
				$pos['eigenmasse_kg'] = self::zahl( (float) $w['eigenmasse'] * $menge );
			}
			if ( $p && '' !== (string) $p->get_weight() && (float) $p->get_weight() > 0 ) {
				$pos['rohmasse_kg'] = self::zahl( (float) wc_get_weight( (float) $p->get_weight(), 'kg' ) * $menge );
			}
			// Plugin-Liter (Bernd 01.12.2026): Liter = Stück × Inhalt, Liter reiner Alkohol = Liter × % vol ÷ 100, wo die
			// Warennummer die Einheit verlangt
			$besonders = Zoll_Agency_Felder::menge_besonders( $w, $menge, $einheiten[ $nummer ] ?? '' );
			if ( '' !== $besonders ) {
				$pos['menge_besonders'] = $besonders;
			}
			$i = count( $positionen );
			// Plugin-Prüfung 0.1.7 (F9): ein bestätigtes Gewicht ab dem Zehnfachen fragt zoll.agency nicht noch einmal
			if ( $p && self::gewicht_bestaetigt( $o, (int) $item_id, $p ) && self::gewicht_vielfach( $p, (float) $w['eigenmasse'] ) ) {
				$pos['gewicht_bestaetigt']                       = true;
				$felder[ "positionen.{$i}.rohmasse_bestaetigt" ] = 'ja';
			}
			// Für „Erneut prüfen“: dieselben Angaben als Feldpfade (Zahlen mit Komma wie die Eingabe auf der Website).
			$felder[ "positionen.{$i}.warennummer" ] = $pos['warennummer'] ?? '';
			$felder[ "positionen.{$i}.ursprung" ]    = $pos['ursprung'] ?? '';
			$felder[ "positionen.{$i}.eigenmasse" ]  = str_replace( '.', ',', $pos['eigenmasse_kg'] ?? '' );
			$felder[ "positionen.{$i}.rohmasse" ]    = str_replace( '.', ',', $pos['rohmasse_kg'] ?? '' );
			$felder[ "positionen.{$i}.menge_besonders" ] = str_replace( '.', ',', $pos['menge_besonders'] ?? '' );
			$felder[ "positionen.{$i}.beschreibung" ] = $pos['beschreibung'];
			// Plugin-QA: auch Menge und Wert, sonst blieb nach einer Änderung der Bestellung der alte Stand in der Datei
			$felder[ "positionen.{$i}.menge" ] = str_replace( '.', ',', $pos['menge'] );
			$felder[ "positionen.{$i}.wert" ]  = str_replace( '.', ',', $pos['wert'] );
			$positionen[] = $pos;
			$namen[]      = $item->get_name();
		}

		$daten = array(
			'bestellnummer' => mb_substr( (string) $o->get_order_number(), 0, 60 ),
			'waehrung'      => strtoupper( (string) $o->get_currency() ),
			'empfaenger'    => $empfaenger,
			'positionen'    => $positionen,
		);
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $packtag ) ) {
			$daten['packtag']                 = $packtag;
			$felder['zeitfenster.packtag']    = $packtag;
		}
		foreach ( array( 'name', 'strasse', 'hausnummer', 'plz', 'ort', 'kontakt' ) as $n ) {
			$felder[ "empfaenger.{$n}" ] = (string) ( $empfaenger[ $n ] ?? '' );
		}
		$felder['kopf.bestimmungsland'] = self::zielgebiet( $o )[0];

		$erklaerungen = array();
		$zuordnung    = array(
			'zoll_portal'        => 'vorpruefung.portal',
			'empfaenger_firma'   => 'vorpruefung.empfaenger_firma',
			'ware_kommt_zurueck' => 'vorpruefung.rueckkehr',
		);
		foreach ( $zuordnung as $name => $pfad ) {
			$wert = Zoll_Agency_Einstellungen::wert( $name );
			if ( 'feld' === $wert ) {
				$wert = '' !== $firma ? 'ja' : '';
			}
			if ( 'empfaenger_firma' === $name && in_array( $o->get_meta( self::FIRMA ), array( 'ja', 'nein' ), true ) ) {
				$wert = (string) $o->get_meta( self::FIRMA ); // im Kasten für diese Bestellung beantwortet
			}
			if ( in_array( $wert, array( 'ja', 'nein' ), true ) ) {
				$erklaerungen[ $name ] = 'ja' === $wert;
				$felder[ $pfad ]       = $wert;
			}
		}
		if ( 'yes' === Zoll_Agency_Einstellungen::wert( 'keine_beschraenkten' ) ) {
			$erklaerungen['beschraenkte_waren'] = false;
			$felder['beschraenkt.nichts']       = 'ja';
		}
		if ( $erklaerungen ) {
			$daten['erklaerungen'] = $erklaerungen;
		}

		$absender = array();
		// Plugin-Box (Bernd 01.12.2026): Firma und Anschrift aus dem Abschnitt Absender (vorbelegt aus der Shop-Adresse);
		// gesetzt gelten sie vor den Angaben im Konto
		$grenzen = array(
			'firma'      => 200,
			'strasse'    => 200,
			'hausnummer' => 20,
			'plz'        => 10,
			'ort'        => 100,
		);
		foreach ( $grenzen as $n => $laenge ) {
			$wert = mb_substr( Zoll_Agency_Einstellungen::absender( $n ), 0, $laenge );
			if ( '' !== $wert ) {
				$absender[ $n ]             = $wert;
				$felder[ "absender.{$n}" ] = $wert;
			}
		}
		$eori     = strtoupper( preg_replace( '/\s+/', '', Zoll_Agency_Einstellungen::wert( 'eori' ) ) );
		if ( '' !== $eori ) {
			$absender['eori']           = mb_substr( $eori, 0, 20 );
			$felder['absender.eori']    = $absender['eori'];
			$felder['vorpruefung.eori'] = 'ja';
		}
		$ansprechpartner = trim( Zoll_Agency_Einstellungen::wert( 'ansprechpartner' ) );
		if ( '' !== $ansprechpartner ) {
			$absender['ansprechpartner'] = mb_substr( $ansprechpartner, 0, 100 );
			$teile                       = preg_split( '/\s+/', $ansprechpartner );
			$felder['absender.nachname'] = (string) array_pop( $teile );
			$felder['absender.vorname']  = implode( ' ', $teile );
		}
		$telefon = trim( Zoll_Agency_Einstellungen::wert( 'telefon' ) );
		if ( '' !== $telefon ) {
			$absender['telefon']         = mb_substr( $telefon, 0, 40 );
			$felder['absender.telefon'] = $absender['telefon'];
		}
		if ( $absender ) {
			$daten['absender'] = $absender;
		}
		// Plugin-Pflege (Bernd 01.12.2026): gepackt woanders als beim Absender; zoll.agency bestimmt daraus Ausfuhrzollstelle
		// und Frist wie im Konto unter „An einem anderen Ort“
		$packort = Zoll_Agency_Einstellungen::packort();
		if ( $packort ) {
			$daten['warenort']        = $packort;
			$felder['warenort.wahl'] = 'anders';
			foreach ( array( 'firma', 'strasse', 'hausnummer', 'plz', 'ort' ) as $n ) {
				$felder[ "warenort.{$n}" ] = (string) ( $packort[ $n ] ?? '' );
			}
		}

		$versandweg = Zoll_Agency_Einstellungen::wert( 'versandweg' );
		$versand    = array( 'packstuecke' => 1 );
		if ( in_array( $versandweg, Zoll_Agency_Einstellungen::PAKETDIENSTE, true ) ) {
			// Ein Feld „Versand mit“ (Bernd 01.12.2026): DHL Express, DPD, GLS, UPS, FedEx sind Paketdienste
			$versand['versandweg']         = 'paketdienst';
			$versand['paketdienst']        = $versandweg;
			$felder['versand.versandweg']  = 'paketdienst';
			$felder['versand.paketdienst'] = $versandweg;
		} elseif ( in_array( $versandweg, Zoll_Agency_Einstellungen::VERSANDWEGE, true ) ) {
			$versand['versandweg']        = $versandweg;
			$felder['versand.versandweg'] = $versandweg;
			if ( 'paketdienst' === $versandweg ) {
				// Plugin-QA: „Anderer Paketdienst“ ist eine Antwort (zoll.agency fragte sonst „Welcher Paketdienst?“, nur im
				// Konto zu beantworten); ein Name aus älteren Fassungen (Einstellung paketdienst) gilt weiter
				$versand['paketdienst']        = '' !== Zoll_Agency_Einstellungen::wert( 'paketdienst' ) ? Zoll_Agency_Einstellungen::wert( 'paketdienst' ) : 'anderer';
				$felder['versand.paketdienst'] = $versand['paketdienst'];
			}
		}
		$zahlungsart = Zoll_Agency_Einstellungen::wert( 'zahlungsart' );
		if ( in_array( $zahlungsart, Zoll_Agency_Einstellungen::ZAHLUNGSARTEN, true ) ) {
			$versand['zahlungsart']        = $zahlungsart;
			$felder['versand.zahlungsart'] = $zahlungsart;
		}
		$art = Zoll_Agency_Einstellungen::wert( 'packstueckart' );
		if ( preg_match( '/^[A-Z]{2}$/', $art ) ) {
			$versand['packstueckart']        = $art;
			$felder['versand.packstueckart'] = $art;
		}
		$felder['versand.packstuecke'] = '1';
		$daten['versand']              = $versand;
		$incoterm                      = Zoll_Agency_Einstellungen::wert( 'incoterm' );
		if ( in_array( $incoterm, Zoll_Agency_Einstellungen::INCOTERMS, true ) ) {
			$daten['incoterm']                 = $incoterm;
			$felder['lieferbedingung.incoterm'] = $incoterm;
		}
		return array(
			'daten'  => $daten,
			'namen'  => $namen,
			'felder' => $felder,
		);
	}

	// -- Schritte ------------------------------------------------------------------------------------------------

	/**
	 * Meldung für den nächsten Aufruf der Bestellseite merken.
	 *
	 * @param WC_Order $o Bestellung.
	 * @param array    $m Meldung.
	 */
	private static function melden( WC_Order $o, array $m ): void {
		set_transient( self::MELDUNG . get_current_user_id() . '_' . $o->get_id(), $m, 10 * MINUTE_IN_SECONDS );
	}

	/**
	 * Das Gewicht dieser Posten als bestätigt merken (F9), mit dem Wert, der jetzt im Reiter Versand steht.
	 *
	 * @param WC_Order $o   Bestellung.
	 * @param int[]    $ids Posten-IDs.
	 */
	public static function gewicht_merken( WC_Order $o, array $ids ): void {
		$ok = $o->get_meta( self::GEWICHT_OK );
		$ok = is_array( $ok ) ? $ok : array();
		foreach ( self::posten( $o ) as $posten ) {
			if ( $posten[3] && in_array( (int) $posten[0], $ids, true ) ) {
				$ok[ (int) $posten[0] ] = (string) $posten[3]->get_weight();
			}
		}
		$o->update_meta_data( self::GEWICHT_OK, $ok );
		$o->save();
	}

	/**
	 * Den Stand der Schnittstelle an der Bestellung speichern.
	 *
	 * @param WC_Order $o       Bestellung.
	 * @param array    $antwort AnmeldungStand.
	 * @param array    $mehr    namen, packtag.
	 */
	private static function stand_merken( WC_Order $o, array $antwort, array $mehr = array() ): array {
		$alt   = $o->get_meta( self::META );
		$alt   = is_array( $alt ) ? $alt : array();
		$stand = array(
			'id'            => (string) ( $antwort['id'] ?? ( $alt['id'] ?? '' ) ),
			'zustand'       => (string) ( $antwort['zustand'] ?? '' ),
			'rueckfragen'   => array_slice( (array) ( $antwort['rueckfragen'] ?? array() ), 0, 50 ),
			'ergaenzen_url' => (string) ( $antwort['ergaenzen_url'] ?? '' ),
			'ende'          => is_array( $antwort['ende'] ?? null ) ? $antwort['ende'] : null,
			'preis'         => (array) ( $antwort['preis'] ?? array() ),
			'anmeldungen'   => (int) ( $antwort['anmeldungen'] ?? 1 ),
			'bestellung'    => (string) ( $antwort['bestellung'] ?? '' ),
			'namen'         => $mehr['namen'] ?? ( $alt['namen'] ?? array() ),
			'packtag'       => $mehr['packtag'] ?? ( $alt['packtag'] ?? '' ),
			'abdruck'       => $mehr['abdruck'] ?? ( $alt['abdruck'] ?? '' ),
			'abdruck_bestellung' => $mehr['abdruck_bestellung'] ?? ( $alt['abdruck_bestellung'] ?? '' ),
			'anzahl'        => $mehr['anzahl'] ?? ( $alt['anzahl'] ?? null ),
			'schluessel'    => Zoll_Agency_Api::schluessel_anfang(),
			'stand'         => time(),
		);
		$o->update_meta_data( self::META, $stand );
		if ( 'erzeugt' === $stand['zustand'] && 'erzeugt' !== ( $alt['zustand'] ?? '' ) ) {
			$o->add_order_note(
				sprintf(
					/* translators: %s: Nummer bei zoll.agency */
					__( 'Ausfuhranmeldung erzeugt (zoll.agency, Nr. %s)', 'zoll-agency' ),
					$stand['bestellung']
				)
			);
		}
		$o->save();
		return $stand;
	}

	/**
	 * Fehler der Schnittstelle als Meldung (Plugin-Meldungen, Bernd 02.12.2026): was los ist und wo man es behebt
	 * (``Zoll_Agency_Api::fehlertext``), dazu je Schritt, was mit der Anmeldung ist und was als Nächstes zu tun ist. Beim
	 * Erzeugen ohne Antwort weiß der Shop nicht, ob gebucht wurde; ein zweiter Klick bucht nicht doppelt (die Schnittstelle
	 * gibt dann den Stand zurück).
	 *
	 * @param WC_Order $o       Bestellung.
	 * @param array    $a       Ergebnis von Zoll_Agency_Api::aufruf.
	 * @param string   $schritt anlegen, pruefen, erzeugen, herunterladen.
	 * @param array    $namen   Namen der Artikel je Position (für die Felder einer abgelehnten Eingabe).
	 */
	private static function fehler_melden( WC_Order $o, array $a, string $schritt = 'anlegen', array $namen = array() ): void {
		$art     = (string) ( $a['art'] ?? '' );
		$text    = (string) $a['fehler'];
		$nachher = '';
		$link = array( (string) ( $a['link'] ?? '' ), (string) ( $a['link_text'] ?? '' ) );
		if ( '' === $text ) {
			// Antwort ohne Fehlerstatus, aber nicht lesbar (etwa eine Seite eines Proxys statt JSON)
			$art  = 'stoerung';
			$text = __( 'Bei zoll.agency ist gerade eine Störung. Bitte in einigen Minuten erneut versuchen; hält sie an, schreiben Sie uns.', 'zoll-agency' );
			$link = array( Zoll_Agency_Api::link( '/kontakt' ), __( 'Kontakt zu zoll.agency', 'zoll-agency' ) );
		}
		$felder = array();
		if ( 'eingabe' === $art ) {
			$json = is_array( $a['json'] ) ? $a['json'] : array();
			foreach ( (array) ( $json['felder'] ?? array() ) as $f ) {
				$satz = is_array( $f ) ? self::eingabe_satz( $o, $f, $namen ) : array();
				if ( $satz && ! in_array( $satz['text'], array_column( $felder, 'text' ), true ) ) {
					$felder[] = $satz;
				}
			}
			$text .= ' ' . ( $felder
				? __( 'Das stimmt nicht:', 'zoll-agency' )
				: __( 'Welche Angabe es ist, hat zoll.agency nicht mitgeteilt.', 'zoll-agency' ) );
			$link = array( Zoll_Agency_Api::link( '/kontakt' ), __( 'Kontakt zu zoll.agency', 'zoll-agency' ) );
		}
		$offen = 'erzeugen' === $schritt && in_array( $art, array( 'zeit', 'stoerung' ), true );
		if ( $offen ) {
			$folge = __( 'Ob die Anmeldung trotzdem erzeugt wurde, sehen Sie nach einem erneuten Klick auf „Verbindlich erzeugen“: Gebucht wird sie höchstens einmal.', 'zoll-agency' );
		} elseif ( 'erzeugen' === $schritt ) {
			$folge = __( 'Erzeugt und gebucht wurde nichts. Ist das behoben, hier erneut „Verbindlich erzeugen“ klicken.', 'zoll-agency' );
		} elseif ( 'herunterladen' === $schritt ) {
			$folge = __( 'Die Ausfuhranmeldung ist erzeugt und bleibt in Ihrem Konto bei zoll.agency; bitte später erneut herunterladen.', 'zoll-agency' );
		} elseif ( in_array( $art, array( 'eingabe', 'weg', 'grenze', 'schluessel' ), true ) ) {
			$folge = ''; // der Text sagt schon, dass nichts angekommen ist
		} else {
			$folge = __( 'Gebucht wurde nichts.', 'zoll-agency' );
		}
		if ( 'eingabe' === $art ) {
			$nachher = __( 'Gebucht wurde nichts. Prüfen Sie diese Angaben an der Bestellung bzw. am Produkt und klicken Sie erneut. Bleibt die Meldung, schreiben Sie uns mit der Bestellnummer.', 'zoll-agency' );
		}
		self::melden(
			$o,
			array(
				'art'       => in_array( $art, array( 'abo', 'grenze' ), true ) ? 'hinweis' : 'fehler',
				'text'      => trim( $text . ( $felder ? '' : ' ' . $folge ) ),
				'felder'    => array_slice( $felder, 0, 20 ),
				'nachher'   => '' !== $nachher ? $nachher : ( $felder ? $folge : '' ),
				'link'      => $link[0],
				'link_text' => $link[1],
				'quelle'    => $art,
			) + ( 'schluessel' === $art ? array(
				'link2'      => Zoll_Agency_Einstellungen::adresse_der_seite(),
				'link2_text' => __( 'Einstellungen › Zoll.Agency öffnen (Schlüssel eintragen)', 'zoll-agency' ),
			) : array() )
		);
	}

	/**
	 * Ein abgelehntes Feld als Satz, was nicht stimmt, mit dem Weg dorthin (Plugin-Prüfung 0.1.7, F2, Bernd 02.12.2026:
	 * „Betroffen: … Preis / Empfänger: Lieferland“ sagte nicht, was falsch ist). Die Art des Fehlers und die Grenze
	 * schickt zoll.agency in ``felder`` (``art``, ``grenze``); ältere Fassungen nur den englischen Text, der dann gelesen
	 * wird. Leer, wenn das Feld im Shop keinen Namen hat.
	 *
	 * @param WC_Order $o     Bestellung.
	 * @param array    $f     feld, text, art, grenze.
	 * @param array    $namen Namen der Artikel je Position.
	 * @return array{text?:string,link?:string,link_text?:string,neu?:bool}
	 */
	private static function eingabe_satz( WC_Order $o, array $f, array $namen ): array {
		$feld   = preg_replace( '/^body\./', '', (string) ( $f['feld'] ?? '' ) );
		$lesbar = self::feld_lesbar( $feld, $namen );
		if ( '' === $lesbar ) {
			return array();
		}
		list( $art, $grenze ) = self::eingabe_art( $f );
		$zahl = is_numeric( $grenze ) ? self::zahl_text( (float) $grenze ) : $grenze;
		$null = is_numeric( $grenze ) && 0.0 === (float) $grenze;
		if ( preg_match( '/(^|\.)land$/', $feld ) && 'missing' !== $art ) {
			// Testprotokoll 0.1.7 (Bernd 02.12.2026): „Lieferland ist zu lang: höchstens 2 Zeichen“ versteht kein Händler
			/* translators: %s: Feld, etwa „Empfänger: Lieferland“ */
			$satz = sprintf( __( '%s ist kein gültiges Land. Bitte in der Adresse der Bestellung das Land aus der Liste wählen.', 'zoll-agency' ), $lesbar );
		} elseif ( 'missing' === $art || ( 'string_too_short' === $art && (int) $grenze <= 1 ) ) {
			/* translators: %s: Feld, etwa „Empfänger: Lieferland“ */
			$satz = sprintf( __( '%s fehlt.', 'zoll-agency' ), $lesbar );
		} elseif ( 'greater_than' === $art && $null ) {
			/* translators: %s: Feld, etwa „Artikel „Buch“: Menge“ */
			$satz = sprintf( __( '%s fehlt oder ist 0.', 'zoll-agency' ), $lesbar );
		} elseif ( 'greater_than_equal' === $art && $null ) {
			/* translators: %s: Feld, etwa „Artikel „Buch“: Preis“ */
			$satz = sprintf( __( '%s fehlt oder ist kleiner als 0.', 'zoll-agency' ), $lesbar );
		} elseif ( in_array( $art, array( 'greater_than', 'greater_than_equal' ), true ) ) {
			/* translators: 1: Feld, 2: kleinster Wert */
			$satz = sprintf( __( '%1$s ist zu klein: mindestens %2$s.', 'zoll-agency' ), $lesbar, $zahl );
		} elseif ( in_array( $art, array( 'less_than', 'less_than_equal' ), true ) ) {
			/* translators: 1: Feld, 2: größter Wert */
			$satz = sprintf( __( '%1$s ist zu groß: höchstens %2$s.', 'zoll-agency' ), $lesbar, $zahl );
		} elseif ( 'string_too_long' === $art ) {
			/* translators: 1: Feld, 2: Zahl der Zeichen */
			$satz = sprintf( __( '%1$s ist zu lang: höchstens %2$s Zeichen.', 'zoll-agency' ), $lesbar, $zahl );
		} elseif ( 'string_too_short' === $art ) {
			/* translators: 1: Feld, 2: Zahl der Zeichen */
			$satz = sprintf( __( '%1$s ist zu kurz: mindestens %2$s Zeichen.', 'zoll-agency' ), $lesbar, $zahl );
		} elseif ( preg_match( '/_parsing$|_type$|pattern|^value_error$|^literal_error$|^enum$/', $art ) ) {
			/* translators: %s: Feld */
			$satz = sprintf( __( '%s hat nicht die richtige Form.', 'zoll-agency' ), $lesbar );
		} else {
			/* translators: %s: Feld */
			$satz = sprintf( __( '%s stimmt nicht.', 'zoll-agency' ), $lesbar );
		}
		$aus = array( 'text' => $satz );
		// der Weg dorthin: Preis, Menge und Adresse an der Bestellung, alles andere am Produkt bzw. in den Einstellungen
		if ( preg_match( '/^positionen\.(\d+)\.(\w+)/', $feld, $m ) && ! in_array( $m[2], array( 'menge', 'wert' ), true ) ) {
			$posten = self::posten( $o )[ (int) $m[1] ] ?? null;
			if ( $posten && $posten[3] ) {
				$aus += array(
					'link'      => self::produkt_link( $posten[3], 'rohmasse_kg' === $m[2] ? 'versand' : 'zoll' ),
					'link_text' => __( 'Produkt bearbeiten', 'zoll-agency' ),
					'neu'       => true,
				);
			}
		} elseif ( 0 === strpos( $feld, 'absender.' ) ) {
			$aus += array(
				'link'      => Zoll_Agency_Einstellungen::adresse_der_seite() . '#zoll-agency-absender',
				'link_text' => __( 'In den Einstellungen ändern', 'zoll-agency' ),
			);
		} elseif ( 'waehrung' === $feld ) {
			$aus += array(
				'link'      => admin_url( 'admin.php?page=wc-settings&tab=general' ),
				'link_text' => __( 'Einstellungen von WooCommerce öffnen', 'zoll-agency' ),
			);
		} elseif ( 'packtag' !== $feld && $o->get_id() ) {
			$aus += array(
				'link'      => $o->get_edit_order_url() . '#order_data',
				'link_text' => __( 'Bestellung bearbeiten', 'zoll-agency' ),
			);
		}
		return $aus;
	}

	/**
	 * Art und Grenze eines abgelehnten Felds; bei älteren zoll.agency aus dem englischen Text.
	 *
	 * @param array $f feld, text, art, grenze.
	 * @return array{0:string,1:string}
	 */
	private static function eingabe_art( array $f ): array {
		$art    = (string) ( $f['art'] ?? '' );
		$grenze = (string) ( $f['grenze'] ?? '' );
		if ( '' !== $art ) {
			return array( $art, $grenze );
		}
		$muster = array(
			'/^Field required/'                   => 'missing',
			'/greater than or equal to ([\d.]+)/' => 'greater_than_equal',
			'/greater than ([\d.]+)/'             => 'greater_than',
			'/less than or equal to ([\d.]+)/'    => 'less_than_equal',
			'/less than ([\d.]+)/'                => 'less_than',
			'/at most (\d+) character/'           => 'string_too_long',
			'/at least (\d+) character/'          => 'string_too_short',
			'/match pattern|valid (number|decimal|date|integer)/' => 'string_pattern_mismatch',
		);
		foreach ( $muster as $m => $a ) {
			if ( preg_match( $m, (string) ( $f['text'] ?? '' ), $treffer ) ) {
				return array( $a, rtrim( (string) ( $treffer[1] ?? '' ), '.' ) );
			}
		}
		return array( '', '' );
	}

	/**
	 * Ein Feld der Schnittstelle so, wie es in WooCommerce heißt („Artikel „Holzeisenbahn“: Preis“), leer, wenn es dafür
	 * keinen Namen gibt (dann steht es nicht da, statt als „positionen.0.wert“).
	 *
	 * @param string $feld  Feldpfad, etwa positionen.0.wert.
	 * @param array  $namen Namen der Artikel je Position.
	 */
	private static function feld_lesbar( string $feld, array $namen ): string {
		$feld  = preg_replace( '/^body\./', '', $feld );
		$extra = array(
			'positionen.menge'           => __( 'Menge', 'zoll-agency' ),
			'positionen.wert'            => __( 'Preis', 'zoll-agency' ),
			'positionen.artikelnummer'   => __( 'Artikelnummer', 'zoll-agency' ),
			'positionen.eigenmasse_kg'   => __( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' ),
			'positionen.rohmasse_kg'     => __( 'Gewicht (Reiter Versand)', 'zoll-agency' ),
			'positionen.menge_besonders' => __( 'Inhalt je Stück (Liter) oder Alkoholgehalt (% vol)', 'zoll-agency' ),
			'empfaenger.land'            => __( 'Lieferland', 'zoll-agency' ),
			'empfaenger.kontakt'         => __( 'Name des Empfängers', 'zoll-agency' ),
			'waehrung'                   => __( 'Währung des Shops', 'zoll-agency' ),
			'bestellnummer'              => __( 'Bestellnummer', 'zoll-agency' ),
			'packtag'                    => __( 'Ware steht bereit am', 'zoll-agency' ),
		);
		if ( preg_match( '/^positionen\.(\d+)\.(\w+)/', $feld, $m ) ) {
			$schluessel = 'positionen.' . $m[2];
			$name       = $extra[ $schluessel ] ?? self::feldname( $schluessel )[0];
			$artikel    = (string) ( $namen[ (int) $m[1] ] ?? '' );
			if ( '' === $name ) {
				return '';
			}
			return '' !== $artikel
				/* translators: 1: Name des Artikels, 2: Feld */
				? sprintf( __( 'Artikel „%1$s“: %2$s', 'zoll-agency' ), $artikel, $name )
				/* translators: 1: Nummer des Artikels in der Bestellung, 2: Feld */
				: sprintf( __( 'Artikel %1$d: %2$s', 'zoll-agency' ), (int) $m[1] + 1, $name );
		}
		$name = $extra[ $feld ] ?? self::feldname( preg_replace( '/^absender\.ansprechpartner$/', 'absender.vorname', $feld ) )[0];
		if ( '' === $name ) {
			return '';
		}
		if ( 0 === strpos( $feld, 'empfaenger.' ) ) {
			/* translators: %s: Feld der Anschrift */
			return sprintf( __( 'Empfänger: %s', 'zoll-agency' ), $name );
		}
		if ( 0 === strpos( $feld, 'absender.' ) ) {
			/* translators: %s: Feld der Einstellungen */
			return sprintf( __( 'Absender in den Einstellungen: %s', 'zoll-agency' ), $name );
		}
		return $name;
	}

	/**
	 * Ein Schritt aus dem Kasten (admin-post.php, POST mit Nonce je Bestellung).
	 */
	public static function schritt(): void {
		if ( ! current_user_can( Zoll_Agency_Einstellungen::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die WooCommerce verwalten (Shop-Manager oder Administrator).', 'zoll-agency' ), 403 );
		}
		$id = isset( $_POST['bestellung'] ) ? absint( $_POST['bestellung'] ) : 0;
		check_admin_referer( self::AKTION . '_' . $id, 'zoll_agency_nonce' );
		$o = wc_get_order( $id );
		if ( ! $o instanceof WC_Order ) {
			wp_die( esc_html__( 'Diese Bestellung gibt es nicht (mehr). Bitte öffnen Sie sie neu unter WooCommerce › Bestellungen.', 'zoll-agency' ), 404 );
		}
		$schritt = isset( $_POST['schritt'] ) ? sanitize_key( wp_unslash( $_POST['schritt'] ) ) : '';
		$packtag = isset( $_POST['packtag'] ) ? sanitize_text_field( wp_unslash( $_POST['packtag'] ) ) : '';
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $packtag ) ) {
			$packtag = '';
		}
		$firma = isset( $_POST['empfaenger_firma'] ) ? sanitize_key( wp_unslash( $_POST['empfaenger_firma'] ) ) : '';
		if ( in_array( $firma, array( 'ja', 'nein' ), true ) ) {
			$o->update_meta_data( self::FIRMA, $firma );
			$o->save();
		}
		// Plugin-Prüfung 0.1.7 (F9): „OK“ in der Nachfrage bzw. „Gewicht stimmt so“ bestätigt das Gewicht dieser Posten
		$gewicht_ok = isset( $_POST['gewicht_ok'] ) ? array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['gewicht_ok'] ) ) ) ) : array();
		if ( $gewicht_ok ) {
			self::gewicht_merken( $o, $gewicht_ok );
		}
		if ( in_array( $schritt, self::SCHRITTE, true ) && self::ausserhalb_der_eu( $o ) ) {
			match ( $schritt ) {
				'anlegen'   => self::anlegen( $o, $packtag ),
				'pruefen'   => self::pruefen( $o, $packtag ),
				'erzeugen'  => self::erzeugen( $o ),
				'vorschlag' => self::vorschlag_uebernehmen( $o, isset( $_POST['produkt'] ) ? absint( $_POST['produkt'] ) : 0, $packtag ),
				// Plugin-Befunde2 (B10): Vorschlag für eine Angabe jeder Anmeldung
				'einstellung' => self::einstellung_uebernehmen( $o, isset( $_POST['option'] ) ? sanitize_key( wp_unslash( $_POST['option'] ) ) : '', isset( $_POST['wert'] ) ? sanitize_text_field( wp_unslash( $_POST['wert'] ) ) : '', $packtag ),
			};
		}
		wp_safe_redirect( $o->get_edit_order_url() );
		exit;
	}

	/**
	 * „Vorschlag übernehmen“ (Plugin-Pflege, Bernd 01.12.2026): den Vorschlag für ein Produkt dieser Bestellung neu holen
	 * und nur in leere Felder schreiben (Recht edit_product), danach die Rückfragen neu prüfen, wenn es schon eine Anmeldung
	 * gibt.
	 *
	 * @param WC_Order $o          Bestellung.
	 * @param int      $produkt_id Produkt oder Variante.
	 * @param string   $packtag    Packtag aus dem Kasten.
	 */
	private static function vorschlag_uebernehmen( WC_Order $o, int $produkt_id, string $packtag ): void {
		$p = null;
		foreach ( self::posten( $o ) as $posten ) {
			if ( $posten[3] && $posten[3]->get_id() === $produkt_id ) {
				$p = $posten[3];
			}
		}
		if ( ! $p || ! current_user_can( 'edit_product', $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() ) ) {
			self::melden(
				$o,
				array(
					'art'  => 'fehler',
					'text' => __( 'Keine Berechtigung, dieses Produkt zu bearbeiten. Den Vorschlag übernehmen kann, wer Produkte bearbeiten darf (Shop-Manager oder Administrator).', 'zoll-agency' ),
				)
			);
			return;
		}
		$vorschlag = Zoll_Agency_Felder::vorschlaege( array( array( $p, self::einheit_von( $p ) ) ) )[ $p->get_id() ] ?? array();
		$gesetzt   = $vorschlag ? Zoll_Agency_Felder::uebernehmen( $p, $vorschlag ) : array();
		$stand     = $o->get_meta( self::META );
		if ( $gesetzt && is_array( $stand ) && in_array( $stand['zustand'] ?? '', array( 'rueckfrage', 'bereit' ), true ) ) {
			self::pruefen( $o, $packtag );
			if ( get_transient( self::MELDUNG . get_current_user_id() . '_' . $o->get_id() ) ) {
				return; // die Meldung der Prüfung (Fehler) geht vor
			}
		}
		self::melden(
			$o,
			$gesetzt
				? array(
					'art'  => 'ok',
					'text' => sprintf(
						/* translators: 1: Produktname, 2: übernommene Werte */
						__( 'Übernommen in „%1$s“: %2$s.', 'zoll-agency' ),
						$p->get_name(),
						Zoll_Agency_Felder::vorschlag_text( array_intersect_key( $vorschlag, array_flip( $gesetzt ) ) )
					) . ( in_array( 'eigenmasse', $gesetzt, true ) ? ' ' . __( 'Das Gewicht ohne Verpackung ist geschätzt; bitte ein Stück ohne Flasche wiegen und im Reiter „Zoll“ eintragen.', 'zoll-agency' ) : '' ),
				)
				: array(
					'art'  => 'hinweis',
					'text' => __( 'Nichts übernommen: Die Felder sind inzwischen ausgefüllt oder zoll.agency hat keinen Vorschlag.', 'zoll-agency' ),
				)
		);
	}

	/**
	 * POST /anmeldungen (Doppelschutz: Idempotency-Key = Bestellnummer).
	 *
	 * @param WC_Order $o       Bestellung.
	 * @param string   $packtag Packtag.
	 */
	private static function anlegen( WC_Order $o, string $packtag ): void {
		$d = self::anmeldung_daten( $o, $packtag );
		if ( ! $d['daten']['positionen'] ) {
			self::melden(
				$o,
				array(
					'art'  => 'fehler',
					'text' => self::nur_ohne_versand(),
				)
			);
			return;
		}
		if ( count( $d['daten']['positionen'] ) > self::POSITIONEN_HOECHSTENS ) {
			self::melden(
				$o,
				array(
					'art'  => 'fehler',
					/* translators: %d: höchste Zahl der Artikel */
					'text'      => sprintf( __( 'Eine Ausfuhranmeldung über das Plugin hat höchstens %d verschiedene Artikel. Teilen Sie größere Bestellungen auf mehrere Anmeldungen im Konto bei zoll.agency auf; gesendet wurde nichts.', 'zoll-agency' ), self::POSITIONEN_HOECHSTENS ),
					'link'      => Zoll_Agency_Api::link( '/konto' ),
					'link_text' => __( 'Konto bei zoll.agency öffnen', 'zoll-agency' ),
				)
			);
			return;
		}
		$a = Zoll_Agency_Api::aufruf( 'POST', '/anmeldungen', $d['daten'], true, array( 'Idempotency-Key' => $d['daten']['bestellnummer'] ) );
		if ( '' !== $a['fehler'] || ! is_array( $a['json'] ) ) {
			self::fehler_melden( $o, $a, 'anlegen', $d['namen'] );
			return;
		}
		self::stand_merken(
			$o,
			$a['json'],
			array(
				'namen'   => $d['namen'],
				'packtag' => $packtag,
			) + self::abdruck( $d )
		);
	}

	/**
	 * „Erneut prüfen“: offene Punkte, die der Shop kennt, per PATCH nachtragen, dann den Stand holen.
	 *
	 * @param WC_Order $o       Bestellung.
	 * @param string   $packtag Packtag.
	 */
	private static function pruefen( WC_Order $o, string $packtag ): void {
		$stand = $o->get_meta( self::META );
		if ( ! is_array( $stand ) || empty( $stand['id'] ) ) {
			self::anlegen( $o, $packtag );
			return;
		}
		$pfad    = '/anmeldungen/' . rawurlencode( (string) $stand['id'] );
		$d       = self::anmeldung_daten( $o, $packtag );
		$packtag = '' !== $packtag ? $packtag : (string) ( $stand['packtag'] ?? '' );
		if ( in_array( $stand['zustand'] ?? '', array( 'rueckfrage', 'bereit' ), true ) ) {
			// Plugin-QA (Bernd 01.12.2026): andere Zahl an Artikeln als beim Erstellen. Ein PATCH legt keine Positionen
			// an; die Anmeldung wird verworfen und neu erstellt (vorher gab dieselbe Bestellnummer den alten Stand zurück)
			if ( isset( $stand['anzahl'] ) && (int) $stand['anzahl'] !== count( $d['daten']['positionen'] ) ) {
				$v = Zoll_Agency_Api::aufruf( 'DELETE', $pfad );
				if ( '' !== $v['fehler'] && 404 !== $v['status'] ) {
					self::fehler_melden( $o, $v, 'pruefen', $d['namen'] );
					return;
				}
				$o->delete_meta_data( self::META );
				$o->save();
				self::anlegen( $o, $packtag );
				if ( is_array( $o->get_meta( self::META ) ) && $o->get_meta( self::META ) ) {
					self::melden(
						$o,
						array(
							'art'  => 'hinweis',
							'text' => __( 'Die Bestellung hat inzwischen andere Artikel. Die Anmeldung ist deshalb neu erstellt; was Sie im Konto bei zoll.agency ergänzt hatten, fragt der Kasten gegebenenfalls neu.', 'zoll-agency' ),
						)
					);
				}
				return;
			}
			// „Erneut prüfen übernimmt, was Sie inzwischen an Produkten, Bestellung oder Einstellungen ergänzt haben“: alle
			// Angaben, die der Shop kennt, nicht nur die offenen (Plugin-QA: geänderte Menge und Anschrift kamen nie an)
			$felder = array_filter(
				$d['felder'],
				static function ( $w ) {
					return '' !== $w;
				}
			);
			$a      = Zoll_Agency_Api::aufruf( 'PATCH', $pfad, array( 'felder' => $felder ) );
			if ( 404 === $a['status'] ) {
				self::unbekannt( $o, $stand );
				return;
			}
			if ( '' !== $a['fehler'] && 409 !== $a['status'] ) {
				self::fehler_melden( $o, $a, 'pruefen', $d['namen'] );
				return;
			}
		}
		$a = Zoll_Agency_Api::aufruf( 'GET', $pfad );
		if ( 404 === $a['status'] ) {
			self::unbekannt( $o, $stand );
			return;
		}
		if ( '' !== $a['fehler'] || ! is_array( $a['json'] ) ) {
			self::fehler_melden( $o, $a, 'pruefen', $d['namen'] );
			return;
		}
		$mehr = array( 'packtag' => $packtag );
		if ( 'erzeugt' !== ( $a['json']['zustand'] ?? '' ) ) {
			$mehr += self::abdruck( $d );
		}
		self::stand_merken( $o, $a['json'], $mehr );
	}

	/**
	 * Was die Anmeldung über die Bestellung weiß: ein Abdruck von Empfänger und Positionen und die Zahl der Positionen,
	 * um eine spätere Änderung der Bestellung zu erkennen (Plugin-QA, Bernd 01.12.2026).
	 *
	 * ``abdruck_bestellung`` nur aus der Bestellung selbst (Anschrift, Artikel, Mengen, Werte), ohne die Zollangaben der Produkte:
	 * Ändert der Shop nach dem Erzeugen ein Produkt für spätere Bestellungen, ist diese Bestellung nicht geändert.
	 *
	 * @param array $d Ergebnis von anmeldung_daten.
	 * @return array{abdruck:string,abdruck_bestellung:string,anzahl:int}
	 */
	private static function abdruck( array $d ): array {
		$nur_bestellung = array_map(
			static function ( $p ) {
				return array_intersect_key( $p, array_flip( array( 'beschreibung', 'menge', 'wert', 'artikelnummer' ) ) );
			},
			$d['daten']['positionen']
		);
		return array(
			'abdruck'            => md5( (string) wp_json_encode( array( $d['daten']['empfaenger'], $d['daten']['positionen'] ) ) ),
			'abdruck_bestellung' => md5( (string) wp_json_encode( array( $d['daten']['empfaenger'], $nur_bestellung ) ) ),
			'anzahl'             => count( $d['daten']['positionen'] ),
		);
	}

	/**
	 * Ob die Bestellung seit dem letzten Abgleich mit zoll.agency geändert wurde (Artikel, Mengen, Werte, Zollangaben,
	 * Empfänger). Ohne Abdruck (Stand aus 0.1.1) nicht.
	 *
	 * @param WC_Order $o     Bestellung.
	 * @param array    $stand Stand.
	 */
	public static function geaendert( WC_Order $o, array $stand ): bool {
		$art = 'erzeugt' === ( $stand['zustand'] ?? '' ) ? 'abdruck_bestellung' : 'abdruck';
		return ! empty( $stand[ $art ] ) && self::abdruck( self::anmeldung_daten( $o, '' ) )[ $art ] !== $stand[ $art ];
	}

	/**
	 * zoll.agency kennt die Anmeldung nicht: anderer Schlüssel (anderes Konto) oder nicht mehr da. Stand vergessen.
	 *
	 * @param WC_Order $o     Bestellung.
	 * @param array    $stand Stand.
	 */
	private static function unbekannt( WC_Order $o, array $stand ): void {
		$o->delete_meta_data( self::META );
		$o->save();
		// Plugin-QA: nach einem Wechsel des Schlüssels hieß es „nach 30 Tagen gelöscht“ bzw. „Das gibt es nicht“
		$anderer = ! empty( $stand['schluessel'] ) && Zoll_Agency_Api::schluessel_anfang() !== $stand['schluessel'];
		self::melden(
			$o,
			array(
				'art'  => 'hinweis',
				'text' => $anderer
					? __( 'Diese Anmeldung wurde mit einem anderen Registrierungsschlüssel erstellt und gehört zu einem anderen Konto bei zoll.agency. Bitte mit dem jetzigen Schlüssel neu erstellen.', 'zoll-agency' )
					: __( 'zoll.agency kennt diese Anmeldung nicht mehr (nicht erzeugte Anmeldungen werden nach 30 Tagen gelöscht). Bitte neu erstellen.', 'zoll-agency' ),
			)
		);
	}

	/**
	 * POST /anmeldungen/{id}/erzeugen: bucht genau einmal.
	 *
	 * @param WC_Order $o Bestellung.
	 */
	private static function erzeugen( WC_Order $o ): void {
		$stand = $o->get_meta( self::META );
		if ( ! is_array( $stand ) || empty( $stand['id'] ) ) {
			return;
		}
		if ( self::geaendert( $o, $stand ) ) {
			// Plugin-QA: sonst entstand eine Datei mit dem alten Stand (anderer Tab, Seite vor der Änderung geladen)
			self::melden(
				$o,
				array(
					'art'  => 'fehler',
					'text' => __( 'Die Bestellung wurde seit der letzten Prüfung geändert. Bitte zuerst „Erneut prüfen“; erzeugt wurde nichts.', 'zoll-agency' ),
				)
			);
			return;
		}
		$a = Zoll_Agency_Api::aufruf( 'POST', '/anmeldungen/' . rawurlencode( (string) $stand['id'] ) . '/erzeugen', null, true, array(), 90 );
		if ( 409 === $a['status'] && is_array( $a['json'] ) && 'rueckfrage' === ( $a['json']['code'] ?? '' ) ) {
			self::stand_merken(
				$o,
				array(
					'id'            => $stand['id'],
					'zustand'       => 'rueckfrage',
					'rueckfragen'   => $a['json']['felder'] ?? array(),
					'ergaenzen_url' => $a['json']['ergaenzen_url'] ?? '',
				)
			);
			return;
		}
		if ( '' !== $a['fehler'] || ! is_array( $a['json'] ) ) {
			self::fehler_melden( $o, $a, 'erzeugen', (array) ( $stand['namen'] ?? array() ) );
			return;
		}
		self::stand_merken( $o, $a['json'] );
	}

	/**
	 * Datei oder Positionsliste vom Server holen und durchreichen.
	 */
	public static function herunterladen(): void {
		if ( ! current_user_can( Zoll_Agency_Einstellungen::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die WooCommerce verwalten (Shop-Manager oder Administrator).', 'zoll-agency' ), 403 );
		}
		$id = isset( $_GET['bestellung'] ) ? absint( $_GET['bestellung'] ) : 0;
		check_admin_referer( self::DATEI . '_' . $id );
		$o   = wc_get_order( $id );
		$art = isset( $_GET['art'] ) ? sanitize_key( wp_unslash( $_GET['art'] ) ) : '';
		if ( ! $o instanceof WC_Order || ! in_array( $art, self::FORMATE, true ) ) {
			wp_die( esc_html__( 'Diese Datei gibt es nicht. Datei und Artikelliste laden Sie über den Kasten „Zoll.Agency“ an der Bestellung herunter.', 'zoll-agency' ), 404 );
		}
		$stand = $o->get_meta( self::META );
		if ( ! is_array( $stand ) || 'erzeugt' !== ( $stand['zustand'] ?? '' ) || empty( $stand['id'] ) ) {
			wp_die( esc_html__( 'Für diese Bestellung ist noch keine Ausfuhranmeldung erzeugt. Erzeugen Sie sie im Kasten „Zoll.Agency“ an der Bestellung; danach gibt es dort die Datei.', 'zoll-agency' ), 404 );
		}
		$pfad = '/anmeldungen/' . rawurlencode( (string) $stand['id'] ) . ( 'datei' === $art ? '/datei' : '/positionsliste?format=' . $art );
		$a    = Zoll_Agency_Api::aufruf( 'GET', $pfad, null, true, array(), 60 );
		if ( '' !== $a['fehler'] || 200 !== $a['status'] ) {
			self::fehler_melden( $o, $a, 'herunterladen' );
			wp_safe_redirect( $o->get_edit_order_url() );
			exit;
		}
		$kopf = $a['kopf'];
		$typ  = (string) ( $kopf['content-type'] ?? 'application/octet-stream' );
		$name = '';
		if ( preg_match( '/filename="([^"]+)"/', (string) ( $kopf['content-disposition'] ?? '' ), $m ) ) {
			$name = sanitize_file_name( $m[1] );
		}
		if ( '' === $name ) {
			$name = sanitize_file_name( 'ausfuhranmeldung-' . $o->get_order_number() . ( 'datei' === $art ? '.xml' : '.' . $art ) );
		}
		nocache_headers();
		header( 'Content-Type: ' . preg_replace( '/[^\w\/\-+.;= ]/', '', $typ ) );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Content-Length: ' . strlen( $a['body'] ) );
		echo $a['body']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Datei zum Herunterladen, kein HTML.
		exit;
	}
}
