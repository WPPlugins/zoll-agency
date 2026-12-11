<?php
/**
 * WooCommerce › Getränkeangaben (Plugin-Pflege, Bernd 01.12.2026): alle Produkte und Varianten, deren Warennummer Liter oder
 * Liter reinen Alkohols verlangt und bei denen Inhalt, Alkoholgehalt oder Eigenmasse fehlen, mit dem Vorschlag von
 * zoll.agency. Übernehmen für ausgewählte oder alle Zeilen, ohne jedes Produkt zu öffnen; nur in leere Felder.
 *
 * Nur, wenn der Shop zoll.agency nutzt (Suche eingeschaltet oder Schlüssel eingetragen; readme „External services“).
 * Welche Nummer welche Einheit verlangt, sagt zoll.agency (``Zoll_Agency_Felder::einheiten``), nicht ein fester Bereich.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Liste der Getränke mit fehlenden Angaben.
 */
class Zoll_Agency_Getraenke {

	const SEITE    = 'zoll-agency-getraenke';
	const AKTION   = 'zoll_agency_getraenke';
	const LISTE    = 'zoll_agency_getraenke_liste'; // Transient: die Zeilen, gerechnet höchstens alle 10 Minuten
	const MIT      = 'zoll_agency_getraenke_mit'; // Transient: je Zeile, ob es einen Vorschlag gibt (mit Stand)
	const MELDUNG  = 'zoll_agency_getraenke_meldung_';
	const JE_SEITE = 50;
	const RECHT    = 'edit_products';

	/**
	 * Haken setzen.
	 */
	public static function starten(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menue' ), 60 );
		add_action( 'admin_post_' . self::AKTION, array( __CLASS__, 'uebernehmen' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'skript' ) );
		// ein gespeichertes Produkt kann aus der Liste fallen oder hineinkommen
		foreach ( array( 'woocommerce_update_product', 'woocommerce_update_product_variation', 'woocommerce_new_product', 'woocommerce_new_product_variation', 'woocommerce_delete_product', 'woocommerce_trash_product' ) as $haken ) {
			add_action( $haken, array( __CLASS__, 'vergessen' ) );
		}
	}

	/**
	 * Ob die Seite da ist: nur, wenn der Shop zoll.agency nutzt.
	 */
	public static function an(): bool {
		return Zoll_Agency_Einstellungen::werkzeuge_an() || Zoll_Agency_Api::hat_schluessel();
	}

