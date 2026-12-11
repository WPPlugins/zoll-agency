<?php
/**
 * Reiter „Zoll“ am Produkt: Warennummer, Ursprungsland, Eigenmasse, bei Getränken Inhalt und Alkoholgehalt (auch an
 * Varianten) und die kostenlose Warennummernsuche von zoll.agency mit Übernahme ins Feld.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

/**
 * Felder und Suche am Produkt.
 */
class Zoll_Agency_Produkt {

	const SUCHE   = 'zoll_agency_warennummer_suchen';
	const ANGABEN = 'zoll_agency_produktangaben';
	// Plugin 0.1.8 Zoll-Angaben einzeln speichern (Bernd 06.12.2026)
	const SPEICHERN = 'zoll_agency_zoll_speichern';
	// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): eigene Werte in die Zollfelder von WooCommerce, mit einem Klick
	const KERN = 'zoll_agency_kern_uebernehmen';
	// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): wie viele Suchen mit KI noch bleiben
	const KI_STAND = 'zoll_agency_ki_suchen';
	const KI_MERK  = 'zoll_agency_ki_suchen';
	// Plugin 0.1.8 (Bernd 02.12.2026): so viele Zeichen nimmt die Suche über die Schnittstelle (die Website 120)
	const SUCHTEXT_HOECHSTENS = 300;

	/**
	 * Haken setzen.
	 */
	public static function starten(): void {
		add_filter( 'woocommerce_product_data_tabs', array( __CLASS__, 'reiter' ) );
		add_action( 'woocommerce_product_data_panels', array( __CLASS__, 'feld_bereich' ) );
		add_action( 'woocommerce_admin_process_product_object', array( __CLASS__, 'speichern' ) );
		add_action( 'woocommerce_product_after_variable_attributes', array( __CLASS__, 'variante_felder' ), 10, 3 );
		add_action( 'woocommerce_save_product_variation', array( __CLASS__, 'variante_speichern' ), 10, 2 );
		add_action( 'wp_ajax_' . self::SUCHE, array( __CLASS__, 'suchen' ) );
		add_action( 'wp_ajax_' . self::ANGABEN, array( __CLASS__, 'angaben' ) );
		add_action( 'wp_ajax_' . self::SPEICHERN, array( __CLASS__, 'einzeln_speichern' ) );
		add_action( 'wp_ajax_' . self::KERN, array( __CLASS__, 'kern_uebernehmen' ) );
		add_action( 'wp_ajax_' . self::KI_STAND, array( __CLASS__, 'ki_stand_holen' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'skript' ) );
	}

	/**
	 * Reiter „Zoll“.
	 *
	 * @param array $reiter Reiter.
	 */
	public static function reiter( $reiter ) {
		$reiter['zoll_agency'] = array(
			'label'    => __( 'Zoll', 'zoll-agency' ),
			'target'   => 'zoll_agency_produkt',
			'class'    => array(),
			'priority' => 75,
		);
		return $reiter;
	}

	/**
	 * Ländernamen für die Auswahl.
	 */
	private static function laender( string $fremd = '', string $quelle = '' ): array {
		$alle = WC()->countries->get_countries();
		// Plugin-QA: steht der Ursprung schon in WooCommerce oder Germanized, sagt das die leere Wahl („— wählen —“ sah
		// aus, als fehle er)
		$leer = '' !== $fremd
			/* translators: 1: Land, 2: Quelle (WooCommerce, Germanized) */
			? sprintf( __( '— leer: %1$s aus %2$s —', 'zoll-agency' ), $alle[ $fremd ] ?? $fremd, $quelle )
			: __( '— wählen —', 'zoll-agency' );
		return array( '' => $leer ) + $alle;
	}

	/**
	 * Hinweis, was ein fremdes Feld sagt (WooCommerce, Germanized), wenn unser Feld leer ist.
	 *
	 * @param string $wert   Wert.
	 * @param string $quelle Quelle.
	 */
	private static function fremd_hinweis( string $wert, string $quelle ): string {
		if ( '' === $wert ) {
			return '';
		}
		/* translators: 1: Wert, 2: Quelle (WooCommerce, Germanized) */
		return sprintf( __( 'Leer lassen übernimmt %1$s aus %2$s.', 'zoll-agency' ), $wert, $quelle );
	}

