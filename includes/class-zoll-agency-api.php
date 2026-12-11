<?php
/**
 * Die Schnittstelle von zoll.agency (/api/v1). Der Registrierungsschlüssel geht nur im Kopf Authorization an die Instanz,
 * nie in die Adresse, nie in den Browser, nie ins Protokoll.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Aufrufe an /api/v1 mit einheitlicher Antwort.
 */
class Zoll_Agency_Api {

	const OPTION_SCHLUESSEL = 'zoll_agency_schluessel';
	const OPTION_ADRESSE    = 'zoll_agency_adresse';
	// Plugin-Befunde2 (Bernd 02.12.2026, B12): Prüfwert aus Adresse und Schlüssel, den zoll.agency zuletzt abgewiesen hat
	const OPTION_ABGEWIESEN = 'zoll_agency_schluessel_abgewiesen';
	const VORGABE_ADRESSE   = 'https://zoll.agency';

	/**
	 * Adresse der Instanz ohne Schrägstrich am Ende.
	 */
	public static function adresse(): string {
		$adresse = (string) get_option( self::OPTION_ADRESSE, self::VORGABE_ADRESSE );
		$adresse = untrailingslashit( esc_url_raw( $adresse, array( 'https', 'http' ) ) );
		return '' === $adresse ? self::VORGABE_ADRESSE : $adresse;
	}

	/**
	 * Ein Link auf eine Seite der Instanz (Konto, Datenschutz …).
	 *
	 * @param string $pfad Pfad mit führendem Schrägstrich.
	 */
	public static function link( string $pfad ): string {
		return self::adresse() . $pfad;
	}

	/**
	 * Ob ein Schlüssel gespeichert ist.
	 */
	public static function hat_schluessel(): bool {
		return '' !== self::schluessel();
	}

	/**
	 * Die ersten 12 Zeichen des Schlüssels (so zeigt ihn auch das Konto bei zoll.agency), sonst leer.
	 */
	public static function schluessel_anfang(): string {
		$s = self::schluessel();
		return '' === $s ? '' : substr( $s, 0, 12 );
	}

	/**
	 * Der Schlüssel. Nur für den Kopf Authorization.
	 */
	private static function schluessel(): string {
		return trim( (string) get_option( self::OPTION_SCHLUESSEL, '' ) );
	}

	/**
	 * Ein Aufruf. Gibt immer ein Feld zurück:
	 * status (0 ohne Antwort), json (Feld oder null), body (Rohtext), kopf (Kopfzeilen), fehler (Klartext für den Händler
	 * oder ''), art (Art des Fehlers, ``fehlertext``), link und link_text (wo er es behebt, sonst leer).
	 *
	 * @param string     $methode       GET, POST, PATCH.
	 * @param string     $pfad          Pfad unter /api/v1, etwa /konto.
	 * @param array|null $daten         Körper als JSON.
	 * @param bool       $mit_schluessel Mit Registrierungsschlüssel.
	 * @param array      $kopf          Weitere Köpfe.
	 * @param int        $warten        Zeitgrenze in Sekunden.
	 */
	public static function aufruf( string $methode, string $pfad, ?array $daten = null, bool $mit_schluessel = true, array $kopf = array(), int $warten = 30 ): array {
		$kopf['Accept'] = 'application/json, */*';
		if ( $mit_schluessel ) {
			if ( ! self::hat_schluessel() ) {
				return self::ergebnis( 0, null, '', array(), self::meldung( 'schluessel', __( 'Es ist kein Registrierungsschlüssel eingetragen. Ohne ihn sendet der Shop nichts an zoll.agency.', 'zoll-agency' ) ) );
			}
			$kopf['Authorization'] = 'Bearer ' . self::schluessel();
		} else {
			// Ohne Schlüssel zählt die Grenze der kostenlosen Werkzeuge je Shop (Kopf X-Shop-Adresse).
			$kopf['X-Shop-Adresse'] = home_url( '/' );
		}
		$args = array(
			'method'      => $methode,
			'timeout'     => $warten,
			'redirection' => 0,
			'headers'     => $kopf,
			'user-agent'  => 'ZollAgencyWoo/' . ZOLL_AGENCY_VERSION . '; WordPress/' . get_bloginfo( 'version' ),
		);
		if ( null !== $daten ) {
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = wp_json_encode( $daten );
		}
		$antwort = wp_remote_request( self::adresse() . '/api/v1' . $pfad, $args );
		if ( is_wp_error( $antwort ) ) {
			return self::ergebnis( 0, null, '', array(), self::netzfehler( $antwort, $warten ) );
		}
		$status = (int) wp_remote_retrieve_response_code( $antwort );
		if ( $mit_schluessel && 401 === $status ) {
			update_option( self::OPTION_ABGEWIESEN, self::pruefwert(), false );
		} elseif ( $mit_schluessel && $status >= 200 && $status < 300 && false !== get_option( self::OPTION_ABGEWIESEN, false ) ) {
			delete_option( self::OPTION_ABGEWIESEN );
		}
		$body   = (string) wp_remote_retrieve_body( $antwort );
		$json   = json_decode( $body, true );
		$kopfe  = wp_remote_retrieve_headers( $antwort );
		$fehler = self::meldung( '', '' );
		if ( $status >= 300 && $status < 400 ) {
			// B13: Weiterleitungen folgt der Shop nicht (Schlüssel im Kopf); meist http statt https oder eine alte Adresse
			$fehler = self::fremde_adresse( esc_url_raw( (string) wp_remote_retrieve_header( $antwort, 'location' ) ) );
		} elseif ( $status >= 400 || $status < 200 ) {
			$fehler = self::fehlertext( $status, is_array( $json ) ? $json : array(), $kopfe, $pfad );
		}
		return self::ergebnis( $status, is_array( $json ) ? $json : null, $body, $kopfe, $fehler );
	}

