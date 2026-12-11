<?php
/**
 * WooCommerce › Einstellungen › Zoll.Agency: Schlüssel, Adresse der Instanz, Verbindung prüfen, Erklärungen, Versand.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Der Reiter in den WooCommerce-Einstellungen.
 */
class Zoll_Agency_Einstellungen {

	const REITER      = 'zoll_agency';
	const WERKZEUGE   = 'zoll_agency_werkzeuge';
	const ZUGLEICH    = 'zoll_agency_suchen_zugleich';
	const PRUEFEN     = 'zoll_agency_verbindung_pruefen';
	const RECHT       = 'manage_woocommerce';
	const PRUEF_KURZ  = 'zoll_agency_pruefung_';
	const ENTFERNEN   = 'zoll_agency_schluessel_entfernen';
	const ERKLAERUNG  = array( 'zoll_portal', 'empfaenger_firma', 'ware_kommt_zurueck' );
	const INCOTERMS   = array( 'EXW', 'FCA', 'CPT', 'CIP', 'DAP', 'DPU', 'DDP', 'FAS', 'FOB', 'CFR', 'CIF' );
	const VERSANDWEGE = array( 'dhl_paket', 'paketdienst', 'spedition', 'eigen' );
	const PAKETDIENSTE = array( 'DHL_Express', 'DPD', 'GLS', 'UPS', 'FedEx' );
	const ZAHLUNGSARTEN = array( 'Y', 'Z', 'H', 'D', 'B', 'A', 'C' );
	const NUR_EU_AUS    = 'zoll_agency_hinweis_nur_eu_aus';

