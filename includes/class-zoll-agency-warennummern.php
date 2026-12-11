<?php
/**
 * WooCommerce › Warennummern (Warennummern für viele Produkte mit Bestätigung, Bernd 05.12.2026: „Wie machst Du denn das
 * mit der Suche bei mehreren hundert Produkten? Wie stimmt der Kunde da zu und sucht die Nummer heraus?“): alle Produkte
 * und Varianten ohne Warennummer, 50 je Seite. „Vorschläge holen für diese Seite“ sucht je Zeile über AJAX, so viele
 * zugleich wie eingestellt (``Zoll_Agency_Einstellungen::zugleich``, Vorgabe eine; ein Produkt je Aufruf, kein langer
 * PHP-Lauf, kein WP-Cron), und merkt das Ergebnis am Produkt (``VORSCHLAG``). Der
 * Händler klickt je Zeile die passende Nummer an; „Markierte übernehmen“ schreibt sie in leere Felder und legt den
 * Nachweis an (``NACHWEIS``).
 *
 * Grundsatz: Keine Nummer wird gesetzt, ohne dass der Händler sie gesehen und angeklickt hat. Es gibt keinen Knopf „alle
 * übernehmen“, und nichts ist vorbelegt (Plugin 0.1.8 Staging-Befunde, Bernd 06.12.2026: zwei von zehn echten
 * Vorschlägen waren falsch und trotzdem vorbelegt; ein vorbelegtes Häkchen wirkt wie geprüft). Der
 * Nachweis hält fest, wer wann welche Nummer übernommen hat, welche Möglichkeiten zu sehen waren und mit welchem Suchtext
 * gesucht wurde (Agentur-Vertrag Nr. 2.3: „wir verwenden die Nummer erst, wenn Sie sie bestätigt haben“).
 *
 * Nur, wenn der Shop zoll.agency nutzt (wie die Getränkeangaben); gesucht wird nur mit eingeschalteter
 * Warennummernsuche (readme „External services“).
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Liste der Produkte ohne Warennummer, Vorschläge und Nachweis der Übernahme.
 */
class Zoll_Agency_Warennummern {

	const SEITE    = 'zoll-agency-warennummern';
	const AKTION   = 'zoll_agency_warennummern';
	const HOLEN    = 'zoll_agency_warennummern_holen';
	const MELDUNG  = 'zoll_agency_warennummern_meldung_';
	const JE_SEITE = 50;
	const RECHT    = 'edit_products';
	const FILTER   = array( 'ohne', 'vorschlag', 'alle' );

	/**
	 * Metafeld mit dem gemerkten Ergebnis der Suche je Produkt oder Variante: basis (Suchtext aus den Produktdaten zur
	 * Zeit der Suche), suchtext (womit gesucht wurde, auch vom Händler geändert), gesucht (UTC, ISO), jahr (Zolltarif),
	 * art, ueblich (bool), treffer (übliche Nummern) und alternativen (Satz mit Nummern), je Nummer nummer, text, wortlaut,
	 * einheit. Gilt nur, solange ``suchtext()`` des Produkts gleich ``basis`` ist.
	 */
	const VORSCHLAG = '_za_warennummer_vorschlag';

	/**
	 * Metafeld mit dem Nachweis: aktuell (nummer, zeit UTC ISO, benutzer_id, benutzer, suchtext, gezeigt, herkunft
	 * liste|produkt|selbst) und verlauf (frühere Stände, der jüngste zuerst, höchstens ``VERLAUF``).
	 */
	const NACHWEIS = '_za_warennummer_nachweis';
	const VERLAUF  = 10;

	/**
	 * Haken setzen.
	 */
	public static function starten(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menue' ), 61 );
		add_action( 'admin_post_' . self::AKTION, array( __CLASS__, 'uebernehmen' ) );
		add_action( 'wp_ajax_' . self::HOLEN, array( __CLASS__, 'holen' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'skript' ) );
	}

	/**
	 * Ob die Seite da ist: wie die Getränkeangaben nur, wenn der Shop zoll.agency nutzt.
	 */
	public static function an(): bool {
		return Zoll_Agency_Getraenke::an();
	}

	/**
	 * Adresse der Seite.
	 *
	 * @param string $filter ohne, vorschlag oder alle.
	 */
	public static function adresse( string $filter = 'ohne' ): string {
		return add_query_arg( 'filter', $filter, admin_url( 'admin.php?page=' . self::SEITE ) );
	}

	/**
	 * Unterpunkt unter WooCommerce.
	 */
	public static function menue(): void {
		if ( ! self::an() ) {
			return;
		}
		add_submenu_page(
			'woocommerce',
			__( 'Warennummern für Ihre Produkte', 'zoll-agency' ),
			__( 'Warennummern', 'zoll-agency' ),
			self::RECHT,
			self::SEITE,
			array( __CLASS__, 'zeigen' )
		);
	}