	/**
	 * Ein kostenloses Werkzeug (POST /werkzeuge/…), das auch ohne Schlüssel geht. KI-Suche nach Stufe (Bernd 05.12.2026):
	 * Ist ein Schlüssel eingetragen, geht er mit, nur im Kopf Authorization; mit Abo zählen die Suchen mit KI dann nach
	 * der Stufe des Kontos. Ein ungültiger oder gesperrter Schlüssel verhindert die kostenlose Suche nicht: zoll.agency
	 * sucht dann wie ohne Schlüssel und antwortet nie mit 401.
	 *
	 * @param string $name   Name des Werkzeugs, etwa warennummer_suchen.
	 * @param array  $daten  Argumente.
	 * @param int    $warten Zeitgrenze in Sekunden.
	 */
	public static function werkzeug( string $name, array $daten, int $warten = 30 ): array {
		$kopf = self::hat_schluessel() ? array( 'Authorization' => 'Bearer ' . self::schluessel() ) : array();
		return self::aufruf( 'POST', '/werkzeuge/' . rawurlencode( $name ), $daten, false, $kopf, $warten );
	}

	/**
	 * GET /api/v1/ki_suchen: wie viele Suchen mit KI in diesem Monat noch bleiben (Plugin 0.1.8 Funktionstest Staging,
	 * Bernd 06.12.2026), mit dem Schlüssel, wenn einer eingetragen ist (im Abo zählt das Konto), sonst je Shop.
	 */
	public static function ki_suchen(): array {
		$kopf = self::hat_schluessel() ? array( 'Authorization' => 'Bearer ' . self::schluessel() ) : array();
		return self::aufruf( 'GET', '/ki_suchen', null, false, $kopf, 10 );
	}

	/**
	 * Prüfwert aus Adresse und Schlüssel (der Schlüssel selbst wird nie gespeichert außer in seiner Option).
	 */
	public static function pruefwert(): string {
		return hash( 'sha256', self::adresse() . '|' . self::schluessel() );
	}

	/**
	 * Ob zoll.agency genau diesen Schlüssel unter genau dieser Adresse zuletzt abgewiesen hat (B12). Ein neuer Schlüssel
	 * oder eine andere Adresse gilt als nicht geprüft.
	 */
	public static function schluessel_abgewiesen(): bool {
		$wert = get_option( self::OPTION_ABGEWIESEN, '' );
		return self::hat_schluessel() && is_string( $wert ) && '' !== $wert && hash_equals( $wert, self::pruefwert() );
	}

