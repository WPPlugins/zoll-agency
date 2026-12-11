<?php
/**
 * Info-Knöpfe: ein kleines „i“ neben Feldern und Meldungen mit Bezug zum Zoll (Bernd 02.12.2026: „Bitte kein
 * Fachchinesisch in den Meldungen! Und bitte ggf. auch Info-Buttons für Mouseover.“).
 *
 * Sichtbare Texte nennen nur, was ein Händler ohne Zollwissen versteht, mit den Wörtern von WooCommerce („Gewicht ohne
 * Verpackung“, „Lieferadresse“, „Artikelnummer“). Den Zollbegriff („beim Zoll: Eigenmasse“) nennt nur der Info-Text;
 * jeder sagt, was das ist, warum der Zoll es braucht und was meist richtig ist. Info-Texte stehen immer im Kontext
 * „Info“ (``_x( …, 'Info', 'zoll-agency' )``); test/einheiten.php prüft alle anderen Texte auf verbotene Wörter.
 *
 * Der Text steht bei Mauszeiger, Fokus (Tastatur) und Antippen da (assets/info.js) und ist über aria-describedby mit
 * dem Knopf verbunden. Wo WooCommerce das Feld zeichnet (Einstellungen), geht der Text über ``desc_tip`` an
 * ``wc_help_tip``; das Skript macht daraus denselben Knopf.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Info-Texte und Knöpfe.
 */
class Zoll_Agency_Info {