	/**
	 * Adresse der Seite.
	 */
	public static function adresse(): string {
		return admin_url( 'admin.php?page=' . self::SEITE );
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
			__( 'Getränkeangaben für die Ausfuhr', 'zoll-agency' ),
			__( 'Getränkeangaben', 'zoll-agency' ),
			self::RECHT,
			self::SEITE,
			array( __CLASS__, 'zeigen' )
		);
	}

	/**
	 * Skript nur auf dieser Seite: alle Zeilen der Seite wählen.
	 *
	 * @param string $seite Hook der Seite.
	 */
	public static function skript( $seite ): void {
		if ( 'woocommerce_page_' . self::SEITE !== $seite ) {
			return;
		}
		wp_enqueue_script( 'zoll-agency-getraenke', ZOLL_AGENCY_URL . 'assets/getraenke.js', array(), ZOLL_AGENCY_VERSION, true );
	}

	/**
	 * Die gemerkten Zeilen verwerfen.
	 */
	public static function vergessen(): void {
		delete_transient( self::LISTE );
	}

	/**
	 * Welche Zeilen (alle Seiten) einen Vorschlag haben, für die Zahl auf „Alle Vorschläge übernehmen“; je Zeile gemerkt
	 * bis zur nächsten Änderung des Produkts (Plugin 0.1.8 Staging-Befunde, Bernd 06.12.2026: bei 5.000 Produkten dauerte
	 * es sonst nach jedem Speichern Sekunden).
	 *
	 * Höchstens etwa eine Sekunde je Aufruf (Bernd 06.12.2026: Seite unter 2 s bei 5.000 Produkten): Ist nicht alles
	 * geprüft, macht der nächste Aufruf weiter, und bis dahin steht der Knopf ohne Zahl da (``$vollstaendig``).
	 *
	 * @param array $zeilen       ``zeilen()``.
	 * @param bool  $vollstaendig Gesetzt: ob alle Zeilen geprüft sind.
	 * @return array<int,int> ID => Elternprodukt (0 ohne).
	 */
	private static function mit_vorschlag( array $zeilen, ?bool &$vollstaendig = null ): array {
		$einheit = array_column( $zeilen, 'einheit', 'id' );
		$stand   = array();
		$eltern  = array();
		foreach ( $zeilen as $z ) {
			$stand[ $z['id'] ]  = ( $z['stand'] ?? '' ) . '|' . $z['einheit'];
			$eltern[ $z['id'] ] = (int) ( $z['eltern'] ?? 0 );
		}
		$ids = Zoll_Agency_Felder::je_zeile_gemerkt(
			self::MIT,
			$stand,
			static function ( array $produkte ) use ( $einheit ): array {
				$liste = array();
				foreach ( $produkte as $id => $p ) {
					$liste[] = array( $p, $einheit[ $id ] );
				}
				return array_keys( Zoll_Agency_Felder::vorschlaege( $liste ) );
			},
			1.0,
			$vollstaendig
		);
		return array_intersect_key( $eltern, array_flip( $ids ) );
	}

	/**
	 * Alle Produkte (einfach) und Varianten, deren Warennummer Liter oder Liter reinen Alkohols verlangt und bei denen ein
	 * Feld fehlt, nach Name. Gemerkt 10 Minuten bzw. bis ein Produkt gespeichert wird.
	 *
	 * @return array<int,array{id:int,nummer:string,einheit:string,eltern:int,stand:string}>
	 */
	public static function zeilen(): array {
		$gemerkt = get_transient( self::LISTE );
		if ( is_array( $gemerkt ) ) {
			return $gemerkt;
		}
		// Plugin 0.1.8 Staging-Befunde (Bernd 06.12.2026): aus der Datenbank, ohne jedes Produkt zu laden (vorher bei 1.522
		// Zeilen Abbruch an der Speichergrenze von 256 MB)
		$angaben = array();
		foreach ( Zoll_Agency_Felder::katalog() as $id => $w ) {
			$nummer = substr( $w['warennummer'], 0, 8 );
			if ( 8 === strlen( $nummer ) ) {
				$angaben[ $id ] = array( $nummer, $w );
			}
		}
		$einheiten = Zoll_Agency_Felder::einheiten( array_unique( array_column( $angaben, 0 ) ) );
		$zeilen    = array();
		foreach ( $angaben as $id => $a ) {
			$einheit = $einheiten[ $a[0] ] ?? '';
			if ( ! in_array( $einheit, array( Zoll_Agency_Felder::LITER, Zoll_Agency_Felder::LITER_ALKOHOL ), true ) ) {
				continue;
			}
			if ( Zoll_Agency_Felder::getraenk_fehlt( $a[1], $einheit ) || '' === $a[1]['eigenmasse'] ) {
				$zeilen[] = array(
					'id'      => (int) $id,
					'nummer'  => $a[0],
					'einheit' => $einheit,
					'eltern'  => $a[1]['eltern'],
					'stand'   => $a[1]['stand'],
				);
			}
		}
		set_transient( self::LISTE, $zeilen, 10 * MINUTE_IN_SECONDS );
		return $zeilen;
	}

	/**
	 * Was an einem Produkt fehlt (Namen der Felder im Reiter „Zoll“).
	 *
	 * @param WC_Product $p       Produkt oder Variante.
	 * @param string     $einheit Einheit der Warennummer.
	 * @return string[]
	 */
	private static function fehlt( WC_Product $p, string $einheit ): array {
		$w     = Zoll_Agency_Felder::geltend( $p );
		$fehlt = Zoll_Agency_Felder::getraenk_fehlt( $w, $einheit );
		if ( '' === $w['eigenmasse'] ) {
			$fehlt[] = __( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' );
		}
		return $fehlt;
	}

	/**
	 * Die Seite.
	 */
	public static function zeigen(): void {
		if ( ! current_user_can( self::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' ), 403 );
		}
		$zeilen = self::zeilen();
		$anzahl = count( $zeilen );
		$seiten = max( 1, (int) ceil( $anzahl / self::JE_SEITE ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nur die Seitenzahl der Anzeige.
		$seite  = min( $seiten, max( 1, isset( $_GET['seite'] ) ? absint( $_GET['seite'] ) : 1 ) );
		$teil   = array_slice( $zeilen, ( $seite - 1 ) * self::JE_SEITE, self::JE_SEITE );
		$liste  = array();
		foreach ( $teil as $z ) {
			$p = wc_get_product( $z['id'] );
			if ( $p instanceof WC_Product ) {
				$liste[] = array( $p, $z['einheit'], $z['nummer'] );
			}
		}
		// Plugin-Prüfung 0.1.7 (F5, Foto 67: „Alle übernehmen (3 Produkte)“, obwohl nur eine Zeile einen Vorschlag hatte):
		// gezählt werden die Zeilen mit Vorschlag auf allen Seiten (gemerkt je Produkt, ``vorschlaege``)
		$mit      = 0;
		$gezaehlt = true;
		foreach ( self::mit_vorschlag( $zeilen, $gezaehlt ) as $id => $eltern ) {
			$mit += current_user_can( 'edit_product', $eltern ? $eltern : $id ) ? 1 : 0;
		}
		$vorschlaege = Zoll_Agency_Felder::vorschlaege(
			array_map(
				static function ( $l ) {
					return array( $l[0], $l[1] );
				},
				$liste
			)
		);
		$einheit_text = array(
			Zoll_Agency_Felder::LITER         => __( 'Liter', 'zoll-agency' ),
			Zoll_Agency_Felder::LITER_ALKOHOL => __( 'Liter Alkohol (Inhalt × % vol)', 'zoll-agency' ),
		);

		echo '<div class="wrap" id="zoll-agency-getraenke"><h1>' . esc_html__( 'Getränkeangaben für die Ausfuhr', 'zoll-agency' ) . '</h1>';
		$meldung = get_transient( self::MELDUNG . get_current_user_id() );
		if ( is_array( $meldung ) ) {
			delete_transient( self::MELDUNG . get_current_user_id() );
			echo '<div id="zoll-agency-getraenke-meldung" class="notice notice-' . esc_attr( 'ok' === ( $meldung['art'] ?? '' ) ? 'success' : 'warning' ) . ' inline"><p>' . esc_html( (string) ( $meldung['text'] ?? '' ) ) . '</p></div>';
		}
		echo '<p>' . esc_html__( 'Produkte und Varianten, deren Warennummer die Menge in Litern oder in Litern Alkohol verlangt und bei denen Inhalt, Alkoholgehalt oder Gewicht ohne Verpackung fehlen. Aus diesen Angaben rechnet das Plugin die Menge für die Ausfuhranmeldung.', 'zoll-agency' ) . wp_kses_post( Zoll_Agency_Info::knopf( 'alkohol' ) ) . '</p>';
		echo '<p>' . esc_html__( 'Die Vorschläge liest zoll.agency aus Name und Eigenschaften der Produkte. Übernommen wird nur in leere Felder; was schon eingetragen ist, bleibt. Das Gewicht ohne Verpackung ist geschätzt (1 kg je Liter Inhalt) und gilt ohne Flasche: bitte ein Stück wiegen und im Reiter „Zoll“ des Produkts eintragen. Ohne Vorschlag tragen Sie die Werte dort selbst ein.', 'zoll-agency' ) . wp_kses_post( Zoll_Agency_Info::knopf( 'eigenmasse' ) ) . '</p>';
		// Plugin-Meldungen (Bernd 02.12.2026): ohne Antwort von zoll.agency hieß es „Bei keinem Getränk fehlt etwas“
		if ( get_transient( Zoll_Agency_Felder::EINHEITEN . 'fehler' ) ) {
			self::vergessen();
			echo '<div class="notice notice-warning inline" id="zoll-agency-getraenke-fehler"><p>' . esc_html__( 'zoll.agency war eben nicht erreichbar. Deshalb ist nicht geprüft, welche Warennummern Liter verlangen, und die Liste kann unvollständig sein. Bitte laden Sie die Seite in einigen Minuten neu.', 'zoll-agency' ) . '</p></div>';
		}
		if ( ! $anzahl ) {
			echo '<p id="zoll-agency-getraenke-leer"><strong>' . esc_html__( 'Bei keinem Getränk fehlt etwas.', 'zoll-agency' ) . '</strong></p></div>';
			return;
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::AKTION, 'zoll_agency_nonce' );
		echo '<input type="hidden" name="action" value="' . esc_attr( self::AKTION ) . '" /><input type="hidden" name="seite" value="' . esc_attr( (string) $seite ) . '" />';
		self::knoepfe( $mit, 'oben', $gezaehlt );
		echo '<table class="wp-list-table widefat fixed striped" id="zoll-agency-getraenke-tabelle"><thead><tr>';
		echo '<td class="manage-column check-column">' . ( $mit || ! $gezaehlt ? '<input type="checkbox" id="zoll-agency-getraenke-alle" aria-label="' . esc_attr__( 'Alle Zeilen dieser Seite wählen', 'zoll-agency' ) . '" />' : '' ) . '</td>';
		echo '<th scope="col">' . esc_html__( 'Produkt', 'zoll-agency' ) . '</th><th scope="col">' . esc_html__( 'Warennummer', 'zoll-agency' ) . '</th><th scope="col">' . esc_html__( 'Vorschlag', 'zoll-agency' ) . '</th></tr></thead><tbody>';
		foreach ( $liste as $l ) {
			list( $p, $einheit, $nummer ) = $l;
			$vorschlag = $vorschlaege[ $p->get_id() ] ?? array();
			$darf      = self::darf( $p );
			echo '<tr data-produkt="' . esc_attr( (string) $p->get_id() ) . '"><th scope="row" class="check-column">';
			if ( $vorschlag && $darf ) {
				echo '<input type="checkbox" name="ids[]" value="' . esc_attr( (string) $p->get_id() ) . '" aria-label="' . esc_attr( $p->get_name() ) . '" />';
			}
			echo '</th><td><a href="' . esc_url( Zoll_Agency_Bestellung::produkt_link( $p ) ) . '">' . esc_html( $p->get_name() ) . '</a>';
			if ( $p->get_sku() ) {
				echo ' (' . esc_html( $p->get_sku() ) . ')';
			}
			/* translators: %s: fehlende Felder */
			echo '<br /><span class="description">' . esc_html( sprintf( __( 'Fehlt: %s', 'zoll-agency' ), implode( ', ', self::fehlt( $p, $einheit ) ) ) ) . '</span></td>';
			echo '<td>' . esc_html( substr( $nummer, 0, 4 ) . ' ' . substr( $nummer, 4, 2 ) . ' ' . substr( $nummer, 6, 2 ) ) . '<br /><span class="description">' . esc_html( $einheit_text[ $einheit ] ?? $einheit ) . '</span></td><td>';
			if ( $vorschlag ) {
				echo esc_html( Zoll_Agency_Felder::vorschlag_text( $vorschlag ) );
			} else {
				echo '<span class="description">' . esc_html__( 'Kein Vorschlag aus Name und Eigenschaften. Bitte im Reiter „Zoll“ eintragen.', 'zoll-agency' ) . '</span>';
			}
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::knoepfe( $mit, 'unten', $gezaehlt );
		echo '</form>';
		if ( $seiten > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages" id="zoll-agency-getraenke-seiten">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'seite', '%#%', self::adresse() ),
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
	 * Darf der Benutzer das Produkt (bei einer Variante das Elternprodukt) bearbeiten?
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function darf( WC_Product $p ): bool {
		return current_user_can( 'edit_product', $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() );
	}

	/**
	 * Die beiden Knöpfe; ohne Vorschlag keiner (F5). Ist noch nicht jede Zeile geprüft, steht „Alle Vorschläge übernehmen“
	 * ohne Zahl da (Plugin 0.1.8 Staging-Befunde, Bernd 06.12.2026).
	 *
	 * @param int    $mit      Zahl der Zeilen mit Vorschlag (alle Seiten).
	 * @param string $wo       oben oder unten.
	 * @param bool   $gezaehlt Ob jede Zeile geprüft ist.
	 */
	private static function knoepfe( int $mit, string $wo, bool $gezaehlt = true ): void {
		if ( ! $mit && $gezaehlt ) {
			return;
		}
		echo '<p class="zoll-agency-getraenke-knoepfe">';
		echo '<button type="submit" class="button" name="umfang" value="auswahl" id="zoll-agency-getraenke-auswahl-' . esc_attr( $wo ) . '">' . esc_html__( 'Ausgewählte übernehmen', 'zoll-agency' ) . '</button> ';
		/* translators: %d: Zahl der Produkte mit Vorschlag */
		echo '<button type="submit" class="button button-primary" name="umfang" value="alle" id="zoll-agency-getraenke-alle-' . esc_attr( $wo ) . '">' . esc_html( $gezaehlt ? sprintf( _n( 'Alle Vorschläge übernehmen (%d Produkt)', 'Alle Vorschläge übernehmen (%d Produkte)', $mit, 'zoll-agency' ), $mit ) : __( 'Alle Vorschläge übernehmen', 'zoll-agency' ) ) . '</button>';
		echo '</p>';
	}

	/**
	 * „Ausgewählte übernehmen“ bzw. „Alle übernehmen“ (admin-post.php, Nonce, Recht je Produkt): Vorschläge in Stapeln zu
	 * höchstens 100 über POST /produktangaben, nur in leere Felder.
	 */
	public static function uebernehmen(): void {
		if ( ! current_user_can( self::RECHT ) ) {
			wp_die( esc_html__( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' ), 403 );
		}
		check_admin_referer( self::AKTION, 'zoll_agency_nonce' );
		$umfang = isset( $_POST['umfang'] ) ? sanitize_key( wp_unslash( $_POST['umfang'] ) ) : '';
		$seite  = isset( $_POST['seite'] ) ? absint( $_POST['seite'] ) : 1;
		$zeilen = array();
		foreach ( self::zeilen() as $z ) {
			$zeilen[ $z['id'] ] = $z;
		}
		if ( 'alle' !== $umfang ) {
			$gewaehlt = isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ? array_map( 'absint', wp_unslash( $_POST['ids'] ) ) : array();
			$zeilen   = array_intersect_key( $zeilen, array_flip( $gewaehlt ) );
		}
		if ( function_exists( 'wc_set_time_limit' ) ) {
			wc_set_time_limit( 0 );
		}
		$geschrieben = 0;
		$geschaetzt  = 0;
		$ohne        = 0;
		foreach ( array_chunk( $zeilen, 100 ) as $stapel ) {
			$produkte = array();
			foreach ( $stapel as $z ) {
				$p = wc_get_product( $z['id'] );
				if ( $p instanceof WC_Product && self::darf( $p ) ) {
					$produkte[] = array( $p, $z['einheit'] );
				}
			}
			$vorschlaege = Zoll_Agency_Felder::vorschlaege( $produkte );
			foreach ( $produkte as $eintrag ) {
				$gesetzt = isset( $vorschlaege[ $eintrag[0]->get_id() ] ) ? Zoll_Agency_Felder::uebernehmen( $eintrag[0], $vorschlaege[ $eintrag[0]->get_id() ] ) : array();
				if ( $gesetzt ) {
					++$geschrieben;
					$geschaetzt += in_array( 'eigenmasse', $gesetzt, true ) ? 1 : 0;
				} elseif ( 'alle' !== $umfang || isset( $vorschlaege[ $eintrag[0]->get_id() ] ) ) {
					++$ohne; // F5: „Alle Vorschläge“ zählt nur Zeilen mit Vorschlag
				}
			}
			Zoll_Agency_Felder::speicher_freigeben();
		}
		self::vergessen();
		if ( ! $zeilen ) {
			$text = __( 'Keine Zeile gewählt, nichts übernommen. Setzen Sie ein Häkchen vor die Produkte, deren Vorschlag Sie übernehmen wollen, oder klicken Sie „Alle Vorschläge übernehmen“.', 'zoll-agency' );
		} else {
			/* translators: %d: Zahl der Produkte */
			$text = sprintf( _n( 'Übernommen bei %d Produkt.', 'Übernommen bei %d Produkten.', $geschrieben, 'zoll-agency' ), $geschrieben );
			if ( $geschaetzt ) {
				/* translators: %d: Zahl der Produkte */
				$text .= ' ' . sprintf( _n( 'Bei %d Produkt ist das Gewicht ohne Verpackung geschätzt; bitte ein Stück ohne Flasche wiegen und im Reiter „Zoll“ eintragen.', 'Bei %d Produkten ist das Gewicht ohne Verpackung geschätzt; bitte ein Stück ohne Flasche wiegen und im Reiter „Zoll“ eintragen.', $geschaetzt, 'zoll-agency' ), $geschaetzt );
			}
			if ( $ohne ) {
				/* translators: %d: Zahl der Produkte */
				$text .= ' ' . sprintf( _n( 'Ohne Vorschlag: %d Produkt; bitte im Reiter „Zoll“ eintragen.', 'Ohne Vorschlag: %d Produkte; bitte im Reiter „Zoll“ eintragen.', $ohne, 'zoll-agency' ), $ohne );
			}
		}
		set_transient(
			self::MELDUNG . get_current_user_id(),
			array(
				'art'  => $geschrieben ? 'ok' : 'hinweis',
				'text' => $text,
			),
			10 * MINUTE_IN_SECONDS
		);
		wp_safe_redirect( add_query_arg( 'seite', $seite, self::adresse() ) );
		exit;
	}
}
