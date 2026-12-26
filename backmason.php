<?php
/**
 * Plugin Name:       Backmason
 * Description:       Back up, restore and move your whole WordPress site in one file. Also imports .wpress files. Scheduled and off-site copies.
 * Version:           0.4.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Hookmason
 * Author URI:        https://hookmason.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       backmason
 *
 * Dentro il codice resta il nome di lavoro (Trasloco): cambia solo quello che si vede. Il motore sta in core/; i passi
 * lunghi girano in admin-ajax.php (includes/Passo.php).
 *
 * @package Backmason
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Due pacchetti di Backmason installati insieme: ne parte uno solo.
if ( function_exists( 'backmason_fs' ) ) {
	backmason_fs()->set_basename( true, __FILE__ );
	return;
}

// Il nome di prima (ADeveloper Shuttle, cartella "trasloco") ha le stesse classi: insieme sarebbero un errore fatale.
if ( defined( 'TRASLOCO_VERSIONE' ) || in_array( 'trasloco/trasloco.php', (array) get_option( 'active_plugins', array() ), true ) ) {
	add_action( 'admin_notices', function () {
		echo '<div class="notice notice-error"><p>' . esc_html__( 'Backmason: deactivate and delete ADeveloper Shuttle, its former name.', 'backmason' ) . '</p></div>';
	} );
	return;
}

define( 'TRASLOCO_VERSIONE', '0.4.0' );
define( 'TRASLOCO_NOME', 'Backmason' );
define( 'TRASLOCO_FILE', __FILE__ );
define( 'TRASLOCO_DIR', __DIR__ );
define( 'TRASLOCO_PLUGIN', plugin_basename( __FILE__ ) );

// L'SDK di Freemius: adesione facoltativa. Senza adesione non manda i dati del sito.
if ( is_readable( __DIR__ . '/vendor/freemius/start.php' ) && ( ! is_multisite() ) ) {
	if ( ! function_exists( 'backmason_fs' ) ) {
		/**
		 * The Freemius instance.
		 *
		 * @return \Freemius
		 */
		function backmason_fs() {
			global $backmason_fs;
			if ( ! isset( $backmason_fs ) ) {
				require_once __DIR__ . '/vendor/freemius/start.php';
				$impostazioni = array(
					'id'                  => '49466',
					'slug'                => 'backmason',
					'premium_slug'        => 'backmason-premium',
					'type'                => 'plugin',
					'public_key'          => 'pk_cee70e29e2d06b74c9b9fbdc179b7',
					'is_premium'          => false,
					'premium_suffix'      => 'Pro',
					'has_premium_version' => true,
					'has_addons'          => false,
					'has_paid_plans'      => true,
					'is_org_compliant'    => true,
					'menu'                => array(
						'slug'    => 'backmason',
						'contact' => false,
						'support' => false,
						'pricing' => false,
						'parent'  => array( 'slug' => 'tools.php' ),
					),
				);
				$backmason_fs = fs_dynamic_init( $impostazioni );
			}
			return $backmason_fs;
		}
	}
	backmason_fs();
	// Nessun piano in vendita: la pagina Account non mostra la linguetta "Upgrade".
	backmason_fs()->add_filter( 'has_paid_plan_account', '__return_false' );
	// L'icona della schermata di adesione e' nostra: senza, l'SDK la chiederebbe a Freemius prima del consenso.
	backmason_fs()->add_filter( 'plugin_icon', function () {
		return __DIR__ . '/assets/icon.png';
	} );
	// La pulizia la lancia Freemius, dopo aver avvisato il suo server se il sito aveva accettato.
	backmason_fs()->add_action( 'after_uninstall', array( 'Trasloco_Disinstalla', 'run' ) );
	do_action( 'backmason_fs_loaded' );
}
require_once __DIR__ . '/includes/Testi.php';

require_once __DIR__ . '/core/trasloco.php';
require_once __DIR__ . '/includes/DbWpdb.php';
require_once __DIR__ . '/includes/Cartelle.php';
require_once __DIR__ . '/includes/Disinstalla.php';
if ( ! function_exists( 'backmason_fs' ) ) {
	register_uninstall_hook( __FILE__, array( 'Trasloco_Disinstalla', 'run' ) );
}

if ( is_multisite() ) {
	add_action( 'all_admin_notices', function () {
		if ( current_user_can( 'activate_plugins' ) ) {
			echo '<div class="notice notice-error"><p>' . esc_html__( 'Backmason does not work on multisite networks.', 'backmason' ) . '</p></div>';
		}
	} );
	return;
}

require_once __DIR__ . '/includes/Lavori.php';
require_once __DIR__ . '/includes/Passo.php';
require_once __DIR__ . '/includes/Controlli.php';
require_once __DIR__ . '/includes/Registro.php';
require_once __DIR__ . '/includes/Programma.php';
require_once __DIR__ . '/includes/Prova.php';
require_once __DIR__ . '/includes/S3.php';
require_once __DIR__ . '/includes/Ftp.php';
require_once __DIR__ . '/includes/Oauth.php';
require_once __DIR__ . '/includes/Drive.php';
require_once __DIR__ . '/includes/Cloud.php';
Trasloco_Cloud::avvia();
Trasloco_Registro::avvia();
Trasloco_Programma::avvia();
Trasloco_Passo::avvia();

if ( is_admin() ) {
	require_once __DIR__ . '/includes/Admin.php';
	Trasloco_Admin::avvia();
}

// ogni ora: lavori scaduti e file rimasti a meta'. Si riprenota se manca (un'importazione sostituisce il database).
add_action( 'trasloco_pulisci', function () {
	Trasloco_Prova::pulisci();
	$cart = Trasloco_Cartelle::trova();
	if ( $cart && is_dir( $cart['lavori'] ) ) {
		Trasloco_Lavori::pulisci( $cart['lavori'] );
	}
} );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'trasloco_pulisci' ) ) {
		wp_schedule_event( time() + 3600, 'hourly', 'trasloco_pulisci' );
	}
} );
register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'trasloco_pulisci' );
	Trasloco_Programma::spegni();
	wp_clear_scheduled_hook( Trasloco_Cloud::EVENTO );
} );
register_activation_hook( __FILE__, array( 'Trasloco_Cartelle', 'prepara' ) );