	/**
	 * Der Bereich im Reiter.
	 */
	public static function feld_bereich(): void {
		global $product_object;
		if ( ! $product_object instanceof WC_Product ) {
			return;
		}
		$werte = Zoll_Agency_Felder::eigene( $product_object );
		$fremd = Zoll_Agency_Felder::fremde( $product_object );
		?>
		<div id="zoll_agency_produkt" class="panel woocommerce_options_panel hidden">
			<div class="options_group">
				<?php
				woocommerce_wp_text_input(
					array(
						'id'                => Zoll_Agency_Felder::WARENNUMMER,
						'name'              => 'zoll_agency[warennummer]',
						'value'             => $werte['warennummer'],
						// Sprache der Oberfläche (Bernd 02.12.2026): Fachbegriffe nur im Info-Knopf „i“ neben dem Feld
						'label'             => __( 'Warennummer', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'warennummer' ),
						'placeholder'       => $fremd['warennummer'],
						// Plugin-QA (Bernd 01.12.2026): woher der graue Wert kommt, sichtbar unter dem Feld, nicht nur im Tooltip.
						// Sprache der Oberfläche: immer sichtbar; die Hilfe zum Zollbegriff ist der Knopf „i“, kein zweites „?“
						'desc_tip'          => false,
						// Plugin-Staging (Bernd 01.12.2026): kein Satz über Stellen; Fachbegriff kurz erklärt (M7), unser Werkzeug genannt
						// Warennummern mit Bestätigung (Bernd 05.12.2026): wer die Nummer wann übernommen bzw. eingetragen hat
						'description'       => __( 'Aus dem Zolltarif der EU. Finden mit „Warennummer suchen“ unten.', 'zoll-agency' ) . ' ' . self::fremd_hinweis( $fremd['warennummer'], $fremd['quelle_warennummer'] ) . self::nachweis_satz( $product_object ),
						'custom_attributes' => array(
							'inputmode' => 'numeric',
							'maxlength' => '16',
						),
					)
				);
				woocommerce_wp_select(
					array(
						'id'          => Zoll_Agency_Felder::URSPRUNG,
						'name'        => 'zoll_agency[ursprung]',
						'value'       => $werte['ursprung'],
						'label'       => __( 'Ursprungsland', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'ursprung' ),
						'options'     => self::laender( $fremd['ursprung'], $fremd['quelle_ursprung'] ),
						'desc_tip'    => false, // sichtbar wie bei der Warennummer; der Knopf „i“ erklärt den Zollbegriff
						'description' => __( 'Wo die Ware hergestellt oder zuletzt wesentlich bearbeitet wurde. Nicht automatisch das Land des Shops.', 'zoll-agency' ) . ' ' . self::fremd_hinweis( '' !== $fremd['ursprung'] ? ( WC()->countries->get_countries()[ $fremd['ursprung'] ] ?? $fremd['ursprung'] ) : '', $fremd['quelle_ursprung'] ),
					)
				);
				woocommerce_wp_text_input(
					array(
						'id'          => Zoll_Agency_Felder::EIGENMASSE,
						'name'        => 'zoll_agency[eigenmasse]',
						'value'       => wc_format_localized_decimal( $werte['eigenmasse'] ), // Bernd 02.12.2026: Anzeige im Dezimalzeichen des Shops
						'label'       => __( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'eigenmasse' ),
						// Plugin-Prüfung 0.1.7 (F9): kein Dezimalfeld von WooCommerce; dessen Skript löscht in einem Shop mit Punkt
						// das Komma („0,75“ wird „075“). Das Plugin liest Komma und Punkt (Zoll_Agency_Felder::zahl_lesen)
						'custom_attributes' => array( 'inputmode' => 'decimal' ),
						// Plugin-Box (Bernd 01.12.2026): sichtbar unter dem Feld, nicht nur im Tooltip
						'desc_tip'    => false,
						'description' => __( 'Ohne Flasche, Dose, Schachtel oder Karton. Das Gewicht im Reiter Versand gilt als Gewicht mit Verpackung.', 'zoll-agency' ) . self::geschaetzt_hinweis( $product_object ),
					)
				);
				self::geschaetzt_feld( 'zoll_agency[eigenmasse_geschaetzt]', $product_object );
				// Warennummern mit Bestätigung (Bernd 05.12.2026): „Übernehmen“ setzt hier die Nummer; beim Speichern gilt sie
				// als übernommen, wenn sie noch im Feld steht (Nachweis, Zoll_Agency_Warennummern::nach_speichern)
				echo '<input type="hidden" name="zoll_agency[uebernommen]" id="zoll-agency-uebernommen" value="" />';
				?>
			</div>
			<?php self::getraenk_felder( $product_object, $werte ); ?>
			<div class="options_group" id="zoll-agency-speichern">
				<?php self::speichern_feld( $product_object, 'zoll_agency', 'form-field' ); ?>
			</div>
			<div class="options_group" id="zoll-agency-suche">
				<p class="form-field">
					<label for="zoll-agency-suchtext"><?php esc_html_e( 'Warennummer suchen', 'zoll-agency' ); ?></label>
					<?php if ( Zoll_Agency_Einstellungen::werkzeuge_an() ) : ?>
						<?php // Plugin 0.1.8 (Bernd 02.12.2026): Name, Kurzbeschreibung, Alkoholgehalt und Inhalt; der Händler sieht den Text und kann ihn ändern. ?>
						<textarea id="zoll-agency-suchtext" class="short" rows="4" style="height:auto;" maxlength="<?php echo esc_attr( (string) self::SUCHTEXT_HOECHSTENS ); ?>"><?php echo esc_textarea( self::suchtext( $product_object ) ); ?></textarea>
						<button type="button" class="button" id="zoll-agency-suchen"><?php esc_html_e( 'Suchen', 'zoll-agency' ); ?></button>
						<?php echo self::ki_zeile( 'zoll-agency-ki', 'span' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- ki_zeile escaped selbst. ?>
						<span class="description" style="display:block;clear:both;"><?php esc_html_e( 'Kostenlos über zoll.agency. Beschreiben Sie die Ware so, wie sie ist (Material, Verwendung).', 'zoll-agency' ); ?></span>
					<?php else : ?>
						<span class="description" id="zoll-agency-suche-aus">
						<?php
						printf(
							/* translators: %s: Link zu den Einstellungen */
							wp_kses_post( __( 'Die kostenlose Warennummernsuche von zoll.agency ist aus. Einschalten unter <a href="%s">WooCommerce › Einstellungen › Zoll.Agency</a>.', 'zoll-agency' ) ),
							esc_url( Zoll_Agency_Einstellungen::adresse_der_seite() )
						);
						?>
						</span>
					<?php endif; ?>
				</p>
				<div id="zoll-agency-treffer" aria-live="polite" style="padding:0 12px 12px 162px;"></div>
			</div>
		</div>
		<?php
	}

	/**
	 * Der Suchtext für die Warennummernsuche (Plugin 0.1.8, Bernd 02.12.2026: „Winzer Krems Edition Chremisa Grüner
	 * Veltliner Niederösterreich“ allein ergab Madeira): Name, Angaben, dann die Beschreibung für den Zoll (Feld
	 * „Zollbeschreibung“ von WooCommerce), sonst die Kurzbeschreibung ohne HTML (nie die lange Beschreibung). Höchstens 300
	 * Zeichen: gekürzt wird die Beschreibung an einer Wortgrenze, Name und Angaben bleiben. Im Suchtext statt als eigene
	 * Felder: Der Händler sieht im Suchfeld, womit gesucht wird, und kann es ändern; dieselbe Suche merkt sich zoll.agency
	 * mit demselben Text.
	 *
	 * Die Angaben (Suche 0.1.8, Bernd 03.12.2026; Plugin 0.1.8 Staging-Befunde, Bernd 06.12.2026), in dieser Reihenfolge:
	 * Alkoholgehalt und Inhalt als „40 % vol 0,7 l“ (``getraenk_angaben``: unsere Felder, sonst was Name, Eigenschaften
	 * und Felder anderer Plugins sagen; auf dem Staging fehlte der Inhalt, und die Suche wählte „mehr als 2 l“), das
	 * Gewicht ohne Verpackung (unser Feld, nur gewogen, nicht aus dem Inhalt geschätzt) und das Ursprungsland als
	 * „Ursprung: Österreich“. Gewicht mit Verpackung und Maße stehen nicht mehr darin: Für die Warennummer nützen sie
	 * nichts und kosten Zeichen der Beschreibung. Was der Name schon sagt, steht nicht noch einmal da.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	public static function suchtext( WC_Product $p ): string {
		$name   = self::flach( $p->get_name() );
		$eltern = $p instanceof WC_Product_Variation ? wc_get_product( $p->get_parent_id() ) : null;
		$zoll   = self::zollbeschreibung( $p );
		if ( '' === $zoll && $eltern ) {
			$zoll = self::zollbeschreibung( $eltern );
		}
		$kurz = '' !== $zoll ? $zoll : ( $eltern ? $eltern->get_short_description() : $p->get_short_description() );
		$kurz = self::flach( (string) apply_filters( 'zoll_agency_suchtext_beschreibung', strip_shortcodes( (string) $kurz ), $p ) );
		if ( '' !== $kurz && false !== mb_stripos( $name, $kurz ) ) {
			$kurz = '';
		}
		$werte    = Zoll_Agency_Felder::geltend( $p );
		$getraenk = self::getraenk_angaben( $p, $werte );
		$angaben  = array();
		if ( null !== $getraenk['alkohol'] ) {
			$angaben[] = str_replace( '.', ',', (string) $getraenk['alkohol'] ) . ' % vol';
		}
		if ( null !== $getraenk['inhalt'] ) {
			$angaben[] = str_replace( '.', ',', (string) $getraenk['inhalt'] ) . ' l';
		}
		if ( is_numeric( $werte['eigenmasse'] ) && (float) $werte['eigenmasse'] > 0 && ! Zoll_Agency_Felder::geschaetzt( $p ) ) {
			$angaben[] = 'Gewicht ohne Verpackung ' . self::zahl( (float) $werte['eigenmasse'] ) . ' kg';
		}
		if ( '' !== $werte['ursprung'] ) {
			$laender   = WC()->countries ? WC()->countries->get_countries() : array();
			$angaben[] = 'Ursprung: ' . self::flach( (string) ( $laender[ $werte['ursprung'] ] ?? $werte['ursprung'] ) );
		} else {
			// Plugin 0.1.8 zweiter Staging-Test (Bernd 06.12.2026, türkische Weine ohne Ursprungsland): was Eigenschaften
			// und Felder anderer Plugins als Land, Herkunft oder Region nennen (``herkunft_angabe``); zoll.agency liest
			// daraus den Ursprung, ohne ihn gilt keine Annahme
			$herkunft = self::herkunft_angabe( $p );
			if ( '' !== $herkunft ) {
				$angaben[] = 'Herkunft: ' . $herkunft;
			}
		}
		// Vierter Staging-Test (06.12.2026): Weißwein „7Bilgeler Anaxagoras“ bekam 2204 21 98 (übrige Weine), weil die
		// Farbe nur in der Eigenschaft „Produktart: Weisswein“ stand. Art, Farbe und Rebsorte gehören deshalb in den Suchtext.
		foreach ( self::art_angaben( $p ) as $art ) {
			$angaben[] = $art;
		}
		$angaben = implode(
			' ',
			array_filter(
				$angaben,
				static function ( $a ) use ( $name ) {
					return false === mb_stripos( $name, $a );
				}
			)
		);
		$vorn  = trim( $name . ' ' . $angaben );
		$rest  = self::SUCHTEXT_HOECHSTENS - mb_strlen( $vorn ) - 1;
		$teile = array( $vorn, $rest > 0 ? self::kuerzen( $kurz, $rest ) : '' );
		return self::kuerzen( implode( ' ', array_filter( $teile, 'strlen' ) ), self::SUCHTEXT_HOECHSTENS );
	}

	/**
	 * Alkoholgehalt (% vol) und Inhalt (Liter je Stück) für den Suchtext: unsere Felder (auch vom Elternprodukt geerbt),
	 * sonst, was das Plugin auch im Reiter „Zoll“ als Vorschlag zeigt: Name, Eigenschaften und gängige Felder anderer
	 * Plugins (``produkt_text``), gelesen nach derselben Regel wie zoll.agency (``getraenk.vorschlag``: „0,7 l“, „70cl“,
	 * „500 ml“, „40 % vol“, „Alkoholgehalt: 37,5 %“). Zwei verschiedene Angaben (etwa „0,5 l | 0,7 l“ am Produkt mit
	 * Varianten) ergeben keine (Plugin 0.1.8 Staging-Befunde, Bernd 06.12.2026).
	 *
	 * @param WC_Product $p     Produkt oder Variante.
	 * @param array|null $werte ``Zoll_Agency_Felder::geltend`` (sonst hier gelesen).
	 * @return array{alkohol:?float,inhalt:?float}
	 */
	public static function getraenk_angaben( WC_Product $p, ?array $werte = null ): array {
		$werte = $werte ?? Zoll_Agency_Felder::geltend( $p );
		$aus   = array(
			'alkohol' => is_numeric( $werte['alkohol'] ) ? (float) $werte['alkohol'] : null,
			'inhalt'  => is_numeric( $werte['inhalt'] ) && (float) $werte['inhalt'] > 0 ? (float) $werte['inhalt'] : null,
		);
		if ( null !== $aus['alkohol'] && null !== $aus['inhalt'] ) {
			return $aus;
		}
		$text = self::produkt_text( $p );
		if ( null === $aus['alkohol'] ) {
			$gefunden = array();
			foreach ( array( self::ALKOHOL_NACH, self::ALKOHOL_VOR ) as $muster ) {
				preg_match_all( $muster, $text, $m );
				foreach ( $m[1] as $zahl ) {
					$wert = (float) str_replace( ',', '.', $zahl );
					if ( $wert >= 0 && $wert <= 100 ) {
						$gefunden[ (string) $wert ] = $wert;
					}
				}
			}
			$aus['alkohol'] = 1 === count( $gefunden ) ? reset( $gefunden ) : null;
		}
		if ( null === $aus['inhalt'] ) {
			$liter = static function ( string $zahl, string $einheit ): float {
				$faktor = array(
					'cl' => 0.01,
					'ml' => 0.001,
				)[ strtolower( $einheit ) ] ?? 1;
				return round( (float) str_replace( ',', '.', $zahl ) * $faktor, 4 );
			};
			// Plugin 0.1.8 zweiter Staging-Test (Bernd 06.12.2026): bei „3 x 0,2l“ gilt der Inhalt je Flasche, die Summe
			// („0,6 l“) ist keine zweite Angabe (wie ``getraenk.inhalt_je_stueck`` bei zoll.agency)
			$gefunden = array();
			$summen   = array();
			preg_match_all( self::MEHRSTUECK, $text, $m, PREG_SET_ORDER );
			foreach ( $m as $t ) {
				$wert = $liter( $t[2], $t[3] );
				if ( $wert > 0 ) {
					$gefunden[ (string) $wert ]                         = $wert;
					$summen[ (string) round( $wert * (int) $t[1], 4 ) ] = true;
				}
			}
			preg_match_all( self::FUELLMENGE, $text, $m, PREG_SET_ORDER );
			foreach ( $m as $t ) {
				$wert = $liter( $t[1], $t[2] );
				if ( $wert > 0 && ! isset( $summen[ (string) $wert ] ) ) {
					$gefunden[ (string) $wert ] = $wert;
				}
			}
			$aus['inhalt'] = 1 === count( $gefunden ) ? reset( $gefunden ) : null;
		}
		return $aus;
	}

	/**
	 * Land, Herkunft oder Region des Produkts aus Eigenschaften (Attribute „Land“, „Herkunft“, „Herkunftsland“,
	 * „Ursprung“, „Region“, „Anbaugebiet“, „Country“, „Origin“ …) und gängigen Feldern anderer Plugins
	 * (``HERKUNFT_METAS``, erweiterbar mit dem Filter `zoll_agency_herkunft_metas`), wie der Text dort steht („Türkei“,
	 * „Anatolien“, „Baden-Württemberg“). Nach derselben Regel wie Inhalt und Alkoholgehalt (``getraenk_angaben``): zwei
	 * verschiedene Angaben ergeben keine (Plugin 0.1.8 zweiter Staging-Test, Bernd 06.12.2026). Nur für den Suchtext, nie
	 * für das Feld Ursprungsland: Herkunft und Ursprung im Sinne des Zolls sind nicht immer dasselbe.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	public static function herkunft_angabe( WC_Product $p ): string {
		// Zwei Stufen (Befund Staging 06.12.2026: „Land: Türkei“ und „Region: Ägäis“ galten als Widerspruch, 448 von 493
		// Weinen ohne Herkunft): Land vor Region. Ein Widerspruch ist nur ein zweiter Wert auf derselben Stufe.
		$gefunden = array( 0 => array(), 1 => array() );
		preg_match_all( self::HERKUNFT_EIGENSCHAFT, self::produkt_text( $p ), $m, PREG_SET_ORDER );
		foreach ( $m as $treffer ) {
			$stufe = self::herkunft_stufe( $treffer[1] );
			foreach ( explode( '|', $treffer[2] ) as $teil ) {
				$gefunden[ $stufe ][] = $teil;
			}
		}
		$eltern = $p instanceof WC_Product_Variation ? wc_get_product( $p->get_parent_id() ) : null;
		foreach ( (array) apply_filters( 'zoll_agency_herkunft_metas', self::HERKUNFT_METAS ) as $schluessel ) {
			foreach ( array_filter( array( $p, $eltern ) ) as $quelle ) {
				$wert = $quelle->get_meta( (string) $schluessel );
				if ( is_scalar( $wert ) && '' !== trim( (string) $wert ) ) {
					$gefunden[ self::herkunft_stufe( (string) $schluessel ) ][] = (string) $wert;
					break;
				}
			}
		}
		$je_stufe = array();
		foreach ( $gefunden as $stufe => $liste ) {
			$werte = array();
			foreach ( $liste as $wert ) {
				$wert = self::kuerzen( self::flach( $wert ), 60 );
				if ( '' !== $wert && ! is_numeric( $wert ) ) {
					$werte[ mb_strtolower( $wert ) ] = $werte[ mb_strtolower( $wert ) ] ?? $wert; // die erste Schreibweise gilt
				}
			}
			$je_stufe[ $stufe ] = $werte;
		}
		$land   = $je_stufe[0];
		$region = $je_stufe[1];
		if ( count( $land ) > 1 ) {
			return '';
		}
		if ( 1 === count( $land ) ) {
			$l = (string) reset( $land );
			if ( 1 === count( $region ) && ! isset( $land[ mb_strtolower( (string) reset( $region ) ) ] ) ) {
				return $l . ', ' . (string) reset( $region );
			}
			return $l;
		}
		return 1 === count( $region ) ? (string) reset( $region ) : '';
	}

	/**
	 * Art, Farbe und Rebsorte aus den Eigenschaften („Produktart: Weisswein“, „Rebsorte: Chardonnay“), je Eigenschaft
	 * höchstens 60 Zeichen; was der Name schon sagt, fällt im Suchtext weg.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 * @return string[]
	 */
	public static function art_angaben( WC_Product $p ): array {
		preg_match_all( self::ART_EIGENSCHAFT, self::produkt_text( $p ), $m, PREG_SET_ORDER );
		$angaben = array();
		foreach ( $m as $treffer ) {
			$wert = self::kuerzen( self::flach( (string) preg_replace( '/\s*\|\s*/u', ', ', $treffer[2] ) ), 60 );
			if ( '' !== $wert && ! is_numeric( $wert ) ) {
				$angaben[ mb_strtolower( $treffer[1] ) ] = self::flach( $treffer[1] ) . ': ' . $wert;
			}
		}
		return array_values( $angaben );
	}

	/**
	 * Eigenschaften mit Art, Farbe oder Rebsorte in ``produkt_text``, je Zeile.
	 */
	const ART_EIGENSCHAFT = '/^(produktart|weinart|weintyp|weinfarbe|farbe des weins|rebsorte|rebsorten|traubensorte|spirituosenart|sorte)\s*:\s*(.+)$/imu';

	/**
	 * Stufe einer Herkunftsangabe nach dem Namen der Eigenschaft oder des Felds: 0 Land (Land, Herkunft, Ursprung, Country,
	 * Origin), 1 Gegend (Region, Anbaugebiet, Weinregion).
	 *
	 * @param string $name Name der Eigenschaft oder des Metafelds.
	 */
	private static function herkunft_stufe( string $name ): int {
		return preg_match( '/region|anbau|weinbau/iu', $name ) ? 1 : 0;
	}

	/**
	 * Eigenschaften mit Herkunft in ``produkt_text`` („Herkunft: Anatolien“), je Zeile.
	 */
	const HERKUNFT_EIGENSCHAFT = '/^(land|herkunft|herkunftsland|ursprung|ursprungsland|region|anbaugebiet|weinregion|weinbaugebiet|anbauregion|country|country of origin|origin|region of origin)\s*:\s*(.+)$/imu';

	/**
	 * Gängige Felder anderer Plugins und Themes mit der Herkunft als Text; nicht „region“ und „origin“ allein (oft Versand-
	 * oder Importdaten).
	 */
	const HERKUNFT_METAS = array( '_herkunft', 'herkunft', '_herkunftsland', 'herkunftsland', '_country_of_origin', 'country_of_origin', '_anbaugebiet', 'anbaugebiet', '_weinregion' );

	/**
	 * Alkoholgehalt nach der Zahl („40 % vol“, „40%vol.“, „40 vol.-%“, „40 % alc.“) und davor („Alkoholgehalt: 40 %“,
	 * „alc. 40%“, nicht „vol 0,7 l“), Füllmenge („0,7 l“, „70cl“, „500 ml“, „5-Liter“, „5-l“) und Mehrstückpackung
	 * („3 x 0,2l“, „12 x 0,05 l“): wie ``getraenk._NACH``, ``_VOR``, ``FUELL`` und ``MEHRSTUECK`` bei zoll.agency.
	 */
	const ALKOHOL_NACH = '/(?<![\d,.])(\d{1,2}(?:[.,]\d{1,2})?|100)\s*(?:%\s*(?:vol|alc|alk)\b|vol\.?\s*-?\s*%)/iu';
	const ALKOHOL_VOR  = '/\b(?:alkoholgehalt|alkohol|alcohol|alc|alk|vol)\b\.?\s*[:=]?\s*(\d{1,2}(?:[.,]\d{1,2})?|100)\s*%?(?![\d,.])(?!\s*(?:cl|ml|l|lt|ltr|liter|litre|litres|liters)\b)/iu';
	const FUELLMENGE   = '/(?<![\d,.])(\d+(?:[.,]\d+)?)\s*-?\s*(cl|ml|l|lt|ltr|liter|litre|litres|liters)(?![\p{L}])/iu';
	const MEHRSTUECK   = '/(?<![\d,.])(\d{1,3})\s*[x×*]\s*(\d+(?:[.,]\d+)?)\s*-?\s*(cl|ml|l|lt|ltr|liter|litre|litres|liters)(?![\p{L}])/iu';

	/**
	 * Eine Zahl für den Suchtext: höchstens drei Nachkommastellen, Komma („0,25“, „1,7“, „20“).
	 *
	 * @param float $x Zahl.
	 */
	private static function zahl( float $x ): string {
		return rtrim( rtrim( number_format( $x, 3, ',', '' ), '0' ), ',' );
	}

	/**
	 * Die Beschreibung für den Zoll aus dem Feld „Zollbeschreibung“ von WooCommerce (ab 11, sonst das Meta-Feld dahinter).
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function zollbeschreibung( WC_Product $p ): string {
		$wert = method_exists( $p, 'get_customs_description' ) ? $p->get_customs_description( 'edit' ) : $p->get_meta( '_customs_description' );
		return self::flach( (string) $wert );
	}

	/**
	 * Text ohne HTML, Entitäten und doppelten Leerraum.
	 *
	 * @param string $text Text.
	 */
	private static function flach( string $text ): string {
		// Plugin 0.1.8 Staging-Befunde (Bernd 06.12.2026: „ZitrusAus sonnenverwöhnten“, „LongdrinkgläserCharakter“): Ende
		// eines Absatzes oder Blocks und Zeilenumbrüche werden zu Leerzeichen, bevor die Tags fallen
		$text = (string) preg_replace( '#<br\s*/?>|</(?:p|div|li|ul|ol|dl|dt|dd|h[1-6]|blockquote|pre|table|tr|td|th|section|article|header|footer|figure|figcaption)\s*>|<(?:li|p|div|tr|td|th)(?:\s[^>]*)?>#i', ' ', $text );
		$text = html_entity_decode( wp_strip_all_tags( $text ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
	}

	/**
	 * Auf höchstens $hoechstens Zeichen an der letzten Wortgrenze davor (ohne Satzzeichen am Ende); ein einziges zu langes
	 * Wort hart. Wie warennummernsuche.gekuerzt bei zoll.agency.
	 *
	 * @param string $text       Text.
	 * @param int    $hoechstens Zeichen.
	 */
	public static function kuerzen( string $text, int $hoechstens ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text ) <= $hoechstens ) {
			return $text;
		}
		$vorn = mb_substr( $text, 0, $hoechstens + 1 );
		$ende = mb_strrpos( $vorn, ' ' );
		$kurz = false !== $ende ? (string) preg_replace( '/[\s,;:\x{2013}-]+$/u', '', mb_substr( $vorn, 0, $ende ) ) : '';
		return '' !== $kurz ? $kurz : mb_substr( $text, 0, $hoechstens );
	}

	/**
	 * Satz am Feld Eigenmasse, solange sie die aus dem Inhalt geschätzte ist (Plugin-Pflege, Bernd 01.12.2026).
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function geschaetzt_hinweis( WC_Product $p ): string {
		return Zoll_Agency_Felder::geschaetzt( $p ) ? ' ' . __( 'Geschätzt aus dem Inhalt (1 kg je Liter), nicht gewogen. Bitte ein Stück ohne Flasche wiegen und den Wert eintragen.', 'zoll-agency' ) : '';
	}

	/**
	 * Verstecktes Feld mit der geschätzten Eigenmasse; das Skript setzt es, wenn es die Schätzung einträgt, damit der
	 * Hinweis nach dem Speichern stehen bleibt (bis ein anderer Wert eingetragen ist).
	 *
	 * @param string     $name Name des Felds.
	 * @param WC_Product $p    Produkt oder Variante.
	 */
	private static function geschaetzt_feld( string $name, WC_Product $p ): void {
		printf(
			'<input type="hidden" class="zoll-agency-eigenmasse-geschaetzt" name="%1$s" value="%2$s" />',
			esc_attr( $name ),
			esc_attr( Zoll_Agency_Felder::geschaetzt( $p ) ? (string) $p->get_meta( Zoll_Agency_Felder::GESCHAETZT ) : '' )
		);
	}

	/**
	 * Name und Eigenschaften (Attribute) eines Produkts oder einer Variante als Text für den Vorschlag von Inhalt und
	 * Alkoholgehalt, etwa „Yeni Raki 70cl“ und „Alkoholgehalt: 45 %“ je Zeile. Am Produkt mit Varianten stehen alle Werte
	 * einer Eigenschaft da („Inhalt: 0,5 l | 0,7 l“); dann schlägt zoll.agency nichts vor.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	public static function produkt_text( WC_Product $p ): string {
		$zeilen   = array( $p->get_name() );
		$eigene   = array();
		$variante = null;
		if ( $p instanceof WC_Product_Variation ) {
			$variante = $p;
			$eltern = wc_get_product( $p->get_parent_id() );
			// die Variante kennt nur den Schlüssel („inhalt“); der Name steht am Elternprodukt („Inhalt“)
			$namen = array();
			foreach ( $eltern ? $eltern->get_attributes() : array() as $attribut ) {
				if ( $attribut instanceof WC_Product_Attribute ) {
					$namen[ sanitize_title( $attribut->get_name() ) ] = wc_attribute_label( $attribut->get_name() );
				}
			}
			foreach ( $p->get_attributes() as $name => $wert ) {
				if ( '' === (string) $wert ) {
					continue;
				}
				$term     = taxonomy_exists( (string) $name ) ? get_term_by( 'slug', (string) $wert, (string) $name ) : null;
				$zeilen[] = ( $namen[ sanitize_title( (string) $name ) ] ?? wc_attribute_label( (string) $name ) ) . ': ' . ( $term instanceof WP_Term ? $term->name : (string) $wert );
				$eigene[] = (string) $name;
			}
			if ( ! $eltern ) {
				return implode( "\n", array_merge( $zeilen, self::meta_zeilen( $p ) ) );
			}
			$p = $eltern;
		}
		foreach ( $p->get_attributes() as $attribut ) {
			if ( ! $attribut instanceof WC_Product_Attribute || in_array( sanitize_title( $attribut->get_name() ), array_map( 'sanitize_title', $eigene ), true ) ) {
				continue;
			}
			$werte = $attribut->is_taxonomy() ? wc_get_product_terms( $p->get_id(), $attribut->get_name(), array( 'fields' => 'names' ) ) : $attribut->get_options();
			if ( $werte ) {
				$zeilen[] = wc_attribute_label( $attribut->get_name() ) . ': ' . implode( ' | ', array_map( 'strval', $werte ) );
			}
		}
		return implode( "\n", array_merge( $zeilen, self::meta_zeilen( $variante ?? $p, $variante ? $p : null ) ) );
	}

	/**
	 * Gängige Felder anderer Plugins und Themes für Alkoholgehalt und Inhalt (Plugin-Befunde2, Bernd 02.12.2026, A1: auf
	 * Staging stand der Alkoholgehalt in `_alcohol_value` mit der Einheit in `_alcohol_unit` und wurde nicht vorgeschlagen).
	 * Je Eintrag: art (alkohol oder inhalt), wert (Meta-Schlüssel), einheit (Meta-Schlüssel der Einheit, leer: % bzw. l).
	 * Erweiterbar mit dem Filter `zoll_agency_getraenk_metas`. Die Werte belegen nur leere Felder vor, wie Name und
	 * Eigenschaften.
	 */
	const GETRAENK_METAS = array(
		array( 'alkohol', '_alcohol_value', '_alcohol_unit' ),
		array( 'alkohol', '_alcohol', '' ),
		array( 'alkohol', '_alcohol_content', '' ),
		array( 'alkohol', '_alkoholgehalt', '' ),
		array( 'alkohol', 'alkoholgehalt', '' ),
		array( 'alkohol', '_abv', '' ),
		array( 'inhalt', '_volume_value', '_volume_unit' ),
		array( 'inhalt', '_inhalt', '' ),
		array( 'inhalt', '_fuellmenge', '' ),
		// Germanized, Grundpreis: Produkteinheiten (etwa 0,7) in der Einheit des Grundpreises (etwa l oder ml)
		array( 'inhalt', '_unit_product', '_unit' ),
	);

	/**
	 * Zeilen „Alkoholgehalt: 40 % vol“ und „Inhalt: 0,7 l“ aus den Feldern in ``GETRAENK_METAS``, an der Variante zuerst,
	 * dann am Elternprodukt; je Art die erste lesbare Angabe.
	 *
	 * @param WC_Product      $p      Produkt oder Variante.
	 * @param WC_Product|null $eltern Elternprodukt einer Variante.
	 * @return string[]
	 */
	public static function meta_zeilen( WC_Product $p, ?WC_Product $eltern = null ): array {
		$liste  = (array) apply_filters( 'zoll_agency_getraenk_metas', self::GETRAENK_METAS );
		$zeilen = array();
		foreach ( array_filter( array( $p, $eltern ) ) as $quelle ) {
			foreach ( $liste as $eintrag ) {
				list( $art, $schluessel, $einheit_schluessel ) = array_pad( array_values( (array) $eintrag ), 3, '' );
				if ( isset( $zeilen[ $art ] ) || '' === (string) $schluessel ) {
					continue;
				}
				$roh     = trim( (string) $quelle->get_meta( (string) $schluessel ) );
				$einheit = '' !== (string) $einheit_schluessel ? strtolower( trim( (string) $quelle->get_meta( (string) $einheit_schluessel ) ) ) : '';
				$zahl    = str_replace( ',', '.', (string) preg_replace( '/[^\d.,]/', '', $roh ) );
				if ( '' === $roh || ! is_numeric( $zahl ) || (float) $zahl <= 0 ) {
					continue;
				}
				// ein Inhalt ohne Einheit ab 100 ist eher in Millilitern oder ein anderes Maß: nicht raten
				// (und ohne Einheit, wo es ein Feld dafür gibt, etwa Germanized ohne Grundpreis)
				if ( 'inhalt' === $art && '' === $einheit && ( '' !== (string) $einheit_schluessel || (float) $zahl >= Zoll_Agency_Felder::INHALT_SEHR_VIEL ) ) {
					continue;
				}
				$wert = self::meta_wert( (string) $art, (float) $zahl, $einheit );
				if ( null === $wert ) {
					continue;
				}
				$zeilen[ $art ] = 'alkohol' === $art
					/* translators: %s: Alkoholgehalt, etwa 40 */
					? sprintf( __( 'Alkoholgehalt: %s %% vol', 'zoll-agency' ), str_replace( '.', ',', (string) $wert ) )
					/* translators: %s: Inhalt in Litern, etwa 0,7 */
					: sprintf( __( 'Inhalt: %s l', 'zoll-agency' ), str_replace( '.', ',', (string) $wert ) );
			}
		}
		return array_values( $zeilen );
	}

	/**
	 * Ein Wert aus einem Meta-Feld in % vol bzw. Litern, null bei unbekannter Einheit oder außerhalb des Bereichs.
	 *
	 * @param string $art     alkohol oder inhalt.
	 * @param float  $zahl    Zahl im Feld.
	 * @param string $einheit Einheit (klein geschrieben), leer: % bzw. l.
	 */
	private static function meta_wert( string $art, float $zahl, string $einheit ): ?float {
		$einheit = str_replace( array( ' ', '.', '-' ), '', $einheit );
		if ( 'alkohol' === $art ) {
			$faktor = array(
				''        => 1,
				'%'       => 1,
				'%vol'    => 1,
				'vol%'    => 1,
				'vol'     => 1,
				'abv'     => 1,
				'percent' => 1,
				'prozent' => 1,
				'proof'   => 0.5, // US proof: das Doppelte von % vol
			)[ $einheit ] ?? null;
			$wert   = null !== $faktor ? round( $zahl * $faktor, 2 ) : null;
			return null !== $wert && $wert <= 100 ? $wert : null;
		}
		$faktor = array(
			''      => 1,
			'l'     => 1,
			'liter' => 1,
			'litre' => 1,
			'ltr'   => 1,
			'dl'    => 0.1,
			'cl'    => 0.01,
			'ml'    => 0.001,
		)[ $einheit ] ?? null;
		return null !== $faktor ? round( $zahl * $faktor, 4 ) : null;
	}

	/**
	 * Felder „Inhalt je Stück (Liter)“ und „Alkoholgehalt (% vol)“ (Plugin-Liter, Bernd 01.12.2026). Sichtbar, wenn die
	 * Warennummer Liter bzw. Liter reinen Alkohols verlangt (laut zoll.agency, sonst beide); das Skript schaltet sie um,
	 * sobald sich die Warennummer ändert, und schlägt leere Werte aus Name und Eigenschaften vor.
	 *
	 * @param WC_Product $p     Produkt oder Variante.
	 * @param array      $werte Eigene Felder.
	 * @param int|null   $i     Laufende Nummer der Variante, null am Produkt.
	 */
	private static function getraenk_felder( WC_Product $p, array $werte, ?int $i = null ): void {
		$nummer  = substr( Zoll_Agency_Felder::geltend( $p )['warennummer'], 0, 8 );
		$einheit = '' !== $nummer ? ( Zoll_Agency_Felder::einheiten( array( $nummer ) )[ $nummer ] ?? '?' ) : '';
		$liter   = in_array( $einheit, array( Zoll_Agency_Felder::LITER, Zoll_Agency_Felder::LITER_ALKOHOL, '?' ), true );
		$alkohol = in_array( $einheit, array( Zoll_Agency_Felder::LITER_ALKOHOL, '?' ), true );
		$var     = null !== $i;
		printf(
			'<div class="%1$s zoll-agency-getraenk" data-einheit="%2$s" data-text="%3$s"%4$s>',
			esc_attr( $var ? 'zoll-agency-getraenk-variante' : 'options_group' ),
			esc_attr( $einheit ),
			esc_attr( self::produkt_text( $p ) ),
			$var ? ' data-variante="' . esc_attr( (string) $i ) . '"' : ''
		);
		woocommerce_wp_text_input(
			array(
				'id'            => $var ? "zoll_agency_var_inhalt_{$i}" : Zoll_Agency_Felder::INHALT,
				'name'          => $var ? "zoll_agency_var[{$i}][inhalt]" : 'zoll_agency[inhalt]',
				'value'         => wc_format_localized_decimal( $werte['inhalt'] ), // Bernd 02.12.2026: Anzeige im Dezimalzeichen des Shops
				'label'         => __( 'Inhalt je Stück (Liter)', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'inhalt' ),
				'placeholder'   => $var ? __( 'wie das Produkt', 'zoll-agency' ) : '',
				'desc_tip'      => false,
				'description'   => __( 'Füllmenge einer Flasche, Dose oder Packung, etwa 0,7. Daraus rechnet das Plugin die Menge in Liter für die Ausfuhranmeldung (Stück × Inhalt).', 'zoll-agency' ),
				'wrapper_class' => ( $var ? 'form-row form-row-first ' : '' ) . 'zoll-agency-inhalt' . ( $liter ? '' : ' hidden' ),
				'custom_attributes' => array( 'inputmode' => 'decimal' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => $var ? "zoll_agency_var_alkohol_{$i}" : Zoll_Agency_Felder::ALKOHOL,
				'name'          => $var ? "zoll_agency_var[{$i}][alkohol]" : 'zoll_agency[alkohol]',
				'value'         => wc_format_localized_decimal( $werte['alkohol'] ), // Bernd 02.12.2026: Anzeige im Dezimalzeichen des Shops
				'label'         => __( 'Alkoholgehalt (% vol)', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'alkohol' ),
				'placeholder'   => $var ? __( 'wie das Produkt', 'zoll-agency' ) : '',
				'desc_tip'      => false,
				'description'   => __( 'Wie auf dem Etikett, etwa 40. Daraus rechnet das Plugin die Menge Alkohol für die Ausfuhranmeldung (Liter × % vol ÷ 100).', 'zoll-agency' ),
				'wrapper_class' => ( $var ? 'form-row form-row-last ' : '' ) . 'zoll-agency-alkohol' . ( $alkohol ? '' : ' hidden' ),
				'custom_attributes' => array( 'inputmode' => 'decimal' ),
			)
		);
		echo '</div>';
	}

	/**
	 * AJAX: Maßeinheit je Warennummer (gemerkt) und Vorschlag für Inhalt und Alkoholgehalt je Text, über
	 * POST /produktangaben ohne Schlüssel. Zurück nur geprüfte Werte.
	 */
	public static function angaben(): void {
		check_ajax_referer( self::ANGABEN, 'nonce' );
		if ( ! current_user_can( 'edit_products' ) ) {
			wp_send_json_error( array( 'text' => __( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' ) ), 403 );
		}
		$liste   = static function ( string $name ): array {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Nonce oben geprüft, bereinigt mit sanitize_textarea_field.
			$roh = isset( $_POST[ $name ] ) && is_array( $_POST[ $name ] ) ? wp_unslash( $_POST[ $name ] ) : array();
			return array_slice( array_map( 'sanitize_textarea_field', array_map( 'strval', $roh ) ), 0, 100 );
		};
		$nummern = array_map( array( 'Zoll_Agency_Felder', 'warennummer_bereinigen' ), $liste( 'warennummern' ) );
		$texte   = $liste( 'texte' );
		// Plugin-Pflege: der Inhalt, der im Formular steht, für die Schätzung der Eigenmasse
		$inhalte = array_map( array( 'Zoll_Agency_Felder', 'masse_bereinigen' ), $liste( 'inhalte' ) );
		// Plugin-Befunde2 (A2): Einheiten und Vorschläge in einer Abfrage an zoll.agency
		$a = Zoll_Agency_Felder::angaben( $nummern, $texte, $inhalte );
		wp_send_json_success(
			array(
				'einheiten'   => (object) $a['einheiten'],
				'vorschlaege' => $a['vorschlaege'],
			)
		);
	}

	/**
	 * Felder des Produkts speichern (WooCommerce hat die Nonce des Formulars schon geprüft).
	 *
	 * @param WC_Product $produkt Produkt.
	 */
	public static function speichern( $produkt ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prüft WooCommerce (woocommerce_meta_nonce).
		if ( ! current_user_can( 'edit_product', $produkt->get_id() ) || ! isset( $_POST['zoll_agency'] ) || ! is_array( $_POST['zoll_agency'] ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- bereinigt in Zoll_Agency_Felder::speichern.
		$roh    = array_map( 'sanitize_text_field', array_map( 'strval', wp_unslash( $_POST['zoll_agency'] ) ) );
		$vorher = Zoll_Agency_Felder::eigene( $produkt );
		// Plugin-Meldungen (Bernd 02.12.2026): was nicht gespeichert ist, steht nach dem Speichern oben auf der Seite
		foreach ( Zoll_Agency_Felder::speichern( $produkt, $roh ) as $m ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				WC_Admin_Meta_Boxes::add_error( esc_html__( 'Reiter „Zoll“:', 'zoll-agency' ) . ' ' . esc_html( $m ) );
			}
		}
		// Warennummern mit Bestätigung (Bernd 05.12.2026): Nachweis der Übernahme bzw. „selbst eingetragen“
		Zoll_Agency_Warennummern::nach_speichern( $produkt, Zoll_Agency_Felder::warennummer_bereinigen( (string) ( $roh['uebernommen'] ?? '' ) ) );
		// Plugin 0.1.8 Funktionstest Staging: auch in Warencode und Ursprungsland von WooCommerce (gespeichert mit dem
		// Produkt; WooCommerce hat die Felder aus dem Formular davor gesetzt, ein dort eben selbst eingetragener Wert bleibt)
		Zoll_Agency_Felder::kern_schreiben( $produkt, $vorher );
	}

	/**
	 * Der Satz zum Nachweis unter dem Feld Warennummer, mit Leerzeichen davor; leer ohne Nachweis.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function nachweis_satz( WC_Product $p ): string {
		$satz = Zoll_Agency_Warennummern::satz( $p );
		return '' !== $satz ? ' <span class="zoll-agency-nachweis">' . esc_html( $satz ) . '</span>' : '';
	}

	/**
	 * Felder an einer Variante (leer: wie das Produkt).
	 *
	 * @param int     $i         Laufende Nummer.
	 * @param array   $daten     Daten.
	 * @param WP_Post $variation Variante.
	 */
	public static function variante_felder( $i, $daten, $variation ): void {
		$v = wc_get_product( $variation->ID );
		if ( ! $v ) {
			return;
		}
		$werte = Zoll_Agency_Felder::eigene( $v );
		$fremd = Zoll_Agency_Felder::fremde_eigene( $v );
		$laender = WC()->countries->get_countries();
		// Plugin-QA (Bernd 01.12.2026): direkt darüber steht der Abschnitt „Zoll“ von WooCommerce mit eigenem Warencode
		// und Ursprungsland; ohne Überschrift sah das nach zwei Feldern für dasselbe aus
		echo '<div class="zoll-agency-variante"><p class="form-row form-row-full" style="margin-bottom:0;"><strong>' . esc_html__( 'Zoll.Agency (Ausfuhranmeldung)', 'zoll-agency' ) . '</strong><br /><span class="description">' . esc_html__( 'Leer heißt: Warencode und Ursprungsland aus „Zoll“ darüber, wenn dort etwas steht, sonst wie das Produkt (Reiter „Zoll“).', 'zoll-agency' ) . '</span></p>';
		woocommerce_wp_text_input(
			array(
				'id'            => "zoll_agency_var_warennummer_{$i}",
				'name'          => "zoll_agency_var[{$i}][warennummer]",
				'value'         => $werte['warennummer'],
				'label'         => __( 'Warennummer', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'warennummer' ),
				'placeholder'   => '' !== $fremd['warennummer'] ? $fremd['warennummer'] : __( 'wie das Produkt', 'zoll-agency' ),
				'description'   => trim( self::nachweis_satz( $v ) ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		woocommerce_wp_select(
			array(
				'id'            => "zoll_agency_var_ursprung_{$i}",
				'name'          => "zoll_agency_var[{$i}][ursprung]",
				'value'         => $werte['ursprung'],
				'label'         => __( 'Ursprungsland', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'ursprung' ),
				'options'       => array(
					'' => '' !== $fremd['ursprung']
						/* translators: %s: Land aus dem Abschnitt „Zoll“ der Variante */
						? sprintf( __( 'wie „Zoll“ darüber: %s', 'zoll-agency' ), $laender[ $fremd['ursprung'] ] ?? $fremd['ursprung'] )
						: __( 'wie das Produkt', 'zoll-agency' ),
				) + $laender,
				'wrapper_class' => 'form-row form-row-last',
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'            => "zoll_agency_var_eigenmasse_{$i}",
				'name'          => "zoll_agency_var[{$i}][eigenmasse]",
				'value'         => wc_format_localized_decimal( $werte['eigenmasse'] ), // Bernd 02.12.2026: Anzeige im Dezimalzeichen des Shops
				'label'         => __( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' ) . Zoll_Agency_Info::knopf( 'eigenmasse' ),
				'placeholder'   => __( 'wie das Produkt', 'zoll-agency' ),
				'custom_attributes' => array( 'inputmode' => 'decimal' ), // F9: kein Dezimalfeld von WooCommerce
				'description'   => __( 'Ohne Flasche, Dose, Schachtel oder Karton. Das Gewicht der Variante gilt als Gewicht mit Verpackung.', 'zoll-agency' ) . self::geschaetzt_hinweis( $v ),
				'wrapper_class' => 'form-row form-row-first',
			)
		);
		self::geschaetzt_feld( "zoll_agency_var[{$i}][eigenmasse_geschaetzt]", $v );
		self::getraenk_felder( $v, $werte, $i );
		self::speichern_feld( $v, "zoll_agency_var[{$i}]", 'form-row form-row-full' );
		echo '</div>';
	}

	/**
	 * Variante speichern (WooCommerce prüft die Nonce save-variations vor diesem Haken).
	 *
	 * @param int $variante_id Variante.
	 * @param int $i           Laufende Nummer.
	 */
	public static function variante_speichern( $variante_id, $i ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce prüft WooCommerce (save-variations).
		if ( ! current_user_can( 'edit_product', $variante_id ) || ! isset( $_POST['zoll_agency_var'][ $i ] ) || ! is_array( $_POST['zoll_agency_var'][ $i ] ) ) {
			return;
		}
		$v = wc_get_product( $variante_id );
		if ( ! $v ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- bereinigt in Zoll_Agency_Felder::speichern.
		$roh    = wp_unslash( $_POST['zoll_agency_var'][ $i ] );
		$vorher = Zoll_Agency_Felder::eigene( $v );
		foreach ( Zoll_Agency_Felder::speichern( $v, array_map( 'sanitize_text_field', array_map( 'strval', $roh ) ) ) as $m ) {
			if ( class_exists( 'WC_Admin_Meta_Boxes' ) ) {
				/* translators: %s: Name der Variante */
				WC_Admin_Meta_Boxes::add_error( esc_html( sprintf( __( 'Variante „%s“:', 'zoll-agency' ), $v->get_name() ) ) . ' ' . esc_html( $m ) );
			}
		}
		// Warennummern mit Bestätigung (Bernd 05.12.2026): von Hand geändert heißt „selbst eingetragen“
		Zoll_Agency_Warennummern::nach_speichern( $v );
		// Plugin 0.1.8 Funktionstest Staging: an der Variante auch in ihren Warencode und ihr Ursprungsland
		Zoll_Agency_Felder::kern_schreiben( $v, $vorher );
		$v->save();
	}

	/**
	 * Knopf „Zoll-Angaben speichern“ mit dem Satz, was noch fehlt (Plugin 0.1.8 Zoll-Angaben einzeln speichern, Bernd
	 * 06.12.2026: „Kannst Du nach dem Ausfüllen aller Werte einen Button einblenden, um die Attribute zu speichern, ohne
	 * das komplette Produkt zu speichern?“). assets/speichern.js zeigt ihn, sobald alles da ist, was die Ausfuhranmeldung
	 * braucht (dieselbe Regel wie „Am Produkt fehlt“ an der Bestellung), und sich ein Wert geändert hat. Dafür stehen am
	 * Element der gespeicherte Stand und was gilt, wenn ein Feld leer ist (fremde Felder; an der Variante zwischen beiden
	 * das gespeicherte Produkt, wie ``Zoll_Agency_Felder::geltend``).
	 *
	 * @param WC_Product $p       Produkt oder Variante.
	 * @param string     $praefix Name der Felder im Formular (zoll_agency bzw. zoll_agency_var[i]).
	 * @param string     $klasse  Klasse der Zeile.
	 */
	private static function speichern_feld( WC_Product $p, string $praefix, string $klasse ): void {
		$variante = $p->is_type( 'variation' );
		$fremd    = Zoll_Agency_Felder::fremde( $p );
		$vorher   = $variante ? Zoll_Agency_Felder::fremde_eigene( $p ) : array(
			'warennummer' => '',
			'ursprung'    => '',
		);
		$nummer   = substr( Zoll_Agency_Felder::geltend( $p )['warennummer'], 0, 8 );
		$daten    = array(
			'id'          => $p->get_id(),
			'praefix'     => $praefix,
			'variante'    => $variante,
			'neu'         => self::neu( $p ),
			'gespeichert' => Zoll_Agency_Felder::eigene( $p ),
			'vorher'      => $vorher,
			'nachher'     => array(
				'warennummer' => $fremd['warennummer'],
				'ursprung'    => $fremd['ursprung'],
			),
			'nummer'      => $nummer,
			'einheit'     => 8 === strlen( $nummer ) ? ( Zoll_Agency_Felder::einheiten( array( $nummer ) )[ $nummer ] ?? '' ) : '',
		);
		// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): steht im Abschnitt „Zoll“ von WooCommerce selbst etwas
		// anderes, der Satz dazu mit einem Knopf zum Übernehmen (Zoll_Agency_Felder::kern_schreiben); verborgen, solange
		// nichts abweicht (das Skript zeigt ihn nach „Zoll-Angaben speichern“, wenn nötig)
		if ( Zoll_Agency_Felder::kern_da( $p ) ) {
			$satz = self::kern_satz( $p );
			printf(
				'<p class="%1$s zoll-agency-kern" data-zoll-agency-kern="%2$s"%3$s><span class="zoll-agency-kern-satz">%4$s</span> <button type="button" class="button button-small zoll-agency-kern-knopf">%5$s</button> <span class="zoll-agency-kern-meldung" role="status" aria-live="polite"></span></p>',
				esc_attr( $klasse ),
				esc_attr(
					(string) wp_json_encode(
						array(
							'id'      => $p->get_id(),
							'praefix' => $praefix,
						)
					)
				),
				'' === $satz ? ' hidden style="display:none;"' : '',
				esc_html( $satz ),
				esc_html__( 'Werte von hier dort eintragen', 'zoll-agency' )
			);
		}
		printf(
			'<p class="%1$s zoll-agency-speichern" data-zoll-agency-speichern="%2$s"><span class="zoll-agency-speichern-fehlt description"></span><button type="button" class="button zoll-agency-speichern-knopf" hidden style="display:none;">%3$s</button> <span class="zoll-agency-speichern-meldung" role="status" aria-live="polite"></span></p>',
			esc_attr( $klasse ),
			esc_attr( (string) wp_json_encode( $daten ) ),
			esc_html__( 'Zoll-Angaben speichern', 'zoll-agency' )
		);
	}

	/**
	 * Der Satz, wenn im Abschnitt „Zoll“ von WooCommerce (Reiter „Versand“ bzw. an der Variante) ein anderer, selbst
	 * gepflegter Warencode oder ein anderes Ursprungsland steht als im Plugin (``Zoll_Agency_Felder::kern_anders``); leer,
	 * wenn nichts abweicht.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	public static function kern_satz( WC_Product $p ): string {
		$anders = Zoll_Agency_Felder::kern_anders( $p );
		$teile  = array();
		if ( '' !== $anders['warennummer'] ) {
			/* translators: %s: Warencode in WooCommerce, etwa 7013 37 99 */
			$teile[] = sprintf( __( 'Warencode %s', 'zoll-agency' ), self::nummer_lesbar( $anders['warennummer'] ) );
		}
		if ( '' !== $anders['ursprung'] ) {
			/* translators: %s: Ursprungsland in WooCommerce, etwa China */
			$teile[] = sprintf( __( 'Ursprungsland %s', 'zoll-agency' ), WC()->countries->get_countries()[ $anders['ursprung'] ] ?? $anders['ursprung'] );
		}
		if ( ! $teile ) {
			return '';
		}
		/* translators: %s: was abweicht, etwa „Warencode 7013 37 99, Ursprungsland China“ */
		return sprintf( __( 'Im Abschnitt „Zoll“ von WooCommerce, den Versand-Plugins lesen, steht etwas anderes: %s.', 'zoll-agency' ), implode( ', ', $teile ) );
	}

	/**
	 * Der Satz einer anderen Möglichkeit über ihren Nummern (Plugin 0.1.8 Funktionstest Staging, Bernd 06.12.2026: „Falls
	 * auf Ihre Ware zutrifft: geschliffen oder anders bearbeitet:“): ohne Satzzeichen am Ende, der Doppelpunkt vor den
	 * Nummern nur, wenn der Satz selbst keinen hat. Wie assets/produkt.js.
	 *
	 * @param string $satz Satz von zoll.agency.
	 */
	public static function falls_satz( string $satz ): string {
		$satz = rtrim( $satz, " \t.,:;" );
		return false === strpos( $satz, ':' ) ? $satz . ':' : $satz;
	}

	/**
	 * Eine Nummer in Gruppen wie im Zolltarif („7013 37 99“, „2208 90 56 00 0“).
	 *
	 * @param string $n Ziffern.
	 */
	private static function nummer_lesbar( string $n ): string {
		return trim( implode( ' ', array_filter( array( substr( $n, 0, 4 ), substr( $n, 4, 2 ), substr( $n, 6, 2 ), substr( $n, 8, 2 ), substr( $n, 10 ) ), 'strlen' ) ) );
	}

	/**
	 * AJAX „Werte von hier dort eintragen“ (Nonce, Recht edit_product für genau dieses Produkt bzw. diese Variante): die
	 * eigenen Werte in die Zollfelder von WooCommerce, auch über einen selbst gepflegten Wert.
	 */
	public static function kern_uebernehmen(): void {
		if ( ! check_ajax_referer( self::KERN, 'nonce', false ) ) {
			wp_send_json_error( array( 'text' => __( 'Nicht gespeichert: Die Seite ist zu lange geöffnet oder Ihre Anmeldung ist abgelaufen. Bitte laden Sie die Seite neu.', 'zoll-agency' ) ), 403 );
		}
		$p = isset( $_POST['produkt'] ) ? wc_get_product( absint( $_POST['produkt'] ) ) : null;
		if ( ! $p instanceof WC_Product || ! current_user_can( 'edit_product', $p->get_id() ) ) {
			wp_send_json_error( array( 'text' => __( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' ) ), 403 );
		}
		Zoll_Agency_Felder::kern_uebernehmen( $p );
		wp_send_json_success(
			array(
				'kern'      => Zoll_Agency_Felder::kern( $p ),
				'kern_satz' => self::kern_satz( $p ),
				'text'      => __( 'In WooCommerce eingetragen.', 'zoll-agency' ),
			)
		);
	}

	/**
	 * Ob das Produkt (bzw. das Produkt der Variante) noch nie gespeichert ist („Neues Produkt“): Dann gibt es nur den
	 * automatischen Entwurf, den WordPress nach einer Woche löscht, und die Zoll-Angaben gehen mit dem Produkt.
	 *
	 * @param WC_Product $p Produkt oder Variante.
	 */
	private static function neu( WC_Product $p ): bool {
		return 'auto-draft' === get_post_status( $p->get_parent_id() ? $p->get_parent_id() : $p->get_id() );
	}

	/**
	 * AJAX „Zoll-Angaben speichern“ (Nonce, Recht edit_product für genau dieses Produkt bzw. diese Variante).
	 */
	public static function einzeln_speichern(): void {
		if ( ! check_ajax_referer( self::SPEICHERN, 'nonce', false ) ) {
			wp_send_json_error( array( 'text' => __( 'Nicht gespeichert: Die Seite ist zu lange geöffnet oder Ihre Anmeldung ist abgelaufen. Bitte speichern Sie das Produkt wie gewohnt (Aktualisieren bzw. Speichern).', 'zoll-agency' ) ), 403 );
		}
		$id = isset( $_POST['produkt'] ) ? absint( $_POST['produkt'] ) : 0;
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- bereinigt wie beim Speichern des Produkts (sanitize_text_field, dann Zoll_Agency_Felder::speichern).
		$roh = isset( $_POST['felder'] ) && is_array( $_POST['felder'] ) ? array_map( 'sanitize_text_field', array_map( 'strval', wp_unslash( $_POST['felder'] ) ) ) : array();
		$a   = self::einzeln_speichern_fuer( $id, $roh );
		if ( '' !== $a['fehler'] ) {
			wp_send_json_error( array( 'text' => $a['fehler'] ), $a['status'] );
		}
		wp_send_json_success( $a );
	}

	/**
	 * Die Felder des Reiters „Zoll“ bzw. einer Variante speichern, ohne das übrige Produkt: dieselben Schritte wie beim
	 * Speichern des Produkts (``speichern``, ``variante_speichern``), mit denselben Prüfungen und Bereinigungen
	 * (``Zoll_Agency_Felder::speichern``) und dem Nachweis (``Zoll_Agency_Warennummern::nach_speichern``). Das Produkt wird
	 * frisch geladen; ``save()`` schreibt dann nur die geänderten Metafelder und den Zeitpunkt der Änderung, und
	 * WooCommerce vergisst Caches und Listen wie bei jedem Speichern. Preis, Bestand, Titel und Beschreibung kommen nicht
	 * aus der Anfrage und bleiben, wie sie gespeichert sind.
	 *
	 * @param int   $id  Produkt oder Variante.
	 * @param array $roh warennummer, ursprung, eigenmasse, inhalt, alkohol, eigenmasse_geschaetzt, uebernommen (bereinigt
	 *                   mit sanitize_text_field).
	 * @return array{fehler:string,status:int,text:string,meldungen:string[],gespeichert:array,satz:string,geschaetzt:bool,kern:?array,kern_satz:string}
	 */
	public static function einzeln_speichern_fuer( int $id, array $roh ): array {
		$aus = array(
			'fehler'      => '',
			'status'      => 200,
			'text'        => '',
			'meldungen'   => array(),
			'gespeichert' => Zoll_Agency_Felder::leer(),
			'satz'        => '',
			'geschaetzt'  => false,
			'kern'        => null,
			'kern_satz'   => '',
		);
		$p   = $id ? wc_get_product( $id ) : null;
		if ( ! $p instanceof WC_Product ) {
			$aus['fehler'] = __( 'Nicht gespeichert: Dieses Produkt gibt es nicht mehr. Bitte laden Sie die Seite neu.', 'zoll-agency' );
			$aus['status'] = 404;
			return $aus;
		}
		if ( ! current_user_can( 'edit_product', $p->get_id() ) ) {
			$aus['fehler'] = __( 'Keine Berechtigung: Das dürfen nur Benutzer, die Produkte bearbeiten dürfen.', 'zoll-agency' );
			$aus['status'] = 403;
			return $aus;
		}
		if ( self::neu( $p ) ) {
			$aus['fehler'] = __( 'Neues Produkt: Die Zoll-Angaben speichern Sie zusammen mit dem Produkt (Entwurf speichern oder Veröffentlichen).', 'zoll-agency' );
			$aus['status'] = 400;
			return $aus;
		}
		// ein fehlendes Feld hieße beim Speichern „leer“ und löschte den Wert; das Formular schickt immer alle
		if ( array_diff( array( 'warennummer', 'ursprung', 'eigenmasse', 'inhalt', 'alkohol' ), array_keys( $roh ) ) ) {
			$aus['fehler'] = __( 'Nicht gespeichert: Die Anfrage war unvollständig. Bitte laden Sie die Seite neu.', 'zoll-agency' );
			$aus['status'] = 400;
			return $aus;
		}
		$variante = $p->is_type( 'variation' );
		$vorher   = Zoll_Agency_Felder::eigene( $p );
		$vorne    = $variante
			/* translators: %s: Name der Variante */
			? sprintf( __( 'Variante „%s“:', 'zoll-agency' ), $p->get_name() )
			: __( 'Reiter „Zoll“:', 'zoll-agency' );
		foreach ( Zoll_Agency_Felder::speichern( $p, $roh ) as $m ) {
			$aus['meldungen'][] = $vorne . ' ' . $m;
		}
		// an der Variante gibt es kein „Übernehmen“ (wie variante_speichern)
		Zoll_Agency_Warennummern::nach_speichern( $p, $variante ? '' : Zoll_Agency_Felder::warennummer_bereinigen( (string) ( $roh['uebernommen'] ?? '' ) ) );
		Zoll_Agency_Felder::kern_schreiben( $p, $vorher );
		$p->save();
		$aus['text']        = $aus['meldungen'] ? '' : __( 'Zoll-Angaben gespeichert.', 'zoll-agency' );
		$aus['gespeichert'] = Zoll_Agency_Felder::eigene( $p );
		$aus['satz']        = Zoll_Agency_Warennummern::satz( $p );
		$aus['geschaetzt']  = Zoll_Agency_Felder::geschaetzt( $p );
		// das Skript trägt die Zollfelder von WooCommerce im Formular nach; sonst schriebe „Aktualisieren“ danach den alten
		// Stand aus dem Formular zurück
		$aus['kern']        = Zoll_Agency_Felder::kern_da( $p ) ? Zoll_Agency_Felder::kern( $p ) : null;
		$aus['kern_satz']   = self::kern_satz( $p );
		return $aus;
	}

	/**
	 * Skript nur auf der Produktseite.
	 *
	 * @param string $seite Hook der Seite.
	 */
	public static function skript( $seite ): void {
		$bildschirm = get_current_screen();
		if ( ! $bildschirm || 'product' !== $bildschirm->id ) {
			return;
		}
		// Bernd 01.12.2026: Eigenmasse gleich bei der Eingabe gegen das Gewicht im Reiter Versand prüfen
		$faktoren = array(
			'kg'  => 1,
			'g'   => 0.001,
			'lbs' => 0.45359237,
			'oz'  => 0.028349523125,
		);
		$einheit  = (string) get_option( 'woocommerce_weight_unit', 'kg' );
		Zoll_Agency_Felder::zahl_skript();
		wp_enqueue_script( 'zoll-agency-masse', ZOLL_AGENCY_URL . 'assets/masse.js', array( 'zoll-agency-zahl' ), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-masse',
			'zollAgencyMasse',
			array(
				'faktor'    => $faktoren[ $einheit ] ?? 1,
				/* translators: 1: Eigenmasse in kg, 2: Gewicht im Reiter Versand in kg */
				'text'      => __( 'Gewicht ohne Verpackung (%1$s) ist größer als das Gewicht im Reiter Versand (%2$s). Gewicht ohne Verpackung heißt ohne Flasche, Dose oder Schachtel; das Gewicht im Reiter Versand gilt als Gewicht mit Verpackung.', 'zoll-agency' ),
				/* translators: %s: die Eingabe ohne Tausenderpunkt, etwa 1000,5 */
				'tausender' => __( 'Bitte ohne Tausenderpunkt eintragen, etwa %s. So wird es nicht gespeichert.', 'zoll-agency' ),
				// Plugin-Prüfung 0.1.7 (F9, Bernd 02.12.2026): Gewicht von WooCommerce mit dem anderen Dezimalzeichen
				/* translators: 1: Eingabe, etwa 0,75, 2: was WooCommerce speichert, etwa 75, 3: richtig, etwa 0.75 */
				'punkt'     => __( 'Ihr Shop rechnet mit Punkt: WooCommerce speichert „%1$s“ als %2$s. Bitte %3$s eintragen.', 'zoll-agency' ),
				/* translators: 1: Eingabe, etwa 0.75, 2: was WooCommerce speichert, etwa 75, 3: richtig, etwa 0,75 */
				'komma'     => __( 'Ihr Shop rechnet mit Komma: WooCommerce speichert „%1$s“ als %2$s. Bitte %3$s eintragen.', 'zoll-agency' ),
				/* translators: 1: Gewicht im Reiter Versand in kg, 2: Gewicht ohne Verpackung in kg */
				'vielfach'  => __( 'Gewicht im Reiter Versand (%1$s) ist mindestens zehnmal so viel wie Gewicht ohne Verpackung (%2$s). Oft fehlt ein Komma oder Punkt, etwa 75 statt 0,75.', 'zoll-agency' ),
				'info'      => Zoll_Agency_Info::text( 'gewicht' ),
			)
		);
		// Plugin-Liter (Bernd 01.12.2026): Inhalt und Alkoholgehalt sichtbar je Warennummer, Vorschlag, Prüfung bei der Eingabe
		wp_enqueue_script( 'zoll-agency-getraenk', ZOLL_AGENCY_URL . 'assets/getraenk.js', array( 'zoll-agency-zahl' ), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-getraenk',
			'zollAgencyGetraenk',
			array(
				'ajax'        => admin_url( 'admin-ajax.php' ),
				'aktion'      => self::ANGABEN,
				'nonce'       => wp_create_nonce( self::ANGABEN ),
				'liter'       => Zoll_Agency_Felder::LITER,
				'alkohol'     => Zoll_Agency_Felder::LITER_ALKOHOL,
				// Plugin 0.1.8 Zoll-Angaben einzeln speichern (Bernd 06.12.2026): der Knopf beim Namen
				'vorschlag'   => __( 'Vorschlag aus Name, Eigenschaften und Angaben des Produkts. Bitte prüfen und speichern, mit „Zoll-Angaben speichern“ oder mit dem Produkt.', 'zoll-agency' ),
				// Plugin-Befunde2 (A2): solange zoll.agency Einheit und Vorschlag noch nicht genannt hat
				'laden'       => __( 'Inhalt und Alkoholgehalt: wird geladen …', 'zoll-agency' ),
				'inhaltZahl'  => __( 'Inhalt je Stück (Liter): bitte eine Zahl größer als 0 eintragen, etwa 0,7 für 700 ml. So wird es nicht gespeichert.', 'zoll-agency' ),
				/* translators: %s: eingegebene Zahl */
				'inhaltMl'    => __( 'Der Inhalt gilt in Litern: %s Liter je Stück ist sehr viel. Für 700 ml tragen Sie 0,7 ein.', 'zoll-agency' ),
				'alkoholZahl' => __( 'Alkoholgehalt (% vol): bitte eine Zahl von 0 bis 100 eintragen, wie auf dem Etikett, etwa 40. So wird es nicht gespeichert.', 'zoll-agency' ),
				// Plugin-Prüfung 0.1.7 (F10): Punkt und Komma zugleich (wie beim Speichern, Zoll_Agency_Felder::zahl_lesen)
				/* translators: %s: die Eingabe ohne Tausenderpunkt, etwa 1000,5 */
				'tausender'   => __( 'Bitte ohne Tausenderpunkt eintragen, etwa %s. So wird es nicht gespeichert.', 'zoll-agency' ),
				// Plugin-Pflege (Bernd 01.12.2026): Eigenmasse aus dem Inhalt wie bei der Einfuhr, nie ohne Hinweis
				'eigenmasse'  => __( 'Geschätzt aus dem Inhalt (1 kg je Liter). Das Gewicht ohne Verpackung gilt ohne Flasche: bitte ein Stück wiegen und den Wert eintragen.', 'zoll-agency' ),
			)
		);
		// Plugin 0.1.8 Zoll-Angaben einzeln speichern (Bernd 06.12.2026): Knopf im Reiter „Zoll“ und je Variante
		wp_enqueue_script( 'zoll-agency-speichern', ZOLL_AGENCY_URL . 'assets/speichern.js', array( 'zoll-agency-zahl' ), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-speichern',
			'zollAgencySpeichern',
			array(
				'ajax'       => admin_url( 'admin-ajax.php' ),
				'aktion'     => self::SPEICHERN,
				'nonce'      => wp_create_nonce( self::SPEICHERN ),
				'liter'      => Zoll_Agency_Felder::LITER,
				'alkohol'    => Zoll_Agency_Felder::LITER_ALKOHOL,
				// dieselben Namen wie „Am Produkt fehlt“ an der Bestellung (Zoll_Agency_Bestellung)
				'namen'      => array(
					'warennummer' => __( 'Warennummer', 'zoll-agency' ),
					'ursprung'    => __( 'Ursprungsland', 'zoll-agency' ),
					'eigenmasse'  => __( 'Gewicht ohne Verpackung je Stück (kg)', 'zoll-agency' ),
					'inhalt'      => __( 'Inhalt je Stück (Liter)', 'zoll-agency' ),
					'alkohol'     => __( 'Alkoholgehalt (% vol)', 'zoll-agency' ),
				),
				'kurz'       => __( 'Warennummer (nötig sind 8 Ziffern)', 'zoll-agency' ),
				/* translators: %s: fehlende Felder, etwa „Ursprungsland, Gewicht ohne Verpackung je Stück (kg)“ */
				'fehlt'      => __( 'Für die Ausfuhranmeldung fehlt noch: %s.', 'zoll-agency' ),
				'neu'        => __( 'Neues Produkt: Die Zoll-Angaben speichern Sie zusammen mit dem Produkt (Entwurf speichern oder Veröffentlichen).', 'zoll-agency' ),
				'laeuft'     => __( 'Wird gespeichert …', 'zoll-agency' ),
				'fehler'     => __( 'Nicht gespeichert: Die Seite ist zu lange geöffnet oder Ihre Anmeldung ist abgelaufen. Bitte speichern Sie das Produkt wie gewohnt (Aktualisieren bzw. Speichern).', 'zoll-agency' ),
				'verbindung' => __( 'Nicht gespeichert: Keine Verbindung zu Ihrem Shop. Bitte prüfen Sie die Internetverbindung und klicken Sie noch einmal.', 'zoll-agency' ),
				// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): Werte in die Zollfelder von WooCommerce
				'kernAktion' => self::KERN,
				'kernNonce'  => wp_create_nonce( self::KERN ),
			)
		);
		self::ki_skript();
		wp_enqueue_script( 'zoll-agency-produkt', ZOLL_AGENCY_URL . 'assets/produkt.js', array( 'zoll-agency-ki' ), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-produkt',
			'zollAgencyProdukt',
			array(
				'ajax'          => admin_url( 'admin-ajax.php' ),
				'aktion'        => self::SUCHE,
				'nonce'         => wp_create_nonce( self::SUCHE ),
				'suche'         => __( 'Suche läuft …', 'zoll-agency' ),
				'fehler'        => __( 'Die Suche ist fehlgeschlagen.', 'zoll-agency' ),
				'uebernehmen'   => __( 'Übernehmen', 'zoll-agency' ),
				// Plugin-Staging (Bernd 01.12.2026): ein Begriff (Warennummer), kein Satz über Stellen
				// Plugin 0.1.8 Zoll-Angaben einzeln speichern (Bernd 06.12.2026): der Knopf beim Namen
				'uebernommen'   => __( 'Übernommen. Bitte speichern, mit „Zoll-Angaben speichern“ oder mit dem Produkt.', 'zoll-agency' ),
				// Suche 0.1.8 Alternativen statt Rückfrage (Bernd 03.12.2026): unter der üblichen Nummer die anderen
				// Möglichkeiten, je mit dem Satz, wann sie gilt; nennt zoll.agency keine übliche, nur diese
				'andere'        => __( 'Andere Möglichkeiten:', 'zoll-agency' ),
				'jeNach'        => __( 'Welche Nummer gilt, hängt von Ihrem Produkt ab:', 'zoll-agency' ),
				// Plugin-Staging (Bernd 01.12.2026): „1 Nummer:“ als Überschrift verständlicher
				'eins'          => __( 'Passende Warennummer:', 'zoll-agency' ),
				/* translators: %d: Zahl der Warennummern */
				'mehrere'       => __( '%d passende Warennummern:', 'zoll-agency' ),
				/* translators: %d: Zahl der Nummern unter einer Position */
				'inPosition'    => __( '(%d Nummern)', 'zoll-agency' ),
				/* translators: %d: Jahr des Zolltarifs */
				'quelle'        => __( 'Quelle: Zolltarif der EU %d', 'zoll-agency' ),
				'quelleInfo'    => Zoll_Agency_Info::text( 'warennummer' ),
				// Plugin 0.1.8 (Bernd 02.12.2026: „bitte kein Beispiel“): unter der Trefferliste, wie auf zoll.agency
				'genauer'       => __( 'Passt keine der Nummern? Beschreiben Sie die Ware genauer und suchen Sie erneut.', 'zoll-agency' ),
				// Plugin-Staging (Bernd 01.12.2026): Fachbegriffe erklärt, „vZTA“ nur, wenn nötig; gilt vor dem Satz der Schnittstelle.
				// Sprache der Oberfläche (Bernd 02.12.2026): der Name der Auskunft nur im Info-Knopf
				'hinweis'       => __( 'Die Warennummer wählen Sie. Verbindlich ist nur eine schriftliche Auskunft des Zolls.', 'zoll-agency' ),
				'hinweisInfo'   => Zoll_Agency_Info::text( 'auskunft' ),
				// Plugin-Prüfung 0.1.7 (F8): „(Allgemeine Vorschrift 3 b)“ aus dem Satz von zoll.agency in den Info-Knopf
				'zusatzInfo'    => Zoll_Agency_Info::text( 'geschenkset' ),
				'info'          => __( 'Info', 'zoll-agency' ),
			)
		);
	}

	/**
	 * AJAX: POST /api/v1/werkzeuge/warennummer_suchen, mit dem Schlüssel, wenn einer eingetragen ist (KI-Suche nach
	 * Stufe, Bernd 05.12.2026). Zurück geht nur das Ergebnis als Daten (Treffer, Alternativen, Hinweis), geprüft und auf
	 * bekannte Felder beschränkt; das Skript zeigt es als Text an, ohne Links auf zoll.agency (Bernd 01.12.2026: „Es
	 * sollte eigentlich alles auf WooCommerce ablaufen“). Einzige Ausnahme: Sind die Suchen mit KI des Monats verbraucht,
	 * sagt „grenze“ das mit der Stufe und dem Weg zu mehr (Link auf die Preise). Seit Suche 0.1.8 Alternativen statt
	 * Rückfrage (Bernd 03.12.2026) keine Rückfrage und kein „art“ mehr: jede Möglichkeit hat ihren Knopf.
	 */
	public static function suchen(): void {
		check_ajax_referer( self::SUCHE, 'nonce' );
		if ( ! current_user_can( Zoll_Agency_Einstellungen::RECHT ) ) {
			wp_send_json_error( array( 'text' => __( 'Keine Berechtigung: Das dürfen nur Benutzer, die WooCommerce verwalten (Shop-Manager oder Administrator).', 'zoll-agency' ) ), 403 );
		}
		if ( ! Zoll_Agency_Einstellungen::werkzeuge_an() ) {
			wp_send_json_error( array( 'text' => __( 'Die Warennummernsuche ist ausgeschaltet. Einschalten unter WooCommerce › Einstellungen › Zoll.Agency › Warennummernsuche.', 'zoll-agency' ) ), 400 );
		}
		$suchtext = isset( $_POST['suchtext'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['suchtext'] ) ) ) : '';
		if ( '' === $suchtext ) {
			wp_send_json_error( array( 'text' => __( 'Bitte beschreiben Sie die Ware im Suchfeld, etwa „Kaffeetasse aus Porzellan“.', 'zoll-agency' ) ), 400 );
		}
		$eingabe = array( 'suchtext' => self::kuerzen( $suchtext, self::SUCHTEXT_HOECHSTENS ) ); // Plugin 0.1.8: bis 300 Zeichen
		$a = Zoll_Agency_Api::werkzeug( 'warennummer_suchen', $eingabe );
		if ( '' !== $a['fehler'] || ! is_array( $a['json'] ) || ! isset( $a['json']['ergebnis'] ) || ! is_array( $a['json']['ergebnis'] ) ) {
			wp_send_json_error( array( 'text' => '' !== $a['fehler'] ? $a['fehler'] : __( 'Die Suche ist fehlgeschlagen.', 'zoll-agency' ) ), 502 );
		}
		$ergebnis = self::ergebnis( $a['json']['ergebnis'] );
		// Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026): wie viele Suchen mit KI noch bleiben, aus dieser Antwort
		$ki = self::ki_anzeige( self::ki_merken( $a['json']['ki_suchen'] ?? null, $a['json']['ki_grenze'] ?? null ) );
		// Plugin 0.1.8 zweiter Staging-Test (Bernd 06.12.2026): Hat die Suche mit KI eben nicht geantwortet und findet der
		// Wortlaut nichts, sagt das der Händler, statt „keine passende Nummer“; gemerkt wird ein solches Ergebnis nie
		$ausfall = ! empty( $a['json']['ki_ausfall'] );
		if ( $ausfall && ! $ergebnis['treffer'] ) {
			wp_send_json_error( array( 'text' => __( 'Die Suche mit KI bei zoll.agency hat eben nicht geantwortet, und nach Wörtern allein ist nichts gefunden. Bitte suchen Sie in einer Minute noch einmal.', 'zoll-agency' ) ), 502 );
		}
		// Warennummern mit Bestätigung (Bernd 05.12.2026): das Ergebnis am Produkt merken (auch für die Liste
		// „Warennummern“); „Übernehmen“ und Speichern legen damit den Nachweis mit den gezeigten Möglichkeiten an. Nicht,
		// wenn die Suchen mit KI des Monats verbraucht sind (dann nur nach Wörtern gesucht)
		$produkt = isset( $_POST['produkt'] ) ? wc_get_product( absint( $_POST['produkt'] ) ) : null;
		if ( $produkt instanceof WC_Product && current_user_can( 'edit_product', $produkt->get_id() ) && ! isset( $a['json']['ki_grenze'] ) && ! $ausfall ) {
			$produkt->update_meta_data( Zoll_Agency_Warennummern::VORSCHLAG, Zoll_Agency_Warennummern::merken( $ergebnis, self::suchtext( $produkt ), $eingabe['suchtext'] ) );
			$produkt->save_meta_data();
		}
		// Plugin-Befunde2 (A2): die Einheit der Treffer gleich merken; nach „Übernehmen“ fragt niemand mehr danach
		Zoll_Agency_Felder::einheiten_merken(
			array_map(
				static function ( $t ) {
					return array(
						'warennummer' => $t['warennummer'],
						'einheit'     => (string) $t['einheit'],
						'gueltig'     => true,
					);
				},
				array_filter(
					$ergebnis['treffer'],
					static function ( $t ) {
						return null !== $t['einheit'];
					}
				)
			)
		);
		wp_send_json_success(
			array(
				'suchtext' => $eingabe['suchtext'],
				'ergebnis' => $ergebnis,
				'grenze'   => isset( $a['json']['ki_grenze'] ) && is_array( $a['json']['ki_grenze'] ) ? self::ki_grenze( $a['json']['ki_grenze'] ) : null,
				'ki'       => $ki,
			)
		);
	}

	/**
	 * Plugin 0.1.8 Funktionstest Staging (Bernd 06.12.2026: „Noch 33 von 50 Suchen mit KI in diesem Monat“): den Stand
	 * der Suchen mit KI aus einer Antwort von zoll.agency merken (``ki_suchen`` jeder Suche bzw. GET /ki_suchen), bis
	 * zum Monatswechsel, höchstens eine Stunde (im Abo suchen andere Shops des Kontos mit). Gilt nur für dieselbe Adresse
	 * und denselben Schlüssel. Zahlen nur als Zahlen, die Meldung an der Grenze wie bei der Suche (``ki_grenze``).
	 *
	 * @param mixed $roh    ki_suchen {verbraucht, grenze, noch, je, stufe, bis, text}.
	 * @param mixed $grenze ki_grenze, wenn keine Suche mit KI mehr bleibt.
	 * @return array{noch:int,grenze:int,je:string,bis:int,meldung:?array,pruefwert:string}|null
	 */
	public static function ki_merken( $roh, $grenze = null ): ?array {
		if ( ! is_array( $roh ) || ! absint( $roh['grenze'] ?? 0 ) ) {
			return null;
		}
		$bis   = is_string( $roh['bis'] ?? null ) ? (int) strtotime( $roh['bis'] ) : 0;
		$stand = array(
			'noch'      => min( absint( $roh['grenze'] ), absint( $roh['noch'] ?? 0 ) ),
			'grenze'    => absint( $roh['grenze'] ),
			'je'        => 'konto' === ( $roh['je'] ?? '' ) ? 'konto' : 'shop',
			'bis'       => $bis,
			'meldung'   => is_array( $grenze ) ? self::ki_grenze( $grenze ) : null,
			'pruefwert' => Zoll_Agency_Api::pruefwert(),
		);
		set_transient( self::KI_MERK, $stand, $bis > time() ? min( HOUR_IN_SECONDS, $bis - time() ) : HOUR_IN_SECONDS );
		return $stand;
	}

	/**
	 * Der gemerkte Stand, wenn er noch gilt (gleiche Adresse und gleicher Schlüssel, Monat nicht vorbei), sonst null.
	 */
	public static function ki_stand(): ?array {
		$s = get_transient( self::KI_MERK );
		if ( ! is_array( $s ) || ( $s['pruefwert'] ?? '' ) !== Zoll_Agency_Api::pruefwert() || ( (int) ( $s['bis'] ?? 0 ) && (int) $s['bis'] <= time() ) ) {
			return null;
		}
		return $s;
	}

	/**
	 * Was die Zeile zeigt: „Noch 33 von 50 Suchen mit KI in diesem Monat“, oder sind sie aufgebraucht, die Meldung wie bei
	 * der Suche (``ki_grenze``: Text und Link); null ohne Stand.
	 *
	 * @param array|null $stand ``ki_merken`` bzw. ``ki_stand``.
	 * @return array{text:string,grenze:?array}|null
	 */
	public static function ki_anzeige( ?array $stand ): ?array {
		if ( ! $stand ) {
			return null;
		}
		if ( ! $stand['noch'] && is_array( $stand['meldung'] ?? null ) ) {
			return array(
				'text'   => '',
				'grenze' => $stand['meldung'],
			);
		}
		return array(
			/* translators: 1: Zahl der Suchen mit KI, die noch bleiben, 2: Suchen mit KI im Monat */
			'text'   => sprintf( __( 'Noch %1$s von %2$s Suchen mit KI in diesem Monat', 'zoll-agency' ), number_format_i18n( $stand['noch'] ), number_format_i18n( $stand['grenze'] ) ),
			'grenze' => null,
		);
	}

	/**
	 * Die Zeile neben dem Suchknopf (Reiter „Zoll“) bzw. oben in der Liste „Warennummern“; assets/ki.js füllt sie nach
	 * jeder Suche. Ohne gemerkten Stand leer, und das Skript fragt einmal nach (``ki_stand_holen``), außer zoll.agency hat
	 * eben nicht geantwortet (dann eine Stunde nicht).
	 *
	 * @param string $id    ID des Elements.
	 * @param string $name  span oder p.
	 */
	public static function ki_zeile( string $id, string $name ): string {
		$anzeige = self::ki_anzeige( self::ki_stand() );
		$holen   = ! $anzeige && ! get_transient( self::KI_MERK . '_fehler' );
		$text    = $anzeige && '' !== $anzeige['text'] ? $anzeige['text'] : '';
		$daten   = $anzeige ? ' data-ki="' . esc_attr( (string) wp_json_encode( $anzeige ) ) . '"' : '';
		return '<' . tag_escape( $name ) . ' id="' . esc_attr( $id ) . '" class="description zoll-agency-ki" aria-live="polite"' . $daten . ( $holen ? ' data-holen="1"' : '' ) . ( $anzeige ? '' : ' hidden' ) . '>' . esc_html( $text ) . '</' . tag_escape( $name ) . '>';
	}

	/**
	 * AJAX: den Stand der Suchen mit KI holen (GET /api/v1/ki_suchen), nur wenn keiner gemerkt ist. Zurück ``ki`` wie
	 * ``ki_anzeige`` (oder null).
	 */
	public static function ki_stand_holen(): void {
		check_ajax_referer( self::KI_STAND, 'nonce' );
		if ( ! current_user_can( 'edit_products' ) || ! Zoll_Agency_Einstellungen::werkzeuge_an() ) {
			wp_send_json_error( array( 'text' => '' ), 403 );
		}
		$stand = self::ki_stand();
		if ( ! $stand && ! get_transient( self::KI_MERK . '_fehler' ) ) {
			$a = Zoll_Agency_Api::ki_suchen();
			if ( '' === $a['fehler'] && is_array( $a['json'] ) ) {
				$stand = self::ki_merken( $a['json'], $a['json']['ki_grenze'] ?? null );
			} else {
				// älteres zoll.agency ohne diesen Weg oder gerade nicht erreichbar: eine Stunde nicht erneut fragen
				set_transient( self::KI_MERK . '_fehler', 1, HOUR_IN_SECONDS );
			}
		}
		wp_send_json_success( array( 'ki' => self::ki_anzeige( $stand ) ) );
	}

	/**
	 * Das Skript der Zeile (assets/ki.js) anmelden; die Skripte der Suche nennen „zoll-agency-ki“ als Abhängigkeit.
	 */
	public static function ki_skript(): void {
		if ( wp_script_is( 'zoll-agency-ki', 'registered' ) ) {
			return;
		}
		wp_register_script( 'zoll-agency-ki', ZOLL_AGENCY_URL . 'assets/ki.js', array(), ZOLL_AGENCY_VERSION, true );
		wp_localize_script(
			'zoll-agency-ki',
			'zollAgencyKi',
			array(
				'ajax'   => admin_url( 'admin-ajax.php' ),
				'aktion' => self::KI_STAND,
				'nonce'  => wp_create_nonce( self::KI_STAND ),
			)
		);
	}

	/**
	 * KI-Suche nach Stufe (Bernd 05.12.2026): die Meldung, wenn die Suchen mit KI des Monats verbraucht sind
	 * (``ki_grenze`` der Schnittstelle), in den Wörtern des Shops: welche Grenze gilt (Stufe bzw. ohne Abo), dass bis zum
	 * Monatsende nur nach Wörtern gesucht wird, und der Weg zu mehr (Abo wechseln, Preise). Zahlen und Stufe nur aus
	 * bekannten Werten; der Link geht immer auf /preise der eingetragenen Adresse, nie auf eine Adresse aus der Antwort.
	 *
	 * @param array $g ki_grenze {stufe, grenze, je, mehr_stufe, mehr_grenze}.
	 * @return array{text:string,link:string,link_text:string}|null
	 */
	public static function ki_grenze( array $g ): ?array {
		$stufen = array(
			'free'    => __( 'ohne Abo', 'zoll-agency' ),
			's'       => __( 'Abo S', 'zoll-agency' ),
			'm'       => __( 'Abo M', 'zoll-agency' ),
			'l'       => __( 'Abo L', 'zoll-agency' ),
			'agentur' => __( 'Abo Agentur', 'zoll-agency' ),
		);
		$stufe  = is_string( $g['stufe'] ?? null ) && isset( $stufen[ $g['stufe'] ] ) ? $g['stufe'] : '';
		$grenze = absint( $g['grenze'] ?? 0 );
		if ( '' === $stufe || ! $grenze ) {
			return null;
		}
		$mehr       = is_string( $g['mehr_stufe'] ?? null ) && isset( $stufen[ $g['mehr_stufe'] ] ) && 'free' !== $g['mehr_stufe'] ? $g['mehr_stufe'] : '';
		$mehr_zahl  = absint( $g['mehr_grenze'] ?? 0 );
		$wortlaut   = __( 'Bis zum Monatsende sucht zoll.agency nur nach den Wörtern im Zolltarif; die Suche geht weiter, nur ohne KI.', 'zoll-agency' );
		$preise     = array( Zoll_Agency_Api::link( '/preise' ), __( 'Abos und Preise bei zoll.agency ansehen', 'zoll-agency' ) );
		if ( 'konto' === ( $g['je'] ?? '' ) && 'free' !== $stufe ) {
			/* translators: 1: Abo, etwa „Abo S“, 2: Zahl der Suchen mit KI im Monat */
			$text = sprintf( __( 'Die Suchen mit KI für diesen Monat sind aufgebraucht: Ihr %1$s enthält %2$s Suchen mit KI im Monat, für alle verbundenen Shops zusammen.', 'zoll-agency' ), $stufen[ $stufe ], number_format_i18n( $grenze ) ) . ' ' . $wortlaut;
			if ( '' !== $mehr && $mehr_zahl ) {
				/* translators: 1: größeres Abo, etwa „Abo M“, 2: seine Suchen mit KI im Monat */
				$text .= ' ' . sprintf( __( 'Mehr Suchen mit KI hat das %1$s (%2$s im Monat). Ihr Abo wechseln Sie im Konto bei zoll.agency unter „Ihr Abo“.', 'zoll-agency' ), $stufen[ $mehr ], number_format_i18n( $mehr_zahl ) );
				return array(
					'text'      => $text,
					'link'      => Zoll_Agency_Api::link( '/konto/abo' ),
					'link_text' => __( 'Ihr Abo im Konto bei zoll.agency öffnen', 'zoll-agency' ),
				);
			}
			return array(
				'text'      => $text . ' ' . __( 'Brauchen Sie mehr, schreiben Sie uns.', 'zoll-agency' ),
				'link'      => Zoll_Agency_Api::link( '/kontakt' ),
				'link_text' => __( 'Kontakt zu zoll.agency', 'zoll-agency' ),
			);
		}
		/* translators: %s: Zahl der Suchen mit KI im Monat */
		$text = sprintf( __( 'Die Suchen mit KI für diesen Monat sind aufgebraucht: Ohne Abo sind es %s Suchen mit KI im Monat je Shop.', 'zoll-agency' ), number_format_i18n( $grenze ) ) . ' ' . $wortlaut;
		if ( '' !== $mehr && $mehr_zahl ) {
			$text .= ' ' . ( Zoll_Agency_Api::hat_schluessel()
				/* translators: 1: Abo, etwa „Abo S“, 2: seine Suchen mit KI im Monat */
				? sprintf( __( 'Mit einem Abo im Konto des eingetragenen Registrierungsschlüssels sind es mehr, im %1$s %2$s im Monat.', 'zoll-agency' ), $stufen[ $mehr ], number_format_i18n( $mehr_zahl ) )
				/* translators: 1: Abo, etwa „Abo S“, 2: seine Suchen mit KI im Monat */
				: sprintf( __( 'Mit einem Abo sind es mehr, im %1$s %2$s im Monat; tragen Sie dann Ihren Registrierungsschlüssel unter Einstellungen › Zoll.Agency ein.', 'zoll-agency' ), $stufen[ $mehr ], number_format_i18n( $mehr_zahl ) ) );
		}
		return array(
			'text'      => $text,
			'link'      => $preise[0],
			'link_text' => $preise[1],
		);
	}

	/**
	 * Das Ergebnis der Schnittstelle (Suchergebnis in /api/v1/openapi.json) auf die bekannten Felder beschränkt, Texte als
	 * reiner Text ohne Tags, Nummern nur aus Ziffern. Das Skript setzt Texte nur als textContent; deshalb zurück in Zeichen
	 * („<= 2 l“ stand sonst als „&lt;= 2 l“ da). Suche 0.1.8 Alternativen statt Rückfrage (Bernd 03.12.2026):
	 * „alternativen“ je Möglichkeit mit Satz („Falls …“) und Treffern, „ueblich“ (false: zoll.agency nennt keine übliche,
	 * jede Möglichkeit steht in den Alternativen); „treffer“ enthält alle Nummern, die übliche zuerst.
	 *
	 * @param array $e Ergebnis.
	 */
	public static function ergebnis( array $e ): array {
		$text   = static function ( $wert ): string {
			return is_scalar( $wert ) ? html_entity_decode( sanitize_text_field( (string) $wert ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) : '';
		};
		$ziffer = static function ( $wert, int $stellen ): string {
			$w = is_scalar( $wert ) ? preg_replace( '/\D/', '', (string) $wert ) : '';
			return strlen( $w ) === $stellen ? $w : '';
		};
		$liste  = static function ( $wert ): array {
			return is_array( $wert ) ? array_values( array_filter( $wert, 'is_array' ) ) : array();
		};
		$art    = in_array( $e['art'] ?? '', array( 'treffer', 'rueckfrage', 'uebersicht', 'keine' ), true ) ? $e['art'] : 'keine';
		$aus    = array(
			'art'          => $art,
			'meldung'      => $text( $e['meldung'] ?? '' ),
			'jahr'         => absint( $e['jahr'] ?? 0 ),
			'hinweis'      => $text( $e['hinweis'] ?? '' ),
			'zusatz'       => $text( $e['zusatz'] ?? '' ),
			'treffer'      => array(),
			// Suche 0.1.8 Alternativen statt Rückfrage (Bernd 03.12.2026)
			'alternativen' => array(),
			'ueblich'      => ! isset( $e['ueblich'] ) || false !== $e['ueblich'],
			'positionen'   => array(),
			'kapitel'      => array(),
		);
		$treffer = static function ( array $t ) use ( $text, $ziffer ): ?array {
			$nummer = $ziffer( $t['warennummer'] ?? '', 8 );
			if ( '' === $nummer ) {
				return null;
			}
			return array(
				'warennummer' => $nummer,
				'codenummer'  => $ziffer( $t['codenummer'] ?? '', 11 ),
				'lesbar'      => $text( $t['lesbar'] ?? '' ),
				'text'        => $text( $t['text'] ?? '' ),
				'wortlaut'    => $text( $t['wortlaut'] ?? '' ),
				'kapitel'     => $ziffer( $t['kapitel'] ?? '', 2 ),
				// Plugin-Befunde2 (A2): null, wenn zoll.agency sie nicht nennt (älterer Stand)
				'einheit'     => isset( $t['einheit'] ) && is_string( $t['einheit'] ) && preg_match( '/^[A-Z0-9_]{0,20}$/', $t['einheit'] ) ? $t['einheit'] : null,
			);
		};
		foreach ( $liste( $e['treffer'] ?? null ) as $t ) {
			$t = $treffer( $t );
			if ( null !== $t ) {
				$aus['treffer'][] = $t;
			}
		}
		foreach ( $liste( $e['alternativen'] ?? null ) as $a ) {
			$satz    = $text( $a['satz'] ?? '' );
			$liste_a = array_values( array_filter( array_map( $treffer, $liste( $a['treffer'] ?? null ) ) ) );
			if ( '' !== $satz && $liste_a ) {
				$aus['alternativen'][] = array(
					'satz'    => $satz,
					'treffer' => $liste_a,
				);
			}
		}
		foreach ( $liste( $e['positionen'] ?? null ) as $p ) {
			$nummer = $ziffer( $p['position'] ?? '', 4 );
			if ( '' !== $nummer ) {
				$aus['positionen'][] = array(
					'position' => $nummer,
					'text'     => $text( $p['text'] ?? '' ),
					'anzahl'   => absint( $p['anzahl'] ?? 0 ),
				);
			}
		}
		// Plugin-QA (Bernd 01.12.2026): als Liste in der Reihenfolge der Suche; als Objekt mit Schlüsseln „04“, „19“
		// stellte JavaScript die zahlartigen Schlüssel („19“) vor „04“ (bei „Käse“ stand Brot vor Käse)
		foreach ( $liste( $e['kapitel'] ?? null ) as $k ) {
			$nummer = $ziffer( $k['nr'] ?? '', 2 );
			if ( '' !== $nummer ) {
				$aus['kapitel'][] = array(
					'nr'   => $nummer,
					'text' => $text( $k['text'] ?? '' ),
				);
			}
		}
		return $aus;
	}
}