	/**
	 * Haken setzen.
	 */
	public static function starten(): void {
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'skript' ) );
	}

	/**
	 * Alle Info-Texte nach Schlüssel.
	 *
	 * @return array<string,string>
	 */
	public static function texte(): array {
		return array(
			'warennummer'      => _x( 'Beim Zoll: Code der Kombinierten Nomenklatur (KN), der Warennummer im Zolltarif der EU. Daran erkennt der Zoll, was die Ware ist, welcher Zoll im Zielland gilt und ob es Verbote gibt. Meist richtig: die Nummer, die „Warennummer suchen“ zu einer genauen Beschreibung findet (Material, Verwendung).', 'Info', 'zoll-agency' ),
			'ursprung'         => _x( 'Beim Zoll: Ursprungsland (nichtpräferenzieller Ursprung). Das Land, in dem die Ware hergestellt oder zuletzt wesentlich bearbeitet wurde; danach richten sich Zölle im Zielland. Meist richtig: das Land aus „Made in …“ auf Ware oder Etikett, nicht automatisch das Land des Shops.', 'Info', 'zoll-agency' ),
			'eigenmasse'       => _x( 'Beim Zoll: Eigenmasse. Das Gewicht der Ware allein, ohne Flasche, Dose, Schachtel oder Karton. Der Zoll braucht es für die Statistik und rechnet manche Zölle danach. Meist richtig: ein Stück ohne Verpackung wiegen; bei Getränken etwa 1 kg je Liter Inhalt.', 'Info', 'zoll-agency' ),
			'gewicht'          => _x( 'Beim Zoll: Rohmasse. Das Gewicht im Reiter Versand gilt als Gewicht mit Verpackung, so wie ein Stück verschickt wird. Es muss mindestens so groß sein wie das Gewicht ohne Verpackung (beim Zoll: Eigenmasse). Abgrenzen hilft „Rohmasse und Eigenmasse berechnen“ auf zoll.agency.', 'Info', 'zoll-agency' ),
			'inhalt'           => _x( 'Füllmenge einer Flasche, Dose oder Packung in Litern. Für Getränke will der Zoll die Menge in Litern (beim Zoll: besondere Maßeinheit); das Plugin rechnet sie als Stückzahl × Inhalt. Meist richtig: die Angabe auf dem Etikett, 700 ml sind 0,7.', 'Info', 'zoll-agency' ),
			'alkohol'          => _x( 'Alkoholgehalt in Prozent vom Volumen, wie auf dem Etikett. Für Spirituosen will der Zoll die Menge in Litern reinen Alkohols (beim Zoll: l alc. 100 %); das Plugin rechnet sie als Liter × % vol ÷ 100. Meist richtig: die Zahl vom Etikett, etwa 40.', 'Info', 'zoll-agency' ),
			'zoll_portal'      => _x( 'Beim Zoll: IAA-Plus, die Internet-Ausfuhranmeldung im Zoll-Portal. Dort laden Sie die Datei von zoll.agency hoch und senden die Anmeldung an den Zoll. Dafür braucht Ihre Firma ein Geschäftskundenkonto im Zoll-Portal. Meist richtig: Ja, wenn Sie sich dort schon anmelden können.', 'Info', 'zoll-agency' ),
			'empfaenger_firma' => _x( 'Der Zoll unterscheidet Sendungen an Firmen und an Privatleute. Meist richtig: Ja, wenn in der Lieferadresse ein Firmenname steht.', 'Info', 'zoll-agency' ),
			'ware_zurueck'     => _x( 'Beim Zoll: vorübergehende Ausfuhr (Rückware). Gemeint ist Ware, die nur kurz ins Ausland geht und zurückkommt, etwa Messeware oder ein Gerät zur Reparatur; dann fällt bei der Rückkehr kein Einfuhrzoll an. Meist richtig bei Onlinehändlern: Nein, die Ware wird verkauft; Rücksendungen einzelner Kunden zählen nicht.', 'Info', 'zoll-agency' ),
			'beschraenkt'      => _x( 'Beim Zoll: Verbote und Beschränkungen (VuB), dazu Güter mit doppeltem Verwendungszweck (Dual-Use). Manche Waren dürfen nur mit Genehmigung oder gar nicht ausgeführt werden, etwa Waffen, Arzneimittel, Kulturgüter oder Teile, die auch militärisch nutzbar sind. Ob das auf Ihre Waren zutrifft, wissen nur Sie.', 'Info', 'zoll-agency' ),
			'versandweg'       => _x( 'Wer die Sendung befördert. Danach richtet sich, an welchem Zollamt sie die EU verlässt (beim Zoll: Ausgangszollstelle). Meist richtig: der Paketdienst, mit dem Sie verschicken.', 'Info', 'zoll-agency' ),
			'zahlungsart'      => _x( 'Beim Zoll: Zahlungsart der Beförderungskosten. Gemeint ist, wie Sie den Paketdienst oder die Spedition bezahlen, nicht wie Ihr Kunde bezahlt. Der Zoll will das bei Sendungen etwa nach Großbritannien, in die USA oder in die Türkei wissen. Meist richtig: Kundenkonto beim Paketdienst.', 'Info', 'zoll-agency' ),
			'verpackung'       => _x( 'Beim Zoll: Packstückart. Wie die Sendung verpackt ist; der Zoll zählt die Packstücke. Meist richtig: Karton.', 'Info', 'zoll-agency' ),
			'incoterm'         => _x( 'Beim Zoll: Lieferbedingung nach den Incoterms® (etwa DAP, DDP). Sie sagt, bis wohin Sie Versand und Risiko tragen und wer Zoll und Einfuhrsteuern im Zielland zahlt. Meist richtig bei Paketen an Privatkunden: Ihr Kunde zahlt Zoll und Steuern bei der Zustellung (DAP). Welche passt, zeigt „Welche Incoterms®-Klausel passt?“ auf zoll.agency.', 'Info', 'zoll-agency' ),
			'eori'             => _x( 'EORI steht für die Nummer, unter der Ihr Unternehmen beim Zoll in der ganzen EU geführt wird (Economic Operators Registration and Identification). Ohne sie nimmt der Zoll keine Ausfuhranmeldung an. Sie ist kostenlos, wird online im Zoll-Portal beantragt und beginnt in Deutschland mit DE. Ob eine Nummer gilt, zeigt „EORI-Nummer prüfen“ auf zoll.agency.', 'Info', 'zoll-agency' ),
			'packort'          => _x( 'Wo die Ware gepackt wird und bereitsteht, kann der Zoll sie ansehen (beim Zoll: Gestellung am Warenort). Nach diesem Ort richtet sich das zuständige Zollamt (beim Zoll: Ausfuhrzollstelle) und damit Dienstschluss und Feiertage. Meist richtig: leer lassen, wenn Sie an Ihrer Firmenanschrift packen. Das Zollamt zu einer Postleitzahl zeigt „Ausfuhrzollstelle finden“ auf zoll.agency.', 'Info', 'zoll-agency' ),
			'packtag'          => _x( 'Der Werktag, an dem die gepackte Ware für den Zoll bereitsteht (beim Zoll: Gestellung). Die Anmeldung muss am Arbeitstag davor bis 2 Stunden vor Dienstschluss beim zuständigen Zollamt sein (beim Zoll: Ausfuhrzollstelle). Meist richtig: der Tag, an dem Sie verschicken.', 'Info', 'zoll-agency' ),
			'datei'            => _x( 'Die Datei ist die fertige Ausfuhranmeldung. Sie laden sie im Zoll-Portal hoch (beim Zoll: IAA-Plus) und senden sie dort ab. Die Artikelliste (beim Zoll: Positionen) ist für Ihre Unterlagen.', 'Info', 'zoll-agency' ),
			'artikelzeile'     => _x( 'Beim Zoll: Position. Jede Zeile der Ausfuhranmeldung beschreibt eine Ware mit Warennummer, Menge, Wert und Gewicht. Die erste Zeile ist im Preis der Anmeldung enthalten, jede weitere kostet extra; die Preise stehen auf zoll.agency unter „Preise“.', 'Info', 'zoll-agency' ),
			// Plugin-Prüfung 0.1.7 (F8, Foto 07): die Vorschrift aus „Als Geschenkset zählt …“ nur hier
			'geschenkset'      => _x( 'Beim Zoll: Allgemeine Vorschrift 3 b für die Auslegung des Zolltarifs. Ein Set für den Einzelverkauf (etwa Flasche mit Glas in einer Geschenkbox) bekommt die Warennummer der Ware, die ihm den Charakter gibt; Glas und Box zählen dann nicht eigens.', 'Info', 'zoll-agency' ),
			'auskunft'         => _x( 'Beim Zoll: verbindliche Zolltarifauskunft (vZTA). Sie wird beim Zoll beantragt und gilt in der ganzen EU; ohne sie verantworten Sie die Warennummer selbst.', 'Info', 'zoll-agency' ),
			'gebiet'           => _x( 'Manche Länder und Gebiete stehen nicht in der Liste der Länder, für die der Zoll Ausfuhranmeldungen annimmt (beim Zoll: Bestimmungsland). Für Sendungen dorthin gelten eigene Wege.', 'Info', 'zoll-agency' ),
			'sanktionen'       => _x( 'Für dieses Land gelten Sanktionen der EU: Viele Waren dürfen gar nicht oder nur mit Genehmigung dorthin. Die Genehmigung erteilt das Bundesamt für Wirtschaft und Ausfuhrkontrolle (BAFA).', 'Info', 'zoll-agency' ),
		);
	}

	/**
	 * Ein Info-Text, leer, wenn es den Schlüssel nicht gibt.
	 *
	 * @param string $schluessel Schlüssel aus ``texte``.
	 */
	public static function text( string $schluessel ): string {
		return self::texte()[ $schluessel ] ?? '';
	}

	/**
	 * Der Knopf „i“ als HTML (übersteht wp_kses_post; tabindex setzt das Skript). Leer, wenn es den Text nicht gibt.
	 *
	 * @param string $schluessel Schlüssel aus ``texte``.
	 */
	public static function knopf( string $schluessel ): string {
		$text = self::text( $schluessel );
		if ( '' === $text ) {
			return '';
		}
		return ' <span class="zoll-agency-info" role="button" aria-label="' . esc_attr__( 'Info', 'zoll-agency' ) . '" data-info="' . esc_attr( $schluessel ) . '" data-tip="' . esc_attr( $text ) . '" title="' . esc_attr( $text ) . '">i</span>';
	}

	/**
	 * Skript und Aussehen auf den Seiten von WooCommerce (Produkt, Bestellung, Einstellungen) und der Liste der Getränke.
	 */
	public static function skript(): void {
		$bildschirm = get_current_screen();
		$seiten     = function_exists( 'wc_get_screen_ids' ) ? wc_get_screen_ids() : array();
		if ( ! $bildschirm || ( ! in_array( $bildschirm->id, $seiten, true ) && false === strpos( $bildschirm->id, 'zoll-agency' ) ) ) {
			return;
		}
		wp_enqueue_style( 'zoll-agency-info', ZOLL_AGENCY_URL . 'assets/info.css', array(), ZOLL_AGENCY_VERSION );
		wp_enqueue_script( 'zoll-agency-info', ZOLL_AGENCY_URL . 'assets/info.js', array(), ZOLL_AGENCY_VERSION, true );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur lesen, welcher Reiter offen ist
		$reiter = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : '';
		wp_localize_script(
			'zoll-agency-info',
			'zollAgencyInfo',
			array(
				'info'      => __( 'Info', 'zoll-agency' ),
				// auf unserer Einstellungsseite sind alle Hilfen von WooCommerce (wc_help_tip) unsere
				'umwandeln' => 'woocommerce_page_wc-settings' === $bildschirm->id && Zoll_Agency_Einstellungen::REITER === $reiter ? '1' : '',
			)
		);
	}
}