	/**
	 * Eine Meldung für den Händler: Art, Text, Link.
	 *
	 * @param string $art       weg, zeit, stoerung, schluessel, abo, eingabe, grenze, unbekannt, adresse, sonst oder ''.
	 * @param string $text      Klartext.
	 * @param string $link      Adresse, wo er es behebt.
	 * @param string $link_text Text des Links.
	 */
	private static function meldung( string $art, string $text, string $link = '', string $link_text = '' ): array {
		return array(
			'art'       => $art,
			'text'      => $text,
			'link'      => $link,
			'link_text' => $link_text,
		);
	}

	/**
	 * Keine Antwort (Plugin-Meldungen, Bernd 02.12.2026: vorher hieß auch eine Zeitüberschreitung „nicht erreichbar“).
	 * Zeitüberschreitung: zoll.agency hat die Anfrage vielleicht bekommen; sonst ist nichts angekommen.
	 *
	 * @param WP_Error $e      Fehler von wp_remote_request.
	 * @param int      $warten Zeitgrenze in Sekunden.
	 */
	private static function netzfehler( WP_Error $e, int $warten ): array {
		if ( preg_match( '/timed out|cURL error 28|Zeitüberschreitung|timeout/i', $e->get_error_message() ) ) {
			return self::meldung(
				'zeit',
				sprintf(
					/* translators: %d: Sekunden */
					_n( 'zoll.agency hat nicht rechtzeitig geantwortet (nach %d Sekunde abgebrochen). Bitte in einigen Minuten erneut versuchen.', 'zoll.agency hat nicht rechtzeitig geantwortet (nach %d Sekunden abgebrochen). Bitte in einigen Minuten erneut versuchen.', $warten, 'zoll-agency' ),
					$warten
				)
			);
		}
		// Plugin-Befunde2 (Bernd 02.12.2026, B13): erst die Adresse prüfen, stimmt sie, später erneut versuchen
		$vorgabe = self::VORGABE_ADRESSE === self::adresse();
		return self::meldung(
			'weg',
			$vorgabe
				? __( 'Der Shop erreicht zoll.agency gerade nicht; es wurde nichts gesendet. Die Adresse in den Einstellungen stimmt (https://zoll.agency). Bitte später erneut versuchen; klappt es dann noch nicht, liegt es oft an einer Sperre für Verbindungen nach außen beim Hoster des Shops.', 'zoll-agency' )
				/* translators: %s: Adresse von zoll.agency aus den Einstellungen */
				: sprintf( __( 'Der Shop erreicht zoll.agency unter %s nicht; es wurde nichts gesendet. Prüfen Sie die Adresse in den Einstellungen (richtig: https://zoll.agency); stimmt sie, später erneut versuchen.', 'zoll-agency' ), self::adresse() ),
			Zoll_Agency_Einstellungen::adresse_der_seite(),
			__( 'Einstellungen › Zoll.Agency öffnen', 'zoll-agency' )
		);
	}

	/**
	 * Unter der Adresse antwortet etwas, aber kein zoll.agency (B13: eine fremde Seite, eine Weiterleitung, eine Instanz
	 * ohne Schnittstelle für Shops). Vorher hieß das „Die Schnittstelle ist unter … nicht eingeschaltet“.
	 *
	 * @param string $weiter Ziel einer Weiterleitung oder leer.
	 */
	private static function fremde_adresse( string $weiter = '' ): array {
		return self::meldung(
			'adresse',
			( '' !== $weiter
				/* translators: 1: Adresse aus den Einstellungen, 2: Ziel der Weiterleitung */
				? sprintf( __( 'Unter %1$s antwortet kein zoll.agency, sondern eine Weiterleitung auf %2$s; es wurde nichts gesendet.', 'zoll-agency' ), self::adresse(), $weiter )
				/* translators: %s: Adresse aus den Einstellungen */
				: sprintf( __( 'Unter %s antwortet kein zoll.agency; es wurde nichts gesendet.', 'zoll-agency' ), self::adresse() ) )
			. ' ' . __( 'Prüfen Sie die Adresse in den Einstellungen (richtig: https://zoll.agency); stimmt sie, später erneut versuchen.', 'zoll-agency' ),
			Zoll_Agency_Einstellungen::adresse_der_seite(),
			__( 'Einstellungen › Zoll.Agency öffnen', 'zoll-agency' )
		);
	}

