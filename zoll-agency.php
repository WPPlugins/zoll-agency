<?php
/**
 * Plugin Name:          Zoll.Agency for WooCommerce
 * Plugin URI:           https://zoll.agency/woocommerce
 * Description:          Warennummern am Produkt finden und Ausfuhranmeldungen für Bestellungen in Länder außerhalb der EU über zoll.agency vorbereiten.
 * Version:              0.1.8
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      11.3
 * Author:               Zoll.Agency
 * Author URI:           https://zoll.agency
 * License:              GPLv2 or later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          zoll-agency
 *
 * Bauplan Abo 2.6 (Bernd 01.12.2026): schlank, „wie die Anbindung an lexoffice“. Ohne Registrierungsschlüssel nur die
 * kostenlosen Werkzeuge (Warennummer suchen), mit Schlüssel der Knopf „Ausfuhranmeldung erstellen“ an der Bestellung.
 *
 * @package ZollAgency
 */

defined( 'ABSPATH' ) || exit;

define( 'ZOLL_AGENCY_VERSION', '0.1.8' );
define( 'ZOLL_AGENCY_DATEI', __FILE__ );
define( 'ZOLL_AGENCY_ORDNER', plugin_dir_path( __FILE__ ) );
define( 'ZOLL_AGENCY_URL', plugin_dir_url( __FILE__ ) );

require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-api.php';
require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-info.php';
require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-felder.php';
require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-einstellungen.php';
require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-produkt.php';
require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-bestellung.php';
require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-getraenke.php';
require_once ZOLL_AGENCY_ORDNER . 'includes/class-zoll-agency-warennummern.php';

// HPOS: Das Plugin liest und schreibt Bestellungen nur über die Objekte von WooCommerce, nie über die Tabellen.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', ZOLL_AGENCY_DATEI, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Zoll_Agency_Info::starten();
		Zoll_Agency_Einstellungen::starten();
		Zoll_Agency_Produkt::starten();
		Zoll_Agency_Bestellung::starten();
		Zoll_Agency_Getraenke::starten();
		Zoll_Agency_Warennummern::starten();
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( $links ) {
		$links[] = '<a href="' . esc_url( Zoll_Agency_Einstellungen::adresse_der_seite() ) . '">' . esc_html__( 'Einstellungen', 'zoll-agency' ) . '</a>';
		return $links;
	}
);