	/**
	 * Haken setzen.
	 */
	public static function starten(): void {
		add_filter( 'woocommerce_settings_tabs_array', array( __CLASS__, 'reiter' ), 60 );
		add_action( 'woocommerce_settings_tabs_' . self::REITER, array( __CLASS__, 'zeigen' ) );
		add_action( 'woocommerce_update_options_' . self::REITER, array( __CLASS__, 'speichern' ) );
		add_action( 'woocommerce_admin_field_zoll_agency_schluessel', array( __CLASS__, 'feld_schluessel' ) );
		add_action( 'woocommerce_admin_field_zoll_agency_verbindung', array( __CLASS__, 'feld_verbindung' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Zoll_Agency_Api::OPTION_SCHLUESSEL, array( __CLASS__, 'schluessel_bereinigen' ), 10, 3 );
		add_filter( 'woocommerce_admin_settings_sanitize_option_' . Zoll_Agency_Api::OPTION_ADRESSE, array( __CLASS__, 'adresse_bereinigen' ) );
		add_action( 'admin_post_' . self::PRUEFEN, array( __CLASS__, 'verbindung_pruefen' ) );
		add_action( 'admin_post_' . self::NUR_EU_AUS, array( __CLASS__, 'nur_eu_ausblenden' ) );
		add_action( 'woocommerce_settings_zoll_agency_absender_titel', array( __CLASS__, 'anker_absender' ) );
		add_action( 'woocommerce_settings_zoll_agency_erklaerungen_titel', array( __CLASS__, 'anker_angaben' ) );
		add_action( 'woocommerce_settings_zoll_agency_packort_titel', array( __CLASS__, 'anker_packort' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_zoll_agency_packort_plz', array( __CLASS__, 'packort_plz_bereinigen' ) );
		// Plugin-Meldungen (Bernd 02.12.2026): „Postleitzahl: Bitte prüfen Sie die Eingabe.“ kam erst an der Bestellung
		add_filter( 'woocommerce_admin_settings_sanitize_option_zoll_agency_absender_plz', array( __CLASS__, 'absender_plz_bereinigen' ) );
		add_filter( 'woocommerce_admin_settings_sanitize_option_zoll_agency_eori', array( __CLASS__, 'eori_bereinigen' ) );
	}

	/**
	 * Adresse dieser Einstellungsseite.
	 */
	public static function adresse_der_seite(): string {
		return admin_url( 'admin.php?page=wc-settings&tab=' . self::REITER );
	}

	/**
	 * Eine Einstellung der Anmeldung (Erklärungen, Versand).
	 *
	 * @param string $name Name ohne Präfix.
	 */
	public static function wert( string $name ): string {
		return (string) get_option( 'zoll_agency_' . $name, '' );
	}

	/**
	 * Anschrift des Absenders aus der Shop-Adresse von WooCommerce (Einstellungen › Allgemein), Straße und Hausnummer
	 * getrennt wie bei Empfängern („Musterstr. 1a“).
	 *
	 * @return array{strasse:string,hausnummer:string,plz:string,ort:string}
	 */
	public static function absender_aus_dem_shop(): array {
		list( $strasse, $hausnummer ) = Zoll_Agency_Bestellung::strasse_hausnummer( (string) get_option( 'woocommerce_store_address', '' ) );
		$zusatz                       = trim( (string) get_option( 'woocommerce_store_address_2', '' ) );
		if ( '' !== $zusatz ) {
			$strasse = trim( $strasse . ', ' . $zusatz, ', ' );
		}
		return array(
			'strasse'    => $strasse,
			'hausnummer' => $hausnummer,
			'plz'        => trim( (string) get_option( 'woocommerce_store_postcode', '' ) ),
			'ort'        => trim( (string) get_option( 'woocommerce_store_city', '' ) ),
		);
	}

	/**
	 * Eine Angabe des Absenders: gespeichert gilt, was im Abschnitt Absender steht (auch leer); nie gespeichert die
	 * Shop-Adresse, die dort vorbelegt angezeigt wird. Die Firma nur, wenn eingetragen.
	 *
	 * @param string $name firma, strasse, hausnummer, plz, ort.
	 */
	public static function absender( string $name ): string {
		$wert = get_option( 'zoll_agency_absender_' . $name, null );
		if ( null === $wert ) {
			$vorgabe = self::absender_aus_dem_shop();
			$wert    = $vorgabe[ $name ] ?? '';
		}
		return trim( (string) $wert );
	}

	/**
	 * Anker vor einem Abschnitt der Seite, damit der Kasten an der Bestellung direkt dorthin verlinken kann.
	 */
	public static function anker_absender(): void {
		echo '<span id="zoll-agency-absender"></span>';
	}

	/**
	 * Anker vor dem Ort, an dem gepackt wird.
	 */
	public static function anker_packort(): void {
		echo '<span id="zoll-agency-packort"></span>';
	}

	/**
	 * Der Ort, an dem gepackt wird (Plugin-Pflege, Bernd 01.12.2026), wenn nicht an der Anschrift des Absenders: Firma,
	 * Straße, Hausnummer, Postleitzahl, Ort. Leer, wenn keine Postleitzahl eingetragen ist (dann gilt der Absender).
	 *
	 * @return array{firma?:string,strasse?:string,hausnummer?:string,plz?:string,ort?:string}
	 */
	public static function packort(): array {
		$plz = preg_replace( '/\D/', '', self::wert( 'packort_plz' ) );
		if ( '' === $plz ) {
			return array();
		}
		$aus = array( 'plz' => $plz );
		foreach ( array(
			'firma'      => 35,
			'strasse'    => 70,
			'hausnummer' => 17,
			'ort'        => 35,
		) as $name => $laenge ) {
			$wert = mb_substr( trim( self::wert( 'packort_' . $name ) ), 0, $laenge );
			if ( '' !== $wert ) {
				$aus[ $name ] = $wert;
			}
		}
		return $aus;
	}

	/**
	 * Postleitzahl des Orts, an dem gepackt wird: fünf Ziffern (Deutschland) oder leer; sonst bleibt sie leer und die Seite
	 * sagt warum.
	 *
	 * @param mixed $wert Eingabe.
	 */
	public static function packort_plz_bereinigen( $wert ) {
		$wert = trim( (string) $wert );
		if ( '' === $wert || preg_match( '/^\d{5}$/', $wert ) ) {
			return $wert;
		}
		WC_Admin_Settings::add_error(
			sprintf(
				/* translators: %s: Eingabe */
				__( 'Postleitzahl, wo gepackt wird: bitte eine deutsche Postleitzahl mit fünf Ziffern eintragen, etwa 20457. „%s“ ist nicht gespeichert; bis dahin gilt die Anschrift des Absenders.', 'zoll-agency' ),
				$wert
			)
		);
		return '';
	}

	/**
	 * Postleitzahl des Absenders: fünf Ziffern oder leer (dann gilt die im Konto). Sonst bleibt die bisherige, und die Seite
	 * sagt warum.
	 *
	 * @param mixed $wert Eingabe.
	 */
	public static function absender_plz_bereinigen( $wert ) {
		$wert = trim( (string) $wert );
		if ( '' === $wert || preg_match( '/^\d{5}$/', $wert ) ) {
			return $wert;
		}
		$alt = (string) get_option( 'zoll_agency_absender_plz', '' );
		WC_Admin_Settings::add_error(
			sprintf(
				/* translators: 1: Eingabe, 2: was weiter gilt */
				__( 'Postleitzahl des Absenders „%1$s“ ist nicht gespeichert: bitte eine deutsche Postleitzahl mit fünf Ziffern eintragen, etwa 70173. %2$s', 'zoll-agency' ),
				$wert,
				'' !== $alt
					/* translators: %s: bisherige Postleitzahl */
					? sprintf( __( 'Es gilt weiter %s.', 'zoll-agency' ), $alt )
					: __( 'Bis dahin nimmt zoll.agency die Postleitzahl aus Ihrem Konto.', 'zoll-agency' )
			)
		);
		return $alt;
	}

	/**
	 * EORI-Nummer: ohne Leerzeichen, in Großbuchstaben; DE und bis zu 15 Ziffern (wie die Prüfung bei zoll.agency) oder
	 * leer. Sonst bleibt die bisherige, und die Seite sagt warum.
	 *
	 * @param mixed $wert Eingabe.
	 */
	public static function eori_bereinigen( $wert ) {
		$wert = strtoupper( preg_replace( '/\s+/', '', (string) $wert ) );
		if ( '' === $wert || preg_match( '/^DE\d{1,15}$/', $wert ) ) {
			return $wert;
		}
		$alt = (string) get_option( 'zoll_agency_eori', '' );
		WC_Admin_Settings::add_error(
			sprintf(
				/* translators: 1: Eingabe, 2: was weiter gilt */
				__( 'EORI-Nummer „%1$s“ ist nicht gespeichert: Sie beginnt mit DE, danach folgen nur Ziffern (bis zu 15), etwa DE123456789012345. Ob eine Nummer registriert ist, zeigt „EORI-Nummer prüfen“ auf zoll.agency. %2$s', 'zoll-agency' ),
				$wert,
				'' !== $alt
					/* translators: %s: bisherige EORI-Nummer */
					? sprintf( __( 'Es gilt weiter %s.', 'zoll-agency' ), $alt )
					: __( 'Bis dahin nimmt zoll.agency die EORI-Nummer aus Ihrem Konto oder fragt nach.', 'zoll-agency' )
			)
		);
		return $alt;
	}

	/**
	 * Anker vor den Angaben für jede Ausfuhranmeldung.
	 */
	public static function anker_angaben(): void {
		echo '<span id="zoll-agency-angaben"></span>';
	}

	/**
	 * Ob die kostenlosen Werkzeuge eingeschaltet sind (Zustimmung zur Verbindung mit zoll.agency, Richtlinie 7).
	 */
	public static function werkzeuge_an(): bool {
		return 'yes' === get_option( self::WERKZEUGE, 'no' );
	}

	/**
	 * Wie viele Suchen „Vorschläge holen“ unter WooCommerce › Warennummern zugleich startet: 1 bis 3, Vorgabe 1 (Plugin
	 * 0.1.8 zweiter Staging-Test, Bernd 06.12.2026). Jede Suche hält einen PHP-Prozess des Shops, solange sie auf
	 * zoll.agency wartet.
	 */
	public static function zugleich(): int {
		return max( 1, min( 3, (int) get_option( self::ZUGLEICH, '1' ) ) );
	}

	/**
	 * Den Reiter einhängen.
	 *
	 * @param array $reiter Reiter.
	 */
	public static function reiter( $reiter ) {
		$reiter[ self::REITER ] = __( 'Zoll.Agency', 'zoll-agency' );
		return $reiter;
	}

	/**
	 * Die Felder der Seite.
	 */
	public static function felder(): array {
		$ja_nein_offen = array(
			''     => __( 'Nicht angeben (zoll.agency fragt nach)', 'zoll-agency' ),
			'ja'   => __( 'Ja', 'zoll-agency' ),
			'nein' => __( 'Nein', 'zoll-agency' ),
		);
		$datenschutz   = Zoll_Agency_Api::link( '/datenschutz' );
		$vorgabe       = self::absender_aus_dem_shop();
		return array(
			array(
				'title' => __( 'Verbindung zu zoll.agency', 'zoll-agency' ),
				'type'  => 'title',
				'desc'  => sprintf(
					/* translators: 1: Link zum Konto, 2: Link zur Datenschutzerklärung */
					__( 'Den Registrierungsschlüssel legen Sie in Ihrem Konto bei zoll.agency unter <a href="%1$s" target="_blank" rel="noopener">Registrierungsschlüssel</a> an. Mit dem Schlüssel ist dieser Shop mit Ihrem Konto verbunden. Welche Daten an zoll.agency gehen: <a href="%2$s" target="_blank" rel="noopener">Datenschutz</a>.', 'zoll-agency' ),
					esc_url( Zoll_Agency_Api::link( '/konto/schluessel' ) ),
					esc_url( $datenschutz )
				),
				'id'    => 'zoll_agency_verbindung_titel',
			),
			array(
				'title' => __( 'Registrierungsschlüssel', 'zoll-agency' ),
				'type'  => 'zoll_agency_schluessel',
				'id'    => Zoll_Agency_Api::OPTION_SCHLUESSEL,
			),
			array(
				// Plugin-Staging (Bernd 01.12.2026): „Adresse der Instanz“ verstand niemand
				'title'   => __( 'Adresse von zoll.agency', 'zoll-agency' ),
				'type'    => 'url',
				'id'      => Zoll_Agency_Api::OPTION_ADRESSE,
				'default' => Zoll_Agency_Api::VORGABE_ADRESSE,
				'desc'    => __( 'Nur für Tests ändern. Vorgabe: https://zoll.agency', 'zoll-agency' ),
				'css'     => 'min-width:320px;',
			),
			array(
				'title' => __( 'Verbindung', 'zoll-agency' ),
				'type'  => 'zoll_agency_verbindung',
				'id'    => 'zoll_agency_verbindung',
			),
			array(
				'type' => 'sectionend',
				'id'   => 'zoll_agency_verbindung_titel',
			),

			array(
				'title' => __( 'Kostenlose Werkzeuge', 'zoll-agency' ),
				'type'  => 'title',
				// Plugin 0.1.8 Staging-Befunde (Bernd 06.12.2026): auch die Liste und die Grenze ohne und mit Abo nennen
				'desc'  => __( 'Die Warennummernsuche im Reiter „Zoll“ am Produkt und die Liste unter WooCommerce › Warennummern sind kostenlos und brauchen keinen Schlüssel. Ohne Abo sind 50 Suchen mit KI im Monat dabei, danach sucht zoll.agency nur nach Wörtern. Mit Abo und eingetragenem Schlüssel gilt die Zahl Ihrer Stufe (S 500, M 2.000, L 10.000 im Monat); wie viele noch bleiben, steht neben dem Suchknopf. Gespeicherte Warennummern und Ursprungsländer trägt das Plugin auch in „Warencode“ und „Ursprungsland“ von WooCommerce ein, die Versand-Plugins lesen; einen dort selbst eingetragenen anderen Wert überschreibt es nicht.', 'zoll-agency' ),
				'id'    => 'zoll_agency_werkzeuge_titel',
			),
			array(
				'title'   => __( 'Warennummernsuche', 'zoll-agency' ),
				'type'    => 'checkbox',
				'id'      => self::WERKZEUGE,
				'default' => 'no',
				'desc'    => __( 'Einschalten. Bei jeder Suche gehen der Suchbegriff und die Adresse dieses Shops an zoll.agency.', 'zoll-agency' ),
			),
			array(
				// Plugin 0.1.8 zweiter Staging-Test (Bernd 06.12.2026): drei Suchen zugleich hielten beide PHP-Prozesse des
				// Staging, Seiten des Shops brauchten 3,6 statt 0,9 s; Vorgabe deshalb eine
				'title'   => __( 'Suchen zugleich in der Liste', 'zoll-agency' ),
				'type'    => 'select',
				'id'      => self::ZUGLEICH,
				'default' => '1',
				'options' => array(
					'1' => __( 'Eine (Vorgabe)', 'zoll-agency' ),
					'2' => __( 'Zwei', 'zoll-agency' ),
					'3' => __( 'Drei', 'zoll-agency' ),
				),
				'desc'    => __( 'Gilt für „Vorschläge holen“ unter WooCommerce › Warennummern. Mehr ist schneller, kann den Shop für Kunden aber bremsen, wenn Ihr Hosting wenige PHP-Prozesse hat.', 'zoll-agency' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'zoll_agency_werkzeuge_titel',
			),

			array(
				'title' => __( 'Angaben für jede Ausfuhranmeldung', 'zoll-agency' ),
				'type'  => 'title',
				'desc'  => __( 'Was nur Sie wissen. Bleibt eine Angabe offen, fragt zoll.agency bei der Anmeldung nach und rät nicht.', 'zoll-agency' ),
				'id'    => 'zoll_agency_erklaerungen_titel',
			),
			array(
				// Sprache der Oberfläche (Bernd 02.12.2026): Zollbegriffe nur im Info-Text (desc_tip, Zoll_Agency_Info)
				'title'    => __( 'Ihr Zugang zum Zollportal', 'zoll-agency' ),
				'type'     => 'select',
				'id'       => 'zoll_agency_zoll_portal',
				'options'  => $ja_nein_offen,
				'desc'     => __( 'Ja heißt: Sie können sich im Zollportal anmelden und dort die Datei von zoll.agency hochladen.', 'zoll-agency' ),
				'desc_tip' => Zoll_Agency_Info::text( 'zoll_portal' ),
			),
			array(
				'title'   => __( 'Empfänger ist eine Firma', 'zoll-agency' ),
				'type'    => 'select',
				'id'      => 'zoll_agency_empfaenger_firma',
				'options' => array(
					''      => $ja_nein_offen[''],
					// Plugin-QA (Bernd 01.12.2026): der Zusatz „(sonst nachfragen)“ war in der Auswahl abgeschnitten
					'feld'  => __( 'Ja, wenn die Anschrift einen Firmennamen hat', 'zoll-agency' ),
					'ja'    => __( 'Immer ja', 'zoll-agency' ),
					'nein'  => __( 'Immer nein', 'zoll-agency' ),
				),
				'desc'    => __( 'Ohne Firmennamen fragt der Kasten an der Bestellung: Firma oder Privatperson?', 'zoll-agency' ),
				'desc_tip' => Zoll_Agency_Info::text( 'empfaenger_firma' ),
			),
			array(
				'title'   => __( 'Ware kommt zurück', 'zoll-agency' ),
				'type'    => 'select',
				'id'      => 'zoll_agency_ware_kommt_zurueck',
				'options' => $ja_nein_offen,
				'desc'    => __( 'Nur bei Ware, die wieder zurückkommt, etwa Messeware oder ein Gerät zur Reparatur.', 'zoll-agency' ),
				'desc_tip' => Zoll_Agency_Info::text( 'ware_zurueck' ),
			),
			array(
				'title'    => __( 'Waren mit Ausfuhrverbot oder Genehmigung', 'zoll-agency' ),
				'type'     => 'checkbox',
				'id'       => 'zoll_agency_keine_beschraenkten',
				'default'  => 'no',
				'desc'     => __( 'Keine meiner Waren ist für die Ausfuhr verboten oder braucht eine Genehmigung (etwa Waffen, Arzneimittel, Kulturgüter, Teile, die auch militärisch nutzbar sind). Ohne Haken fragt zoll.agency bei jeder Anmeldung nach.', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'beschraenkt' ),
				// bei Haken zeigt WooCommerce desc_tip als sichtbaren Satz, nicht als Hilfe; deshalb der Knopf im Satz
			),
			array(
				'type' => 'sectionend',
				'id'   => 'zoll_agency_erklaerungen_titel',
			),

			array(
				'title' => __( 'Absender', 'zoll-agency' ),
				'type'  => 'title',
				'desc'  => __( 'Ihr Unternehmen als Absender jeder Ausfuhranmeldung. Die Anschrift ist aus der Shop-Adresse vorbelegt (WooCommerce › Einstellungen › Allgemein). Was hier steht, gilt vor den Angaben in Ihrem Konto bei zoll.agency; leer gelassene Felder nimmt zoll.agency aus dem Konto oder fragt nach.', 'zoll-agency' ),
				'id'    => 'zoll_agency_absender_titel',
			),
			array(
				'title'             => __( 'Firma', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_absender_firma',
				// Plugin-Staging (Bernd 01.12.2026): der Name der Website als Platzhalter („staging.sarap.online“) sah aus wie
				// ein Wert; kein Platzhalter, die Beschreibung sagt, was gemeint ist
				'desc'              => __( 'Name Ihres Unternehmens wie im Handelsregister, mit Rechtsform.', 'zoll-agency' ),
				'custom_attributes' => array( 'maxlength' => '200' ),
			),
			array(
				'title'             => __( 'Straße', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_absender_strasse',
				'default'           => $vorgabe['strasse'],
				'custom_attributes' => array( 'maxlength' => '200' ),
			),
			array(
				'title'             => __( 'Hausnummer', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_absender_hausnummer',
				'default'           => $vorgabe['hausnummer'],
				'css'               => 'width:6em;',
				'custom_attributes' => array( 'maxlength' => '20' ),
			),
			array(
				'title'             => __( 'Postleitzahl', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_absender_plz',
				'default'           => $vorgabe['plz'],
				'css'               => 'width:6em;',
				'custom_attributes' => array( 'maxlength' => '10' ),
			),
			array(
				'title'             => __( 'Ort', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_absender_ort',
				'default'           => $vorgabe['ort'],
				'custom_attributes' => array( 'maxlength' => '100' ),
			),
			array(
				'title'             => __( 'EORI-Nummer', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_eori',
				'placeholder'       => 'DE…',
				'desc'              => __( 'Nummer Ihres Unternehmens beim Zoll, etwa DE123456789012345.', 'zoll-agency' ),
				'desc_tip'          => Zoll_Agency_Info::text( 'eori' ),
				'custom_attributes' => array( 'maxlength' => '17' ),
			),
			array(
				'title'             => __( 'Ansprechpartner für Rückfragen des Zolls', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_ansprechpartner',
				'desc'              => __( 'Vor- und Nachname', 'zoll-agency' ),
				'custom_attributes' => array( 'maxlength' => '70' ),
			),
			array(
				'title'             => __( 'Telefon für Rückfragen', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_telefon',
				'custom_attributes' => array( 'maxlength' => '40' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'zoll_agency_absender_titel',
			),

			// Plugin-Pflege (Bernd 01.12.2026): wer im Lager oder bei einem Fulfillment-Dienstleister packt, hat ein anderes
			// Zollamt (anderer Dienstschluss, andere Feiertage) als am Firmensitz
			array(
				'title' => __( 'Ort, an dem gepackt wird', 'zoll-agency' ),
				'type'  => 'title',
				'desc'  => __( 'Nur ausfüllen, wenn Sie nicht an der Anschrift des Absenders packen, etwa im Lager oder bei einem Fulfillment-Dienstleister. Dort kann der Zoll die Ware ansehen; die Anschrift geht mit jeder Ausfuhranmeldung an zoll.agency.', 'zoll-agency' ),
				'id'    => 'zoll_agency_packort_titel',
			),
			array(
				'title'             => __( 'Postleitzahl, wo gepackt wird', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_packort_plz',
				'desc'              => __( 'Leer: wie der Absender. Bestimmt das zuständige Zollamt und den frühesten Tag, an dem die Ware bereitstehen kann.', 'zoll-agency' ),
				'desc_tip'          => Zoll_Agency_Info::text( 'packort' ),
				'css'               => 'width:6em;',
				'custom_attributes' => array(
					'maxlength' => '5',
					'inputmode' => 'numeric',
				),
			),
			array(
				'title'             => __( 'Straße', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_packort_strasse',
				'custom_attributes' => array( 'maxlength' => '70' ),
			),
			array(
				'title'             => __( 'Hausnummer', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_packort_hausnummer',
				'css'               => 'width:6em;',
				'custom_attributes' => array( 'maxlength' => '17' ),
			),
			array(
				'title'             => __( 'Ort', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_packort_ort',
				'custom_attributes' => array( 'maxlength' => '35' ),
			),
			array(
				// Plugin-Prüfung 0.1.7 (F6, Foto 219): „Firma am Ort“ war unklar
				'title'             => __( 'Name am Packort (Lager oder Dienstleister)', 'zoll-agency' ),
				'type'              => 'text',
				'id'                => 'zoll_agency_packort_firma',
				'desc'              => __( 'Freiwillig. Der Name, unter dem der Zoll die Ware dort findet, etwa „Lager Nord GmbH“. Leer, wenn Sie selbst packen.', 'zoll-agency' ),
				'custom_attributes' => array( 'maxlength' => '35' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'zoll_agency_packort_titel',
			),

			array(
				'title' => __( 'Versand', 'zoll-agency' ),
				'type'  => 'title',
				'id'    => 'zoll_agency_versand_titel',
			),
			array(
				// Bernd 01.12.2026: ein Feld statt Versandweg und Paketdienst getrennt (DHL stand sonst nicht bei den
				// Paketdiensten). Gespeichert wie bisher unter versandweg; DPD, GLS, UPS, FedEx gehen als Paketdienst raus.
				'title'    => __( 'Versand mit', 'zoll-agency' ),
				'type'     => 'select',
				'id'       => 'zoll_agency_versandweg',
				'desc_tip' => Zoll_Agency_Info::text( 'versandweg' ),
				'options' => array(
					''            => __( 'Nicht angeben (zoll.agency fragt nach)', 'zoll-agency' ),
					'dhl_paket'   => __( 'DHL Paket', 'zoll-agency' ),
					// Plugin-QA (Bernd 01.12.2026): DHL Express ist ein eigener Paketdienst mit eigenem Ausgang (zoll.agency
					// listen.PAKETDIENSTE), nicht DHL Paket
					'DHL_Express' => __( 'DHL Express', 'zoll-agency' ),
					'DPD'         => 'DPD',
					'GLS'         => 'GLS',
					'UPS'         => 'UPS',
					'FedEx'       => 'FedEx',
					'paketdienst' => __( 'Anderer Paketdienst', 'zoll-agency' ),
					'spedition'   => __( 'Spedition', 'zoll-agency' ),
					'eigen'       => __( 'Eigener Transport', 'zoll-agency' ),
				),
			),
			array(
				// Plugin-QA (Bernd 01.12.2026): bei Sendungen mit Sicherheit fragte zoll.agency sonst jedes Mal nach, und
				// beantworten ließ sich das nur im Konto. Codes und Namen wie zoll.agency (Codeliste C0116, [zahlungsart])
				'title'   => __( 'Wie wird der Versand bezahlt?', 'zoll-agency' ),
				'type'    => 'select',
				'id'      => 'zoll_agency_zahlungsart',
				'options' => array(
					''  => __( 'Nicht angeben (zoll.agency fragt nach)', 'zoll-agency' ),
					'Y' => __( 'Kundenkonto beim Paketdienst oder Spedition', 'zoll-agency' ),
					'Z' => __( 'Der Empfänger bezahlt den Versand', 'zoll-agency' ),
					'H' => __( 'Online-Überweisung, elektronische Zahlung', 'zoll-agency' ),
					'D' => __( 'Lastschrift, Überweisung auf Papier, andere', 'zoll-agency' ),
					'B' => __( 'Kreditkarte', 'zoll-agency' ),
					'A' => __( 'Bar', 'zoll-agency' ),
					'C' => __( 'Scheck', 'zoll-agency' ),
				),
				'desc'     => __( 'Der Zoll will das bei Sendungen etwa nach Großbritannien, in die USA oder in die Türkei wissen. Gemeint ist, wie Sie den Paketdienst oder die Spedition bezahlen, nicht wie Ihr Kunde bezahlt.', 'zoll-agency' ),
				'desc_tip' => Zoll_Agency_Info::text( 'zahlungsart' ),
			),
			array(
				'title'    => __( 'Verpackung der Sendung', 'zoll-agency' ),
				'type'     => 'select',
				'id'       => 'zoll_agency_packstueckart',
				'default'  => 'CT',
				'options'  => array(
					''   => '—',
					'CT' => __( 'Karton', 'zoll-agency' ),
					'PK' => __( 'Paket', 'zoll-agency' ),
					'BG' => __( 'Beutel, Tüte', 'zoll-agency' ),
					'CS' => __( 'Kiste', 'zoll-agency' ),
					'PX' => __( 'Palette', 'zoll-agency' ),
				),
				'desc'     => __( 'Gilt für jede Anmeldung: ein Stück dieser Art.', 'zoll-agency' ),
				'desc_tip' => Zoll_Agency_Info::text( 'verpackung' ),
			),
			array(
				// Sprache der Oberfläche (Bernd 02.12.2026): „Wer zahlt Zoll und Versand im Zielland?“ statt „Incoterm“; die
				// Klausel steht hinten in Klammern, weil sie so in Verträgen mit Firmenkunden steht
				'title'    => __( 'Wer zahlt Zoll und Versand im Zielland?', 'zoll-agency' ),
				'type'     => 'select',
				'id'       => 'zoll_agency_incoterm',
				'options'  => array( '' => $ja_nein_offen[''] ) + self::incoterm_namen(),
				'desc'     => __( 'Bei Paketen an Privatkunden meist die erste Wahl: Sie zahlen den Versand, Ihr Kunde Zoll und Steuern.', 'zoll-agency' ),
				'desc_tip' => Zoll_Agency_Info::text( 'incoterm' ),
			),
			array(
				'type' => 'sectionend',
				'id'   => 'zoll_agency_versand_titel',
			),
		);
	}

	/**
	 * Die Lieferbedingungen in Alltagssprache, die für Pakete übliche zuerst; die Klausel steht in Klammern dahinter.
	 * Höchstens 44 Zeichen, sonst schneidet die Auswahl ab (Plugin-QA, Bernd 01.12.2026).
	 *
	 * @return array<string,string>
	 */
	public static function incoterm_namen(): array {
		return array(
			'DAP' => __( 'Ihr Kunde zahlt Zoll und Steuern (DAP)', 'zoll-agency' ),
			'DDP' => __( 'Sie zahlen alles, auch Zoll (DDP)', 'zoll-agency' ),
			'DPU' => __( 'Sie liefern bis zum Ziel, entladen (DPU)', 'zoll-agency' ),
			'CPT' => __( 'Sie zahlen Versand, Risiko beim Kunden (CPT)', 'zoll-agency' ),
			'CIP' => __( 'Versand und Versicherung von Ihnen (CIP)', 'zoll-agency' ),
			'FCA' => __( 'Übergabe an den Spediteur des Kunden (FCA)', 'zoll-agency' ),
			'EXW' => __( 'Kunde holt ab, zahlt allen Versand (EXW)', 'zoll-agency' ),
			'FAS' => __( 'Seefracht: bis neben das Schiff (FAS)', 'zoll-agency' ),
			'FOB' => __( 'Seefracht: bis an Bord (FOB)', 'zoll-agency' ),
			'CFR' => __( 'Seefracht: Fracht bis zum Zielhafen (CFR)', 'zoll-agency' ),
			'CIF' => __( 'Seefracht: Fracht und Versicherung (CIF)', 'zoll-agency' ),
		);
	}

	/**
	 * Seite zeigen.
	 */
	public static function zeigen(): void {
		// Plugin-Staging (Bernd 01.12.2026): der Hinweis stand da, obwohl es Bestellungen in die Schweiz gab. Nur, wenn auch
		// keine Bestellung der letzten 12 Monate außerhalb der EU liegt, und wegklickbar
		if ( 'yes' !== get_option( self::NUR_EU_AUS, 'no' ) && false === self::liefert_ausserhalb_der_eu() && ! self::bestellungen_ausserhalb_der_eu() ) {
			$aus = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::NUR_EU_AUS ), self::NUR_EU_AUS );
			echo '<div class="notice notice-info inline" id="zoll-agency-nur-eu"><p>' . esc_html__( 'Laut Ihren Versandzonen liefert Ihr Shop nur innerhalb der EU, und in den letzten 12 Monaten ging keine Bestellung in ein Land außerhalb der EU. Ausfuhranmeldungen fallen dann nicht an; die Warennummernsuche können Sie trotzdem nutzen.', 'zoll-agency' ) . ' <a id="zoll-agency-nur-eu-aus" href="' . esc_url( $aus ) . '">' . esc_html__( 'Hinweis ausblenden', 'zoll-agency' ) . '</a></p></div>';
		}
		// Plugin-Befunde2 (B12): hat zoll.agency den Schlüssel abgewiesen, ist er falsch; dann nicht „Adresse ändern“
		$passt_nicht = Zoll_Agency_Api::schluessel_abgewiesen() ? '' : self::schluessel_passt_nicht();
		if ( '' !== $passt_nicht ) {
			echo '<div class="notice notice-warning inline" id="zoll-agency-schluessel-adresse"><p>' . esc_html( $passt_nicht ) . '</p></div>';
		}
		woocommerce_admin_fields( self::felder() );
	}

	/**
	 * Hinweis, wenn Schlüssel und Adresse von zoll.agency nicht zusammenpassen (Bernd 01.12.2026), sonst leer. Nur ein
	 * Hinweis: gespeichert wird trotzdem.
	 */
	public static function schluessel_passt_nicht(): string {
		$anfang = Zoll_Agency_Api::schluessel_anfang();
		$host   = strtolower( (string) wp_parse_url( Zoll_Agency_Api::adresse(), PHP_URL_HOST ) );
		$live   = in_array( $host, array( 'zoll.agency', 'www.zoll.agency' ), true );
		if ( 0 === strpos( $anfang, 'za_test_' ) && $live ) {
			return __( 'Dieser Schlüssel gehört zur Testinstanz (abnahme.zoll.agency). Tragen Sie bei „Adresse von zoll.agency“ deren Adresse ein: https://abnahme.zoll.agency', 'zoll-agency' );
		}
		if ( 0 === strpos( $anfang, 'za_live_' ) && ! $live ) {
			return __( 'Dieser Schlüssel gehört zu zoll.agency. Tragen Sie bei „Adresse von zoll.agency“ https://zoll.agency ein.', 'zoll-agency' );
		}
		return '';
	}

	/**
	 * Ob der Shop laut WooCommerce außerhalb der EU liefert (Bernd 01.12.2026): erlaubte Lieferländer und Versandzonen
	 * mit mindestens einer eingeschalteten Versandart. null, wenn WooCommerce das nicht sagen kann.
	 */
	public static function liefert_ausserhalb_der_eu(): ?bool {
		if ( ! function_exists( 'WC' ) || ! WC()->countries || ! class_exists( 'WC_Shipping_Zones' ) ) {
			return null;
		}
		$eu      = WC()->countries->get_european_union_countries();
		$erlaubt = array_keys( (array) WC()->countries->get_shipping_countries() );
		if ( ! array_diff( $erlaubt, $eu ) ) {
			return false;
		}
		$zonen   = WC_Shipping_Zones::get_zones();
		$zonen[] = array( 'zone_id' => 0 );
		foreach ( $zonen as $z ) {
			$zone = new WC_Shipping_Zone( (int) $z['zone_id'] );
			$an   = array_filter( $zone->get_shipping_methods( true ) );
			if ( ! $an ) {
				continue;
			}
			if ( 0 === (int) $z['zone_id'] ) {
				return true; // „Gebiete, die nicht von Ihren anderen Zonen erfasst werden“ mit Versandart
			}
			foreach ( $zone->get_zone_locations() as $ort ) {
				$land = strtoupper( strtok( (string) $ort->code, ':' ) );
				if ( 'continent' === $ort->type && 'EU' !== $land ) {
					return true;
				}
				if ( in_array( $ort->type, array( 'country', 'state' ), true ) && ! in_array( $land, $eu, true ) && in_array( $land, $erlaubt, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Ob es in den letzten 12 Monaten eine Bestellung mit Liefer- oder Rechnungsland außerhalb der EU gibt (Plugin-Staging,
	 * Bernd 01.12.2026). Höchstens zwei Abfragen mit „limit 1“ über wc_get_orders (HPOS und Beiträge), das Ergebnis eine
	 * Stunde gemerkt.
	 */
	public static function bestellungen_ausserhalb_der_eu(): bool {
		$gemerkt = get_transient( 'zoll_agency_bestellungen_ausserhalb_eu' );
		if ( false !== $gemerkt ) {
			return 'ja' === $gemerkt;
		}
		$ausserhalb = array_values( array_diff( array_keys( WC()->countries->get_countries() ), WC()->countries->get_european_union_countries() ) );
		$gefunden   = false;
		foreach ( array( 'shipping_country', 'billing_country' ) as $feld ) {
			$ids = wc_get_orders(
				array(
					'limit'        => 1,
					'return'       => 'ids',
					'type'         => 'shop_order',
					'status'       => array_keys( wc_get_order_statuses() ),
					'date_created' => '>' . ( time() - YEAR_IN_SECONDS ),
					$feld          => $ausserhalb,
				)
			);
			if ( $ids ) {
				$gefunden = true;
				break;
			}
		}
		set_transient( 'zoll_agency_bestellungen_ausserhalb_eu', $gefunden ? 'ja' : 'nein', HOUR_IN_SECONDS );
		return $gefunden;
	}

	/**
	 * „Hinweis ausblenden“ beim Hinweis „liefert nur innerhalb der EU“.
	 */
	public static function nur_eu_ausblenden(): void {
		if ( ! current_user_can( self::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die WooCommerce verwalten (Shop-Manager oder Administrator).', 'zoll-agency' ), 403 );
		}
		check_admin_referer( self::NUR_EU_AUS );
		update_option( self::NUR_EU_AUS, 'yes', false );
		wp_safe_redirect( self::adresse_der_seite() );
		exit;
	}

	/**
	 * Seite speichern (WooCommerce prüft Nonce und Recht vor diesem Haken).
	 */
	public static function speichern(): void {
		if ( ! current_user_can( self::RECHT ) ) {
			return;
		}
		woocommerce_update_options( self::felder() );
	}

	/**
	 * Feld für den Schlüssel: ein leeres Passwortfeld. Der gespeicherte Schlüssel wird nie ausgegeben, nur ob es einen
	 * gibt und seine ersten 12 Zeichen (wie im Konto bei zoll.agency).
	 *
	 * @param array $feld Feld.
	 */
	public static function feld_schluessel( $feld ): void {
		$anfang = Zoll_Agency_Api::schluessel_anfang();
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><label for="<?php echo esc_attr( $feld['id'] ); ?>"><?php echo esc_html( $feld['title'] ); ?></label></th>
			<td class="forminp">
				<input type="password" name="<?php echo esc_attr( $feld['id'] ); ?>" id="<?php echo esc_attr( $feld['id'] ); ?>" value="" autocomplete="new-password" spellcheck="false" style="min-width:320px;"
					placeholder="<?php echo esc_attr( '' === $anfang ? 'za_live_…' : __( 'gespeichert, leer lassen zum Behalten', 'zoll-agency' ) ); ?>" />
				<p class="description" id="zoll-agency-schluessel-stand">
				<?php
				if ( '' === $anfang ) {
					printf(
						/* translators: %s: Link zum Konto */
						wp_kses_post( __( 'Noch kein Schlüssel eingetragen. Anlegen in Ihrem Konto: <a href="%s" target="_blank" rel="noopener">Registrierungsschlüssel bei zoll.agency</a>.', 'zoll-agency' ) ),
						esc_url( Zoll_Agency_Api::link( '/konto/schluessel' ) )
					);
				} else {
					/* translators: %s: erste 12 Zeichen des Schlüssels */
					echo esc_html( sprintf( __( 'Gespeichert: %s…', 'zoll-agency' ), $anfang ) );
					?>
					<label style="margin-left:1em;"><input type="checkbox" name="<?php echo esc_attr( self::ENTFERNEN ); ?>" value="1" /> <?php esc_html_e( 'Schlüssel entfernen', 'zoll-agency' ); ?></label>
					<?php
				}
				?>
				</p>
			</td>
		</tr>
		<?php
	}

	/**
	 * Leeres Feld behält den gespeicherten Schlüssel; der Haken „entfernen“ löscht ihn.
	 *
	 * @param mixed $wert  Eingabe.
	 * @param array $feld  Feld.
	 * @param mixed $roh   Rohwert.
	 */
	public static function schluessel_bereinigen( $wert, $feld, $roh ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- WooCommerce prüft die Nonce der Einstellungen.
		if ( ! empty( $_POST[ self::ENTFERNEN ] ) ) {
			return '';
		}
		$neu = trim( sanitize_text_field( wp_unslash( (string) $roh ) ) );
		if ( '' === $neu ) {
			return (string) get_option( Zoll_Agency_Api::OPTION_SCHLUESSEL, '' );
		}
		return preg_replace( '/[^A-Za-z0-9_\-]/', '', $neu );
	}

	/**
	 * Adresse der Instanz: nur http(s), ohne Pfad am Ende; leer gibt die Vorgabe.
	 *
	 * @param mixed $wert Eingabe.
	 */
	public static function adresse_bereinigen( $wert ) {
		$wert = untrailingslashit( esc_url_raw( trim( (string) $wert ), array( 'https', 'http' ) ) );
		return '' === $wert ? Zoll_Agency_Api::VORGABE_ADRESSE : $wert;
	}

	/**
	 * Zeile „Verbindung“: Knopf und Ergebnis der letzten Prüfung.
	 *
	 * @param array $feld Feld.
	 */
	public static function feld_verbindung( $feld ): void {
		$ergebnis = get_transient( self::PRUEF_KURZ . get_current_user_id() );
		// Plugin-QA (Bernd 01.12.2026): das Ergebnis gilt nur für den Schlüssel, mit dem geprüft wurde; nach „Schlüssel
		// entfernen“ oder einem neuen Schlüssel stand sonst noch „Verbunden mit …“ da
		if ( ! is_array( $ergebnis ) || ( $ergebnis['anfang'] ?? null ) !== Zoll_Agency_Api::schluessel_anfang() || ! Zoll_Agency_Api::hat_schluessel() ) {
			$ergebnis = null;
		}
		$knopf    = wp_nonce_url( admin_url( 'admin-post.php?action=' . self::PRUEFEN ), self::PRUEFEN );
		?>
		<tr valign="top">
			<th scope="row" class="titledesc"><?php echo esc_html( $feld['title'] ); ?></th>
			<td class="forminp" id="zoll-agency-verbindung">
				<?php if ( Zoll_Agency_Api::hat_schluessel() ) : ?>
					<a class="button" id="zoll-agency-pruefen" href="<?php echo esc_url( $knopf ); ?>"><?php esc_html_e( 'Verbindung prüfen', 'zoll-agency' ); ?></a>
				<?php else : ?>
					<span class="description"><?php esc_html_e( 'Erst den Schlüssel eintragen und speichern.', 'zoll-agency' ); ?></span>
				<?php endif; ?>
				<?php if ( is_array( $ergebnis ) ) : ?>
					<p id="zoll-agency-verbindung-ergebnis" class="<?php echo esc_attr( $ergebnis['ok'] ? 'zoll-agency-ok' : 'zoll-agency-fehler' ); ?>" style="font-weight:600;color:<?php echo esc_attr( $ergebnis['ok'] ? '#007017' : '#b32d2e' ); ?>">
						<?php echo esc_html( $ergebnis['text'] ); ?>
					</p>
					<?php if ( ! empty( $ergebnis['link'] ) && $ergebnis['link'] !== self::adresse_der_seite() ) : ?>
						<p><a id="zoll-agency-verbindung-link" href="<?php echo esc_url( $ergebnis['link'] ); ?>" target="_blank" rel="noopener"><?php echo esc_html( $ergebnis['link_text'] ); ?></a></p>
					<?php endif; ?>
				<?php endif; ?>
				<?php if ( 0 !== strpos( Zoll_Agency_Api::adresse(), 'https://' ) ) : ?>
					<p class="description" style="color:#b32d2e"><?php esc_html_e( 'Die Adresse von zoll.agency ist nicht verschlüsselt (http). Nur für Tests verwenden.', 'zoll-agency' ); ?></p>
				<?php endif; ?>
			</td>
		</tr>
		<?php
	}

	/**
	 * GET /api/v1/konto und das Ergebnis für die Seite merken.
	 */
	public static function verbindung_pruefen(): void {
		if ( ! current_user_can( self::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die WooCommerce verwalten (Shop-Manager oder Administrator).', 'zoll-agency' ), 403 );
		}
		check_admin_referer( self::PRUEFEN );
		$a = Zoll_Agency_Api::aufruf( 'GET', '/konto' );
		if ( '' === $a['fehler'] && is_array( $a['json'] ) ) {
			$k     = $a['json'];
			$firma = trim( (string) ( $k['firma'] ?? '' ) );
			$shop  = (string) ( $k['shop'] ?? '' );
			$stufe = (string) ( $k['stufe'] ?? '' );
			// Plugin-Staging (Bernd 01.12.2026: „Verbunden mit (Konto ohne Firmenangaben), sarap, Stufe Free, 0 frei“): ganze
			// Sätze; fehlt die Firma im Konto, sagt das ein eigener Satz
			$saetze = array(
				'' !== $firma
					/* translators: 1: Firma, 2: Name des Schlüssels (Shop) */
					? sprintf( __( 'Verbunden mit dem Konto von %1$s (Shop „%2$s“).', 'zoll-agency' ), $firma, $shop )
					/* translators: %s: Name des Schlüssels (Shop) */
					: sprintf( __( 'Verbunden (Shop „%s“). Im Konto ist noch keine Firma hinterlegt.', 'zoll-agency' ), $shop ),
				'free' === $stufe || '' === $stufe
					? __( 'Tarif: kostenlos. Jede Ausfuhranmeldung wird einzeln bezahlt; den Preis sehen Sie an der Bestellung vor dem Erzeugen.', 'zoll-agency' )
					: sprintf(
						/* translators: 1: Abo-Stufe, 2: freie Anmeldungen */
						__( 'Tarif: Abo %1$s. Im Abo frei diesen Monat: %2$d Ausfuhranmeldungen.', 'zoll-agency' ),
						self::stufe( $stufe ),
						(int) ( $k['anmeldungen_frei'] ?? 0 )
					),
			);
			$text   = implode( ' ', $saetze );
			$ergebnis = array(
				'ok'   => true,
				'text' => $text,
			);
		} else {
			// Plugin-Meldungen (Bernd 02.12.2026): mit dem Weg dorthin, wo man es behebt (Schlüssel, Adresse)
			$ergebnis = array(
				'ok'        => false,
				'text'      => $a['fehler'],
				'link'      => $a['link'],
				'link_text' => $a['link_text'],
			);
		}
		$ergebnis['anfang'] = Zoll_Agency_Api::schluessel_anfang();
		set_transient( self::PRUEF_KURZ . get_current_user_id(), $ergebnis, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( self::adresse_der_seite() );
		exit;
	}

	/**
	 * Name der Stufe.
	 *
	 * @param string $stufe free, s, m, l, agentur.
	 */
	public static function stufe( string $stufe ): string {
		$namen = array(
			'free'    => 'Free',
			's'       => 'S',
			'm'       => 'M',
			'l'       => 'L',
			'agentur' => 'Agentur',
		);
		return $namen[ $stufe ] ?? $stufe;
	}
}