	/**
	 * Klartext eines Fehlers je Code der Schnittstelle (Plugin-Meldungen, Bernd 02.12.2026: „Beim letzten Mal ist niemand
	 * daraus schlau geworden.“). Die Texte der Schnittstelle richten sich an Entwickler („siehe felder“, „Retry-After“); der
	 * Händler bekommt, was los ist, wo er es ändert und was danach passiert. Was danach mit der Anmeldung ist (gebucht oder
	 * nicht), sagt die Bestellung (``Zoll_Agency_Bestellung::fehler_melden``). Der Schlüssel steht nie darin.
	 *
	 * @param int    $status HTTP-Status.
	 * @param array  $json   Antwort {fehler, code, felder}.
	 * @param mixed  $kopf   Kopfzeilen.
	 * @param string $pfad   Pfad unter /api/v1.
	 */
	private static function fehlertext( int $status, array $json, $kopf, string $pfad = '' ): array {
		$text = isset( $json['fehler'] ) && is_string( $json['fehler'] ) ? $json['fehler'] : '';
		$code = isset( $json['code'] ) && is_string( $json['code'] ) ? $json['code'] : '';
		$abo  = array( self::link( '/konto/abo' ), __( 'Ihr Abo im Konto bei zoll.agency öffnen', 'zoll-agency' ) );
		if ( 401 === $status ) {
			return self::meldung(
				'schluessel',
				__( 'Der Registrierungsschlüssel wurde nicht angenommen: zoll.agency kennt ihn nicht oder er ist gesperrt. Legen Sie im Konto bei zoll.agency einen neuen Schlüssel an und tragen Sie ihn unter Einstellungen › Zoll.Agency ein. Bis dahin sendet der Shop nichts.', 'zoll-agency' ),
				self::link( '/konto/schluessel' ),
				__( 'Registrierungsschlüssel im Konto anlegen', 'zoll-agency' )
			);
		}
		if ( 429 === $status ) {
			$sekunden = max( 1, is_object( $kopf ) || is_array( $kopf ) ? (int) ( $kopf['retry-after'] ?? 0 ) : 0 );
			return self::meldung(
				'grenze',
				sprintf(
					/* translators: %d: Sekunden */
					_n( 'Der Shop hat in kurzer Zeit sehr viele Anfragen an zoll.agency geschickt. Bitte in %d Sekunde erneut klicken; diese Anfrage wurde nicht bearbeitet.', 'Der Shop hat in kurzer Zeit sehr viele Anfragen an zoll.agency geschickt. Bitte in %d Sekunden erneut klicken; diese Anfrage wurde nicht bearbeitet.', $sekunden, 'zoll-agency' ),
					$sekunden
				)
			);
		}
		// Bernd 01.12.2026: /konto und die Werkzeuge gibt es auf jeder Instanz mit eingeschalteter Schnittstelle; ein 404
		// dort oder ohne Code der Schnittstelle heißt: unter dieser Adresse antwortet kein zoll.agency (B13)
		if ( 404 === $status && ( '/konto' === $pfad || 0 === strpos( $pfad, '/werkzeuge' ) || '' === $code ) ) {
			return self::fremde_adresse();
		}
		// B13: eine fremde Seite antwortet mit HTML (403, 405 …); zoll.agency antwortet immer mit JSON
		if ( $status < 500 && ! $json ) {
			return self::fremde_adresse();
		}
		switch ( $code ) {
			case 'unbekannt':
				return self::meldung( 'unbekannt', __( 'zoll.agency kennt diese Anmeldung nicht (mehr), oder sie gehört zu einem anderen Konto als der eingetragene Registrierungsschlüssel.', 'zoll-agency' ) );
			case 'zahlung_fehlt':
				return self::meldung( 'abo', __( 'Für diese Anmeldung fehlt ein Abo oder eine hinterlegte Zahlart in Ihrem Konto bei zoll.agency.', 'zoll-agency' ), (string) ( $json['konto_url'] ?? $abo[0] ), __( 'Abo oder Zahlart im Konto hinterlegen', 'zoll-agency' ) );
			case 'abo_ueberfaellig':
				return self::meldung( 'abo', __( 'Der letzte Einzug für Ihr Abo bei zoll.agency ist fehlgeschlagen. Bis die Zahlung da ist, erzeugt zoll.agency keine neuen Anmeldungen. Ändern Sie die Zahlart im Konto unter „Ihr Abo“ mit „Zahlart ändern“.', 'zoll-agency' ), $abo[0], $abo[1] );
			case 'einzelkauf_grenze':
				return self::meldung( 'abo', __( 'Ohne Abo ist die Zahl der Anmeldungen je Monat begrenzt, bis Ihre erste Monatsrechnung bezahlt ist, und diese Grenze ist erreicht. Mit einem Abo im Konto unter „Ihr Abo“ geht es sofort weiter.', 'zoll-agency' ), $abo[0], $abo[1] );
			case 'zahlung_offen':
				return self::meldung( 'abo', __( 'Zu dieser Anmeldung ist im Konto bei zoll.agency eine Bezahlung begonnen und nicht abgeschlossen. Schließen Sie sie dort ab oder brechen Sie sie ab.', 'zoll-agency' ), self::link( '/konto' ), __( 'Konto bei zoll.agency öffnen', 'zoll-agency' ) );
			case 'erzeugt':
				return self::meldung( 'sonst', __( 'Die Datei zu dieser Anmeldung ist schon erzeugt. Ändern lässt sie sich nur noch im Konto bei zoll.agency.', 'zoll-agency' ), self::link( '/konto' ), __( 'Konto bei zoll.agency öffnen', 'zoll-agency' ) );
			case 'ende':
				return self::meldung( 'sonst', __( 'zoll.agency erstellt für diese Bestellung keine Ausfuhranmeldung. „Erneut prüfen“ zeigt den Grund.', 'zoll-agency' ) );
			case 'rueckfrage':
				return self::meldung( 'sonst', __( 'Für die Ausfuhranmeldung fehlen noch Angaben. „Erneut prüfen“ zeigt, welche.', 'zoll-agency' ) );
			case 'positionen':
				return self::meldung( 'eingabe', __( 'Eine Ausfuhranmeldung über das Plugin hat 1 bis 99 Artikel. Teilen Sie größere Bestellungen auf mehrere Anmeldungen im Konto bei zoll.agency auf.', 'zoll-agency' ), self::link( '/konto' ), __( 'Konto bei zoll.agency öffnen', 'zoll-agency' ) );
			case 'eingabe':
			case 'unbekanntes_feld':
			case 'idempotency_key':
			case 'schluessel_in_adresse':
				return self::meldung( 'eingabe', __( 'zoll.agency hat die Daten dieser Bestellung nicht angenommen.', 'zoll-agency' ) );
		}
		if ( $status >= 500 || '' === $text ) {
			return self::meldung( 'stoerung', __( 'Bei zoll.agency ist gerade eine Störung. Bitte in einigen Minuten erneut versuchen; hält sie an, schreiben Sie uns.', 'zoll-agency' ), self::link( '/kontakt' ), __( 'Kontakt zu zoll.agency', 'zoll-agency' ) );
		}
		return self::meldung( 'sonst', $text );
	}

	/**
	 * Einheitliches Ergebnis.
	 *
	 * @param int        $status Status.
	 * @param array|null $json   JSON.
	 * @param string     $body   Rohtext.
	 * @param mixed      $kopf   Kopfzeilen.
	 * @param array      $fehler Meldung (``meldung``).
	 */
	private static function ergebnis( int $status, ?array $json, string $body, $kopf, array $fehler ): array {
		return array(
			'status'    => $status,
			'json'      => $json,
			'body'      => $body,
			'kopf'      => $kopf,
			'fehler'    => $fehler['text'],
			'art'       => $fehler['art'],
			'link'      => $fehler['link'],
			'link_text' => $fehler['link_text'],
		);
	}
}