	/**
	 * Skript nur auf dieser Seite.
	 *
	 * @param string $seite Hook der Seite.
	 */
	public static function skript( $seite ): void {
		if ( 'woocommerce_page_' . self::SEITE !== $seite ) {
			return;
		}
		Zoll_Agency_Produkt::ki_skript();
		wp_enqueue_script( 'zoll-agency-warennummern', ZOLL_AGENCY_URL . 'assets/warennummern.js', array( 'zoll-agency-ki' ), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-warennummern',
			'zollAgencyWarennummern',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'aktion'    => self::HOLEN,
				'nonce'     => wp_create_nonce( self::HOLEN ),
				'zugleich'  => Zoll_Agency_Einstellungen::zugleich(),
				/* translators: 1: fertige Zeilen, 2: alle Zeilen */
				'fortschritt' => __( '%1$d von %2$d', 'zoll-agency' ),
				'fertig'    => __( 'Fertig. Klicken Sie je Produkt die passende Nummer an und dann „Markierte übernehmen“.', 'zoll-agency' ),
				'nichts'    => __( 'Auf dieser Seite ist nichts mehr zu suchen.', 'zoll-agency' ),
				'stoerung'  => __( 'zoll.agency hat eben nicht geantwortet. Die übrigen Produkte sind noch nicht gesucht; bitte versuchen Sie es später erneut.', 'zoll-agency' ),
				/* translators: %d: Sekunden */
				'warten'    => __( 'Kurz warten (%d Sekunden), dann geht es weiter …', 'zoll-agency' ),
				'sucht'     => __( 'wird gesucht …', 'zoll-agency' ),
				'offen'     => __( 'noch nicht gesucht', 'zoll-agency' ),
				'geaendert' => __( 'Suchtext geändert: Der Vorschlag gilt nicht mehr. Bitte „Vorschläge holen für diese Seite“ klicken.', 'zoll-agency' ),
			)
		);
	}

	// -- Zeilen ------------------------------------------------------------------------------------------------------

	/**
	 * Die Zeilen nach Filter, nach Name: einfache Produkte und Varianten (wie die Getränkeangaben).
	 *
	 * @param string $filter ohne (ohne Warennummer), vorschlag (mit Vorschlag, noch nicht übernommen) oder alle.
	 * @return int[] IDs.
	 */
	public static function zeilen( string $filter ): array {
		// Plugin 0.1.8 Staging-Befunde (Bernd 06.12.2026): Auswahl und Zählung aus der Datenbank, geladen werden nur die
		// Zeilen der Seite (vorher jedes Produkt: 1.522 Zeilen, 5,1 s, Abbruch an der Speichergrenze von 256 MB)
		$katalog = Zoll_Agency_Felder::katalog();
		if ( 'alle' === $filter ) {
			return array_keys( $katalog );
		}
		$ohne = array();
		foreach ( $katalog as $id => $w ) {
			if ( '' === $w['warennummer'] ) {
				$ohne[ $id ] = $w['stand'];
			}
		}
		if ( 'vorschlag' !== $filter ) {
			return array_keys( $ohne );
		}
		// ob ein gemerkter Vorschlag noch gilt, hängt am Suchtext des Produkts (``vorschlag``) und braucht das Produkt;
		// geprüft werden nur Zeilen mit dem Metafeld, je Zeile gemerkt bis zur nächsten Änderung des Produkts oder des
		// Vorschlags (Prüfsumme des Metafelds im Stand: eine neue Suche schreibt nur das Metafeld, und bis zu drei Suchen
		// laufen gleichzeitig, deshalb schreibt keine in den Transient)
		global $wpdb;
		$mit = array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- je Aufruf der Seite einmal.
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT post_id, MD5(meta_value) FROM {$wpdb->postmeta} WHERE meta_key = %s ORDER BY meta_id ASC", self::VORSCHLAG ), ARRAY_N ) as $m ) {
			$mit[ (int) $m[0] ] = $mit[ (int) $m[0] ] ?? (string) $m[1];
		}
		$stand = array();
		foreach ( array_intersect_key( $ohne, $mit ) as $id => $s ) {
			$stand[ $id ] = $s . '|' . $mit[ $id ];
		}
		return Zoll_Agency_Felder::je_zeile_gemerkt(
			self::LISTE,
			$stand,
			static function ( array $produkte ): array {
				return array_keys(
					array_filter(
						$produkte,
						static function ( $p ) {
							return null !== self::vorschlag( $p );
						}
					)
				);
			}
		);
	}

	/**
	 * Transient: je Zeile mit gemerktem Vorschlag, ob er noch gilt (``Zoll_Agency_Felder::je_zeile_gemerkt``).
	 */
	const LISTE = 'zoll_agency_warennummern_vorschlag';

	/**
	 * Zeitgrenze einer Suche der Liste in Sekunden (``suchen_fuer``).
	 */
	const WARTEN = 20;

	/**
	 * Pause in Sekunden, bevor eine Zeile neu gesucht wird, wenn die Suche mit KI bei zoll.agency eben nicht geantwortet
	 * hat (``ki_ausfall``).
	 */
	const WARTEN_AUSFALL = 5;

	/**
	 * Was die Liste „mit Vorschlag“ je Zeile gemerkt hat, ganz verwerfen.
	 */
	public static function vergessen(): void {
		delete_transient( self::LISTE );
	}

	/**
	 * Der gemerkte Vorschlag, wenn er noch gilt: gesucht mit den Produktdaten von jetzt (``suchtext()`` gleich ``basis``).
	 * Ein Vorschlag ohne Nummer (keine gefunden) gilt auch; er zeigt dann den Satz dazu.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	public static function vorschlag( WC_Product $p ): ?array {
		$v = $p->get_meta( self::VORSCHLAG );
		if ( ! is_array( $v ) || ! isset( $v['basis'], $v['suchtext'] ) ) {
			return null;
		}
		return Zoll_Agency_Produkt::suchtext( $p ) === $v['basis'] ? $v : null;
	}

	/**
	 * Das Ergebnis der Suche (``Zoll_Agency_Produkt::ergebnis``) so, wie es am Produkt gemerkt wird: die übliche(n)
	 * Nummer(n) und je andere Möglichkeit ihr Satz mit Nummern. Gezeigt und übernommen wird je Nummer die Codenummer,
	 * wenn zoll.agency eine nennt, sonst die Warennummer (wie „Übernehmen“ im Reiter „Zoll“).
	 *
	 * @param array  $e        Ergebnis.
	 * @param string $basis    Suchtext aus den Produktdaten.
	 * @param string $suchtext Womit gesucht wurde.
	 */
	public static function merken( array $e, string $basis, string $suchtext ): array {
		$nummer = static function ( array $t ): array {
			return array(
				'nummer'   => '' !== $t['codenummer'] ? $t['codenummer'] : $t['warennummer'],
				'text'     => $t['text'],
				'wortlaut' => $t['wortlaut'],
				'einheit'  => $t['einheit'],
			);
		};
		$anders = array();
		$alt    = array();
		foreach ( $e['alternativen'] as $a ) {
			foreach ( $a['treffer'] as $t ) {
				$anders[ $t['warennummer'] ] = true;
			}
			$alt[] = array(
				'satz'    => $a['satz'],
				'treffer' => array_map( $nummer, $a['treffer'] ),
			);
		}
		$ueblich = array();
		if ( 'treffer' === $e['art'] && $e['ueblich'] ) {
			foreach ( $e['treffer'] as $t ) {
				if ( ! isset( $anders[ $t['warennummer'] ] ) ) {
					$ueblich[] = $nummer( $t );
				}
			}
		}
		return array(
			'basis'        => $basis,
			'suchtext'     => $suchtext,
			'gesucht'      => gmdate( 'c' ),
			'jahr'         => $e['jahr'],
			'art'          => $e['art'],
			'ueblich'      => $e['ueblich'],
			'treffer'      => $ueblich,
			'alternativen' => 'treffer' === $e['art'] ? $alt : array(),
		);
	}

	/**
	 * Alle Nummern eines Vorschlags, die übliche zuerst.
	 *
	 * @param array $v Vorschlag.
	 * @return string[]
	 */
	public static function nummern( array $v ): array {
		$aus = array_column( (array) ( $v['treffer'] ?? array() ), 'nummer' );
		foreach ( (array) ( $v['alternativen'] ?? array() ) as $a ) {
			$aus = array_merge( $aus, array_column( (array) $a['treffer'], 'nummer' ) );
		}
		return array_values( array_unique( array_map( 'strval', $aus ) ) );
	}

	/**
	 * Was der Händler gesehen hat, für den Nachweis: die übliche(n) Nummer(n) und je andere Möglichkeit Satz und Nummern.
	 *
	 * @param array|null $v Vorschlag.
	 */
	public static function gezeigt( ?array $v ): array {
		if ( ! $v ) {
			return array(
				'ueblich'      => array(),
				'alternativen' => array(),
			);
		}
		return array(
			'ueblich'      => array_values( array_column( (array) $v['treffer'], 'nummer' ) ),
			'alternativen' => array_map(
				static function ( $a ) {
					return array(
						'satz'    => (string) $a['satz'],
						'nummern' => array_values( array_column( (array) $a['treffer'], 'nummer' ) ),
					);
				},
				(array) $v['alternativen']
			),
		);
	}

	// -- Nachweis ----------------------------------------------------------------------------------------------------

	/**
	 * Der Nachweis eines Produkts: aktuell (oder null) und verlauf.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 * @return array{aktuell:?array,verlauf:array}
	 */
	public static function nachweis( WC_Product $p ): array {
		$n = $p->get_meta( self::NACHWEIS );
		return array(
			'aktuell' => is_array( $n ) && isset( $n['aktuell'] ) && is_array( $n['aktuell'] ) ? $n['aktuell'] : null,
			'verlauf' => is_array( $n ) && isset( $n['verlauf'] ) && is_array( $n['verlauf'] ) ? array_values( $n['verlauf'] ) : array(),
		);
	}

	/**
	 * Einen neuen Stand festhalten (am Objekt, gespeichert wird mit ``save()``): der bisherige wandert in den Verlauf
	 * (der jüngste zuerst, höchstens ``VERLAUF``). Ohne Nummer gibt es keinen neuen Stand, nur den Verlauf.
	 *
	 * @param WC_Product $p        Produkt oder Variante.
	 * @param string     $nummer   Die Nummer im Feld (leer: gelöscht).
	 * @param string     $herkunft liste, produkt oder selbst.
	 * @param string     $suchtext Womit gesucht wurde (bei „selbst“ leer).
	 * @param array      $gezeigt  ``gezeigt()``.
	 */
	public static function festhalten( WC_Product $p, string $nummer, string $herkunft, string $suchtext = '', array $gezeigt = array() ): void {
		$n = self::nachweis( $p );
		if ( $n['aktuell'] ) {
			array_unshift( $n['verlauf'], $n['aktuell'] );
		}
		$benutzer = wp_get_current_user();
		$aktuell  = '' === $nummer ? null : array(
			'nummer'      => $nummer,
			'zeit'        => gmdate( 'c' ),
			'benutzer_id' => (int) $benutzer->ID,
			'benutzer'    => (string) $benutzer->user_login,
			'suchtext'    => $suchtext,
			'gezeigt'     => $gezeigt ? $gezeigt : self::gezeigt( null ),
			'herkunft'    => $herkunft,
		);
		$p->update_meta_data(
			self::NACHWEIS,
			array(
				'aktuell' => $aktuell,
				'verlauf' => array_slice( $n['verlauf'], 0, self::VERLAUF ),
			)
		);
	}

	/**
	 * Nach dem Speichern eines Produkts oder einer Variante (Reiter „Zoll“ bzw. Variante; am Objekt vor ``save()``):
	 * Ist die gespeicherte Nummer die eben mit „Übernehmen“ gewählte und eine der gemerkten Möglichkeiten, gilt sie als
	 * übernommen (Herkunft „produkt“). Ist sie sonst eine andere als im Nachweis, ist sie „selbst eingetragen“; der
	 * frühere Stand bleibt im Verlauf.
	 *
	 * @param WC_Product $p           Produkt oder Variante.
	 * @param string     $uebernommen Die mit „Übernehmen“ gewählte Nummer (verborgenes Feld) oder ''.
	 */
	public static function nach_speichern( WC_Product $p, string $uebernommen = '' ): void {
		$nummer = (string) $p->get_meta( Zoll_Agency_Felder::WARENNUMMER );
		$n      = self::nachweis( $p );
		$v      = $p->get_meta( self::VORSCHLAG );
		$v      = is_array( $v ) && isset( $v['suchtext'] ) ? $v : null;
		if ( '' !== $uebernommen && $uebernommen === $nummer && $v && in_array( $nummer, self::nummern( $v ), true ) ) {
			if ( ! $n['aktuell'] || $n['aktuell']['nummer'] !== $nummer || 'selbst' === $n['aktuell']['herkunft'] ) {
				self::festhalten( $p, $nummer, 'produkt', (string) $v['suchtext'], self::gezeigt( $v ) );
			}
			// wie „Markierte übernehmen“ (Plugin 0.1.8 Zoll-Angaben einzeln speichern, Bernd 06.12.2026)
			self::einheit_merken( $v, $nummer );
			$p->delete_meta_data( self::VORSCHLAG );
			return;
		}
		$bisher = $n['aktuell'] ? (string) $n['aktuell']['nummer'] : '';
		if ( $bisher === $nummer || ( '' === $nummer && ! $n['aktuell'] ) ) {
			return;
		}
		self::festhalten( $p, $nummer, 'selbst' );
	}

	/**
	 * Der Satz unter dem Feld Warennummer: „Übernommen am … von …“ bzw. „Selbst eingetragen am … von …“; leer ohne
	 * Nachweis oder wenn die Nummer im Feld eine andere ist (etwa per Import geändert).
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	public static function satz( WC_Product $p ): string {
		$a = self::nachweis( $p )['aktuell'];
		if ( ! $a || (string) $a['nummer'] !== (string) $p->get_meta( Zoll_Agency_Felder::WARENNUMMER ) ) {
			return '';
		}
		$zeit = (int) strtotime( (string) $a['zeit'] );
		// wie die übrigen Zeitangaben des Plugins in deutscher Schreibweise, in der Zeitzone des Shops
		$tag = $zeit ? wp_date( 'd.m.Y', $zeit ) : '';
		$uhr = $zeit ? wp_date( 'H:i', $zeit ) : '';
		if ( 'selbst' === $a['herkunft'] ) {
			/* translators: 1: Datum, 2: Uhrzeit, 3: Anmeldename */
			return sprintf( __( 'Selbst eingetragen am %1$s um %2$s Uhr von %3$s.', 'zoll-agency' ), $tag, $uhr, $a['benutzer'] );
		}
		/* translators: 1: Datum, 2: Uhrzeit, 3: Anmeldename */
		return sprintf( __( 'Übernommen am %1$s um %2$s Uhr von %3$s.', 'zoll-agency' ), $tag, $uhr, $a['benutzer'] );
	}

	// -- Seite -------------------------------------------------------------------------------------------------------

	/**
	 * Die Seite.
	 */
	public static function zeigen(): void {
		if ( ! current_user_can( self::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' ), 403 );
		}
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- nur Filter und Seitenzahl der Anzeige.
		$filter = isset( $_GET['filter'] ) ? sanitize_key( wp_unslash( $_GET['filter'] ) ) : 'ohne';
		$filter = in_array( $filter, self::FILTER, true ) ? $filter : 'ohne';
		$zeilen = self::zeilen( $filter );
		$anzahl = count( $zeilen );
		$seiten = max( 1, (int) ceil( $anzahl / self::JE_SEITE ) );
		$seite  = min( $seiten, max( 1, isset( $_GET['seite'] ) ? absint( $_GET['seite'] ) : 1 ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended
		$teil   = array_slice( $zeilen, ( $seite - 1 ) * self::JE_SEITE, self::JE_SEITE );

		echo '<div class="wrap" id="zoll-agency-warennummern"><h1>' . esc_html__( 'Warennummern für Ihre Produkte', 'zoll-agency' ) . '</h1>';
		$meldung = get_transient( self::MELDUNG . get_current_user_id() );
		if ( is_array( $meldung ) ) {
			delete_transient( self::MELDUNG . get_current_user_id() );
			echo '<div id="zoll-agency-warennummern-meldung" class="notice notice-' . esc_attr( 'ok' === ( $meldung['art'] ?? '' ) ? 'success' : 'warning' ) . ' inline"><p>' . esc_html( (string) ( $meldung['text'] ?? '' ) ) . '</p></div>';
		}
		// Bernd 05.12.2026: ein Satz in Händlersprache, ohne „Beratung“ und „Prüfung des Einzelfalls“
		echo '<p id="zoll-agency-warennummern-hinweis"><strong>' . esc_html__( 'Wir schlagen die Nummer vor; Ihr Produkt kennen nur Sie. Übernehmen Sie nur Nummern, die zu Ihrem Produkt passen.', 'zoll-agency' ) . '</strong>' . wp_kses_post( Zoll_Agency_Info::knopf( 'auskunft' ) ) . '</p>';
		echo '<p>' . esc_html__( 'Gesucht wird mit Name und Beschreibung des Produkts; den Suchtext können Sie je Zeile ändern. Übernommen wird nur in leere Felder. Wer wann welche Nummer übernommen hat, steht danach im Reiter „Zoll“ des Produkts.', 'zoll-agency' ) . '</p>';
		echo '<div id="zoll-agency-warennummern-lauf" aria-live="polite"></div>';
		// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): wie viele Suchen mit KI in diesem Monat noch bleiben
		if ( Zoll_Agency_Einstellungen::werkzeuge_an() ) {
			echo Zoll_Agency_Produkt::ki_zeile( 'zoll-agency-warennummern-ki', 'p' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ki_zeile escaped selbst.
		}
		echo '<ul class="subsubsub" id="zoll-agency-warennummern-filter">';
		$namen = array(
			'ohne'      => __( 'Ohne Warennummer', 'zoll-agency' ),
			'vorschlag' => __( 'Mit Vorschlag, noch nicht übernommen', 'zoll-agency' ),
			'alle'      => __( 'Alle', 'zoll-agency' ),
		);
		$teile = array();
		foreach ( $namen as $f => $name ) {
			$teile[] = '<li><a href="' . esc_url( self::adresse( $f ) ) . '"' . ( $f === $filter ? ' class="current" aria-current="page"' : '' ) . ' id="zoll-agency-warennummern-filter-' . esc_attr( $f ) . '">' . esc_html( $name ) . ( $f === $filter ? ' <span class="count">(' . esc_html( number_format_i18n( $anzahl ) ) . ')</span>' : '' ) . '</a></li>';
		}
		echo wp_kses_post( implode( ' | ', $teile ) ) . '</ul><br class="clear" />';
		if ( ! $anzahl ) {
			$leer = array(
				'ohne'      => __( 'Alle Produkte haben eine Warennummer.', 'zoll-agency' ),
				'vorschlag' => __( 'Kein Vorschlag wartet auf Ihre Wahl.', 'zoll-agency' ),
				'alle'      => __( 'Es gibt noch keine Produkte.', 'zoll-agency' ),
			);
			echo '<p id="zoll-agency-warennummern-leer"><strong>' . esc_html( $leer[ $filter ] ) . '</strong></p></div>';
			return;
		}
		$suche_an = Zoll_Agency_Einstellungen::werkzeuge_an();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" id="zoll-agency-warennummern-formular">';
		wp_nonce_field( self::AKTION, 'zoll_agency_nonce' );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::AKTION ) . '" /><input type="hidden" name="seite" value="' . esc_attr( (string) $seite ) . '" /><input type="hidden" name="filter" value="' . esc_attr( $filter ) . '" />';
		self::knoepfe( $suche_an, 'oben' );
		echo '<table class="wp-list-table widefat fixed striped" id="zoll-agency-warennummern-tabelle"><thead><tr>';
		echo '<td class="manage-column check-column"></td>';
		echo '<th scope="col" style="width:22%">' . esc_html__( 'Produkt', 'zoll-agency' ) . '</th><th scope="col" style="width:28%">' . esc_html__( 'Suchtext', 'zoll-agency' ) . '</th><th scope="col">' . esc_html__( 'Vorschlag', 'zoll-agency' ) . '</th></tr></thead><tbody>';
		foreach ( $teil as $id ) {
			$p = wc_get_product( $id );
			if ( $p instanceof WC_Product ) {
				self::zeile( $p );
			}
		}
		echo '</tbody></table>';
		self::knoepfe( $suche_an, 'unten' );
		echo '</form>';
		if ( $seiten > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages" id="zoll-agency-warennummern-seiten">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'seite', '%#%', self::adresse( $filter ) ),
						'format'  => '',
						'current' => $seite,
						'total'   => $seiten,
					)
				)
			) . '</div></div>';
		}
		echo '</div>';
	}

	/**
	 * Die Knöpfe über und unter der Tabelle; ohne eingeschaltete Suche der Weg zu den Einstellungen statt „Vorschläge
	 * holen“.
	 *
	 * @param bool   $suche_an Warennummernsuche eingeschaltet.
	 * @param string $wo       oben oder unten.
	 */
	private static function knoepfe( bool $suche_an, string $wo ): void {
		echo '<p class="zoll-agency-warennummern-knoepfe">';
		if ( $suche_an ) {
			echo '<button type="button" class="button zoll-agency-warennummern-holen" id="zoll-agency-warennummern-holen-' . esc_attr( $wo ) . '">' . esc_html__( 'Vorschläge holen für diese Seite', 'zoll-agency' ) . '</button> ';
		} elseif ( 'oben' === $wo ) {
			printf(
				'<span class="description" id="zoll-agency-warennummern-suche-aus">%s</span> ',
				wp_kses_post(
					sprintf(
						/* translators: %s: Link zu den Einstellungen */
						__( 'Die kostenlose Warennummernsuche von zoll.agency ist aus. Einschalten unter <a href="%s">WooCommerce › Einstellungen › Zoll.Agency</a>.', 'zoll-agency' ),
						esc_url( Zoll_Agency_Einstellungen::adresse_der_seite() )
					)
				)
			);
		}
		echo '<button type="submit" class="button button-primary" id="zoll-agency-warennummern-uebernehmen-' . esc_attr( $wo ) . '">' . esc_html__( 'Markierte übernehmen', 'zoll-agency' ) . '</button>';
		echo '</p>';
	}

	/**
	 * Eine Zeile der Tabelle.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function zeile( WC_Product $p ): void {
		$id       = $p->get_id();
		$geltend  = Zoll_Agency_Felder::geltend( $p )['warennummer'];
		$v        = '' === $geltend ? self::vorschlag( $p ) : null;
		$darf     = self::darf( $p );
		$suchtext = $v ? (string) $v['suchtext'] : Zoll_Agency_Produkt::suchtext( $p );
		$offen    = '' === $geltend && $darf;
		echo '<tr data-produkt="' . esc_attr( (string) $id ) . '"' . ( $offen && ! $v ? ' data-offen="1"' : '' ) . ' data-suchtext="' . esc_attr( $suchtext ) . '"><th scope="row" class="check-column">';
		if ( $offen ) {
			// nie vorbelegt (Bernd 06.12.2026): das Häkchen setzt der Klick auf eine Nummer (assets/warennummern.js)
			echo '<input type="checkbox" name="ids[]" value="' . esc_attr( (string) $id ) . '" class="zoll-agency-warennummern-haken" aria-label="' . esc_attr( $p->get_name() ) . '"' . ( $v && self::nummern( $v ) ? '' : ' disabled' ) . ' />';
		}
		echo '</th><td><a href="' . esc_url( Zoll_Agency_Bestellung::produkt_link( $p ) ) . '">' . esc_html( $p->get_name() ) . '</a>';
		if ( $p->get_sku() ) {
			echo ' (' . esc_html( $p->get_sku() ) . ')';
		}
		if ( '' !== $geltend ) {
			echo '<br /><span class="description">' . esc_html( self::lesbar( $geltend ) ) . ' ' . esc_html( self::satz( $p ) ) . '</span>';
		}
		echo '</td><td>';
		if ( $offen ) {
			// Bernd 05.12.2026: aufklappbar änderbar; der Text geht mit „Vorschläge holen“ und „Markierte übernehmen“ mit
			echo '<details class="zoll-agency-warennummern-suchtext"><summary>' . esc_html( Zoll_Agency_Produkt::kuerzen( $suchtext, 80 ) ) . '</summary>';
			echo '<label class="screen-reader-text" for="zoll-agency-suchtext-' . esc_attr( (string) $id ) . '">' . esc_html__( 'Suchtext', 'zoll-agency' ) . '</label>';
			echo '<textarea id="zoll-agency-suchtext-' . esc_attr( (string) $id ) . '" name="suchtext[' . esc_attr( (string) $id ) . ']" rows="3" style="width:100%" maxlength="' . esc_attr( (string) Zoll_Agency_Produkt::SUCHTEXT_HOECHSTENS ) . '">' . esc_textarea( $suchtext ) . '</textarea></details>';
		} else {
			echo '<span class="description">' . esc_html( Zoll_Agency_Produkt::kuerzen( $suchtext, 80 ) ) . '</span>';
		}
		echo '</td><td class="zoll-agency-warennummern-vorschlag">';
		if ( $offen ) {
			echo self::vorschlag_html( $id, $v ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- in vorschlag_html escaped.
		} elseif ( '' === $geltend ) {
			echo '<span class="description">' . esc_html__( 'Dieses Produkt dürfen Sie nicht bearbeiten.', 'zoll-agency' ) . '</span>';
		} else {
			echo '<span class="description">' . esc_html__( 'Hat schon eine Warennummer.', 'zoll-agency' ) . '</span>';
		}
		echo '</td></tr>';
	}

	/**
	 * Die Zelle „Vorschlag“: noch nicht gesucht, keine Nummer gefunden, oder je Nummer eine Auswahl (übliche zuerst, je
	 * andere Möglichkeit ihr Satz). Auch die Antwort von ``holen`` (das Skript setzt das HTML in die Zelle).
	 *
	 * @param int        $id Produkt oder Variante.
	 * @param array|null $v  Vorschlag.
	 */
	public static function vorschlag_html( int $id, ?array $v ): string {
		if ( ! $v ) {
			return '<span class="description zoll-agency-warennummern-offen">' . esc_html__( 'noch nicht gesucht', 'zoll-agency' ) . '</span>';
		}
		if ( ! self::nummern( $v ) ) {
			return '<span class="description zoll-agency-warennummern-keine">' . esc_html__( 'Keine passende Nummer gefunden. Beschreiben Sie die Ware im Suchtext genauer (Material, Verwendung) und holen Sie die Vorschläge erneut.', 'zoll-agency' ) . '</span>';
		}
		$name    = 'wahl[' . $id . ']';
		$auswahl = static function ( array $t, string $klasse ) use ( $name ): string {
			$nummer = (string) $t['nummer'];
			return '<label class="' . esc_attr( $klasse ) . '" style="display:block;margin:2px 0;"' . ( '' !== $t['wortlaut'] ? ' title="' . esc_attr( $t['wortlaut'] ) . '"' : '' ) . '><input type="radio" name="' . esc_attr( $name ) . '" value="' . esc_attr( $nummer ) . '" /> <strong>' . esc_html( self::lesbar( $nummer ) ) . '</strong> ' . esc_html( self::gross( '' !== $t['text'] ? $t['text'] : $t['wortlaut'] ) ) . '</label>';
		};
		$html = '<fieldset class="zoll-agency-warennummern-wahl"><legend class="screen-reader-text">' . esc_html__( 'Warennummer wählen', 'zoll-agency' ) . '</legend>';
		foreach ( (array) $v['treffer'] as $t ) {
			$html .= $auswahl( $t, 'zoll-agency-warennummern-ueblich' );
		}
		if ( $v['alternativen'] ) {
			$html .= '<p style="margin:6px 0 2px;"><strong>' . esc_html( $v['treffer'] ? __( 'Andere Möglichkeiten:', 'zoll-agency' ) : __( 'Welche Nummer gilt, hängt von Ihrem Produkt ab:', 'zoll-agency' ) ) . '</strong></p>';
			foreach ( (array) $v['alternativen'] as $a ) {
				$html .= '<p class="zoll-agency-warennummern-falls" style="margin:4px 0 0;">' . esc_html( Zoll_Agency_Produkt::falls_satz( (string) $a['satz'] ) ) . '</p>';
				foreach ( (array) $a['treffer'] as $t ) {
					$html .= $auswahl( $t, 'zoll-agency-warennummern-alternative' );
				}
			}
		}
		if ( (int) $v['jahr'] ) {
			/* translators: %d: Jahr des Zolltarifs */
			$html .= '<span class="description">' . esc_html( sprintf( __( 'Quelle: Zolltarif der EU %d', 'zoll-agency' ), (int) $v['jahr'] ) ) . '</span>';
		}
		return $html . '</fieldset>';
	}

	/**
	 * Nummer in Gruppen wie im Zolltarif („2208 90 56 00 0“).
	 *
	 * @param string $n Ziffern.
	 */
	private static function lesbar( string $n ): string {
		return trim( implode( ' ', array_filter( array( substr( $n, 0, 4 ), substr( $n, 4, 2 ), substr( $n, 6, 2 ), substr( $n, 8, 2 ), substr( $n, 10 ) ), 'strlen' ) ) );
	}

	/**
	 * Großer Anfangsbuchstabe (Kurztexte des Zolltarifs beginnen oft klein, wie in assets/produkt.js).
	 *
	 * @param string $text Text.
	 */
	private static function gross( string $text ): string {
		return (string) preg_replace_callback(
			'/^([\s\x{2013}\x{2014}-]*)(\S)/u',
			static function ( $m ) {
				return $m[1] . mb_strtoupper( $m[2] );
			},
			$text
		);
	}

	/**
	 * Darf der Benutzer das Produkt (bei einer Variante das Elternprodukt) bearbeiten?
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function darf( WC_Product $p ): bool {
		return current_user_can( 'edit_product', $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() );
	}

	// -- Vorschläge holen (AJAX, je Aufruf ein Produkt) -----------------------------------------------------------------

	/**
	 * AJAX: die Suche für ein Produkt über POST /api/v1/werkzeuge/warennummer_suchen, mit dem Registrierungsschlüssel
	 * wie seit KI-Suche nach Stufe (``Zoll_Agency_Api::werkzeug``). Das Ergebnis wird am Produkt gemerkt; zurück geht das
	 * HTML der Zelle „Vorschlag“. Sind die Suchen mit KI des Monats verbraucht (``ki_grenze``), wird nichts gemerkt und
	 * der Lauf hält an („grenze“); das Ergebnis dieser Suche (nur nach Wörtern) bleibt ungenutzt. Ist zoll.agency gerade
	 * zu oft gefragt worden (429), sagt „warten“ wie lange; bei einer Störung hält der Lauf an.
	 */
	public static function holen(): void {
		check_ajax_referer( self::HOLEN, 'nonce' );
		if ( ! current_user_can( self::RECHT ) ) {
			wp_send_json_error( array( 'text' => __( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' ) ), 403 );
		}
		if ( ! Zoll_Agency_Einstellungen::werkzeuge_an() ) {
			wp_send_json_error( array( 'text' => __( 'Die Warennummernsuche ist ausgeschaltet. Einschalten unter WooCommerce › Einstellungen › Zoll.Agency › Warennummernsuche.', 'zoll-agency' ) ), 400 );
		}
		$id = isset( $_POST['produkt'] ) ? absint( $_POST['produkt'] ) : 0;
		$p  = $id ? wc_get_product( $id ) : null;
		if ( ! $p instanceof WC_Product || ! self::darf( $p ) ) {
			wp_send_json_error( array( 'text' => __( 'Dieses Produkt gibt es nicht, oder Sie dürfen es nicht bearbeiten.', 'zoll-agency' ) ), 403 );
		}
		$roh = isset( $_POST['suchtext'] ) ? sanitize_textarea_field( wp_unslash( $_POST['suchtext'] ) ) : '';
		$aus = self::suchen_fuer( $p, $roh );
		if ( isset( $aus['fehler'] ) ) {
			wp_send_json_error( array( 'text' => $aus['fehler'] ), 400 );
		}
		wp_send_json_success( $aus );
	}

	/**
	 * Die Suche für ein Produkt ohne AJAX (auch für test/einheiten.php). Gibt zurück, was das Skript bekommt: html,
	 * suchtext, nummern; oder warten (Sekunden), grenze (``Zoll_Agency_Produkt::ki_grenze``), stoerung (mit
	 * text), fehler.
	 *
	 * @param WC_Product $p        Produkt oder Variante.
	 * @param string     $suchtext Suchtext aus der Zeile (leer: ``suchtext()`` des Produkts).
	 */
	public static function suchen_fuer( WC_Product $p, string $suchtext ): array {
		if ( '' !== Zoll_Agency_Felder::geltend( $p )['warennummer'] ) {
			return array( 'html' => '<span class="description">' . esc_html__( 'Hat schon eine Warennummer.', 'zoll-agency' ) . '</span>' );
		}
		$basis    = Zoll_Agency_Produkt::suchtext( $p );
		$suchtext = Zoll_Agency_Produkt::kuerzen( '' !== trim( $suchtext ) ? $suchtext : $basis, Zoll_Agency_Produkt::SUCHTEXT_HOECHSTENS );
		if ( '' === $suchtext ) {
			return array( 'fehler' => __( 'Bitte beschreiben Sie die Ware im Suchtext, etwa „Kaffeetasse aus Porzellan“.', 'zoll-agency' ) );
		}
		// Plugin 0.1.8 zweiter Staging-Test (Bernd 06.12.2026): Der Aufruf hält einen PHP-Prozess des Shops, solange er
		// wartet; eine Suche braucht bei zoll.agency 2 bis 7 s. Nach 20 s (statt 30) gibt der Shop den Prozess frei, und der
		// Lauf hält mit „nicht geantwortet“ an
		$a = Zoll_Agency_Api::werkzeug( 'warennummer_suchen', array( 'suchtext' => $suchtext ), self::WARTEN );
		// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): wie viele Suchen mit KI noch bleiben, aus dieser Antwort
		$ki = is_array( $a['json'] ) ? Zoll_Agency_Produkt::ki_anzeige( Zoll_Agency_Produkt::ki_merken( $a['json']['ki_suchen'] ?? null, $a['json']['ki_grenze'] ?? null ) ) : null;
		if ( 'grenze' === $a['art'] ) {
			$kopf = $a['kopf'];
			return array( 'warten' => min( 60, max( 1, is_object( $kopf ) || is_array( $kopf ) ? (int) ( $kopf['retry-after'] ?? 0 ) : 0 ) ) );
		}
		if ( '' !== $a['fehler'] || ! is_array( $a['json'] ) || ! isset( $a['json']['ergebnis'] ) || ! is_array( $a['json']['ergebnis'] ) ) {
			return array(
				'stoerung' => true,
				'text'     => $a['fehler'],
			);
		}
		if ( isset( $a['json']['ki_grenze'] ) && is_array( $a['json']['ki_grenze'] ) ) {
			$g = Zoll_Agency_Produkt::ki_grenze( $a['json']['ki_grenze'] );
			if ( $g ) {
				return array(
					'grenze' => $g,
					'ki'     => $ki,
				);
			}
		}
		// Plugin 0.1.8 zweiter Staging-Test (Bernd 06.12.2026, „Anadolu Raki 0,35 l“: „Keine passende Nummer gefunden“): Hat
		// die Suche mit KI bei zoll.agency eben nicht geantwortet, kommt nur das Ergebnis im Wortlaut, und der kennt viele
		// Waren nicht. Nichts merken; das Skript versucht dieselbe Zeile nach kurzer Pause noch einmal und hält sonst an
		if ( ! empty( $a['json']['ki_ausfall'] ) ) {
			return array( 'warten' => self::WARTEN_AUSFALL );
		}
		$v = self::merken( Zoll_Agency_Produkt::ergebnis( $a['json']['ergebnis'] ), $basis, $suchtext );
		$p->update_meta_data( self::VORSCHLAG, $v );
		$p->save_meta_data();
		return array(
			'html'     => self::vorschlag_html( $p->get_id(), $v ),
			'suchtext' => $suchtext,
			'nummern'  => count( self::nummern( $v ) ),
			'ki'       => $ki,
		);
	}

	// -- Markierte übernehmen -------------------------------------------------------------------------------------------

	/**
	 * „Markierte übernehmen“ (admin-post.php, Nonce, Recht je Produkt): je markierter Zeile die gewählte Nummer in das
	 * Feld Warennummer, nur wenn noch keine Warennummer gilt; nur eine der gezeigten Möglichkeiten und nur mit dem
	 * Suchtext, mit dem gesucht wurde. Die Einheit der Nummer merkt das Plugin wie bei der Suche im Reiter „Zoll“. Je
	 * Übernahme der Nachweis (Herkunft „liste“).
	 */
	public static function uebernehmen(): void {
		if ( ! current_user_can( self::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' ), 403 );
		}
		check_admin_referer( self::AKTION, 'zoll_agency_nonce' );
		$seite  = isset( $_POST['seite'] ) ? absint( $_POST['seite'] ) : 1;
		$filter = isset( $_POST['filter'] ) ? sanitize_key( wp_unslash( $_POST['filter'] ) ) : 'ohne';
		$filter = in_array( $filter, self::FILTER, true ) ? $filter : 'ohne';
		$ids    = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_unique( array_map( 'absint', wp_unslash( $_POST['ids'] ) ) ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- je Wert bereinigt (Ziffern, sanitize_textarea_field).
		$wahl  = isset( $_POST['wahl'] ) && is_array( $_POST['wahl'] ) ? wp_unslash( $_POST['wahl'] ) : array();
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- je Wert bereinigt mit sanitize_textarea_field.
		$texte = isset( $_POST['suchtext'] ) && is_array( $_POST['suchtext'] ) ? wp_unslash( $_POST['suchtext'] ) : array();
		$erg   = self::uebernehmen_fuer(
			$ids,
			array_map( static fn( $w ) => Zoll_Agency_Felder::warennummer_bereinigen( (string) $w ), $wahl ),
			array_map( static fn( $t ) => Zoll_Agency_Produkt::kuerzen( sanitize_textarea_field( (string) $t ), Zoll_Agency_Produkt::SUCHTEXT_HOECHSTENS ), $texte )
		);
		set_transient(
			self::MELDUNG . get_current_user_id(),
			array(
				'art'  => $erg['uebernommen'] ? 'ok' : 'hinweis',
				'text' => self::meldung( $erg, count( $ids ) ),
			),
			10 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( add_query_arg( 'seite', $seite, self::adresse( $filter ) ) );
		exit;
	}

	/**
	 * Die Übernahme ohne Formular (auch für test/einheiten.php).
	 *
	 * @param int[]                $ids   Markierte Zeilen.
	 * @param array<int,string>    $wahl  Je Zeile die angeklickte Nummer.
	 * @param array<int,string>    $texte Je Zeile der Suchtext im Formular.
	 * @return array{uebernommen:int,belegt:int,ohne_wahl:int,geaendert:int}
	 */
	public static function uebernehmen_fuer( array $ids, array $wahl, array $texte ): array {
		$erg = array(
			'uebernommen' => 0,
			'belegt'      => 0,
			'ohne_wahl'   => 0,
			'geaendert'   => 0,
		);
		foreach ( $ids as $id ) {
			$p = wc_get_product( (int) $id );
			if ( ! $p instanceof WC_Product || ! self::darf( $p ) ) {
				++$erg['ohne_wahl'];
				continue;
			}
			if ( '' !== Zoll_Agency_Felder::geltend( $p )['warennummer'] ) {
				++$erg['belegt'];
				continue;
			}
			$v      = self::vorschlag( $p );
			$nummer = (string) ( $wahl[ $id ] ?? '' );
			if ( ! $v || ( isset( $texte[ $id ] ) && $texte[ $id ] !== $v['suchtext'] ) ) {
				++$erg['geaendert'];
				continue;
			}
			if ( '' === $nummer || ! in_array( $nummer, self::nummern( $v ), true ) ) {
				++$erg['ohne_wahl'];
				continue;
			}
			$vorher = Zoll_Agency_Felder::eigene( $p );
			$p->update_meta_data( Zoll_Agency_Felder::WARENNUMMER, $nummer );
			// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): auch in den Warencode von WooCommerce (hier leer, sonst
			// gälte schon eine Warennummer)
			Zoll_Agency_Felder::kern_schreiben( $p, $vorher );
			self::festhalten( $p, $nummer, 'liste', (string) $v['suchtext'], self::gezeigt( $v ) );
			$p->delete_meta_data( self::VORSCHLAG );
			$p->save();
			self::einheit_merken( $v, $nummer );
			++$erg['uebernommen'];
		}
		if ( $erg['uebernommen'] ) {
			Zoll_Agency_Getraenke::vergessen();
		}
		return $erg;
	}

	/**
	 * Die Einheit der übernommenen Nummer merken (wie ``Zoll_Agency_Produkt::suchen``), wenn zoll.agency sie genannt hat.
	 *
	 * @param array  $v      Vorschlag.
	 * @param string $nummer Übernommene Nummer.
	 */
	private static function einheit_merken( array $v, string $nummer ): void {
		$alle = (array) $v['treffer'];
		foreach ( (array) $v['alternativen'] as $a ) {
			$alle = array_merge( $alle, (array) $a['treffer'] );
		}
		foreach ( $alle as $t ) {
			if ( (string) $t['nummer'] === $nummer && is_string( $t['einheit'] ?? null ) ) {
				Zoll_Agency_Felder::einheiten_merken(
					array(
						array(
							'warennummer' => substr( $nummer, 0, 8 ),
							'einheit'     => $t['einheit'],
							'gueltig'     => true,
						),
					)
				);
				return;
			}
		}
	}

	/**
	 * Die Meldung nach „Markierte übernehmen“: „N übernommen.“ bzw. „Nichts übernommen.“, „M übersprungen (Feld schon
	 * belegt)“ nur, wenn es solche Zeilen gibt (Plugin 0.1.8 Staging-Befunde, Bernd 06.12.2026: „0 übernommen, 0
	 * übersprungen (Feld schon belegt).“), dann was sonst nicht ging.
	 *
	 * @param array $erg    ``uebernehmen_fuer``.
	 * @param int   $zeilen Markierte Zeilen.
	 */
	public static function meldung( array $erg, int $zeilen ): string {
		if ( ! $zeilen ) {
			return __( 'Keine Zeile markiert, nichts übernommen. Klicken Sie je Produkt die passende Nummer an; dann steht das Häkchen davor.', 'zoll-agency' );
		}
		if ( $erg['uebernommen'] && $erg['belegt'] ) {
			/* translators: 1: Zahl übernommen, 2: Zahl übersprungen */
			$text = sprintf( __( '%1$s übernommen, %2$s übersprungen (Feld schon belegt).', 'zoll-agency' ), number_format_i18n( $erg['uebernommen'] ), number_format_i18n( $erg['belegt'] ) );
		} elseif ( $erg['uebernommen'] ) {
			/* translators: %s: Zahl übernommen */
			$text = sprintf( __( '%s übernommen.', 'zoll-agency' ), number_format_i18n( $erg['uebernommen'] ) );
		} elseif ( $erg['belegt'] ) {
			/* translators: %s: Zahl übersprungen */
			$text = sprintf( __( 'Nichts übernommen, %s übersprungen (Feld schon belegt).', 'zoll-agency' ), number_format_i18n( $erg['belegt'] ) );
		} else {
			$text = __( 'Nichts übernommen.', 'zoll-agency' );
		}
		if ( $erg['ohne_wahl'] ) {
			/* translators: %s: Zahl der Zeilen */
			$text .= ' ' . sprintf( _n( 'Bei %s Zeile war keine der gezeigten Nummern angeklickt; dort ist nichts übernommen.', 'Bei %s Zeilen war keine der gezeigten Nummern angeklickt; dort ist nichts übernommen.', $erg['ohne_wahl'], 'zoll-agency' ), number_format_i18n( $erg['ohne_wahl'] ) );
		}
		if ( $erg['geaendert'] ) {
			/* translators: %s: Zahl der Zeilen */
			$text .= ' ' . sprintf( _n( 'Bei %s Zeile hat sich der Suchtext oder das Produkt geändert; bitte die Vorschläge neu holen.', 'Bei %s Zeilen hat sich der Suchtext oder das Produkt geändert; bitte die Vorschläge neu holen.', $erg['geaendert'], 'zoll-agency' ), number_format_i18n( $erg['geaendert'] ) );
		}
		return $text;
	}
}
