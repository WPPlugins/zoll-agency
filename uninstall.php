<?php
/**
 * Beim Löschen des Plugins bleibt alles stehen (Bernd 01.12.2026: „ich will jetzt nicht bei jeder Installation wieder
 * alles neu eingeben“): Einstellungen samt Registrierungsschlüssel, Zollangaben an Produkten und der Stand der
 * Anmeldungen an Bestellungen. Wer das Plugin wieder installiert, ist sofort verbunden. Den Schlüssel sperrt man bei
 * Bedarf im Konto bei zoll.agency (Konto › Schlüssel); damit ist er wertlos, auch wenn er noch im Shop steht.
 *
 * Ebenso bleiben die Metafelder der Liste „Warennummern“ (Bernd 05.12.2026): der gemerkte Vorschlag
 * (``_za_warennummer_vorschlag``) und der Nachweis, wer wann welche Nummer übernommen hat (``_za_warennummer_nachweis``).
 * Der Nachweis gehört zur Warennummer im Feld; ohne ihn ließe sich nach einer Neuinstallation nicht mehr zeigen, dass
 * der Händler die Nummer bestätigt hat (Agentur-Vertrag Nr. 2.3).
 *
 * @package ZollAgency
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;
