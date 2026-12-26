<?php
/**
 * Backmason - disinstallazione. I backup NON si cancellano: restano in wp-content/backmason/ (cartelle protette) finche'
 * non li togli tu. Si tolgono solo i lavori a meta' e i contatori dei tentativi di password.
 * Con l'SDK di Freemius la chiama il suo gancio "after_uninstall" (dopo aver avvisato il server se il sito aveva accettato);
 * senza SDK (copia di lavoro) la chiama WordPress con register_uninstall_hook.
 */
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).
// phpcs:disable WordPress.DB.DirectDatabaseQuery -- one-off cleanup on uninstall.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Disinstalla {
	public static function run() {
		$cart = Trasloco_Cartelle::trova();
		if ( $cart && is_dir( $cart['lavori'] ) ) {
			foreach ( (array) glob( $cart['lavori'] . '/*', GLOB_ONLYDIR ) as $d ) {
				// solo i lavori chiusi: di un'importazione a meta' restano i giornali e i file in attesa, per poter tornare indietro
				$l = Trasloco_Cartelle::leggi( "$d/lavoro.php" );
				if ( preg_match( '/[a-f0-9]{32}$/', $d ) && $l && empty( $l['pulizia'] ) && ! is_dir( "$d/attesa" ) &&
					( ( $l['tipo'] ?? '' ) === 'esporta' || in_array( $l['stato'] ?? '', array( 'finito', 'errore', 'scaduto' ), true ) ) ) {
					Trasloco_Cartelle::togli( $d );
				}
			}
		}

		// le credenziali del cloud non restano in giro
		$segreti = array( '.cloud.php', '.cloud-coda.php', '.token.php' );
		$opzioni = array( 'trasloco_programma', 'trasloco_programma_lavoro' );
		if ( $cart ) {
			foreach ( $segreti as $f ) {
				@unlink( $cart['backup'] . '/' . $f );
			}
		}
		foreach ( $opzioni as $o ) {
			delete_option( $o );
		}
		foreach ( array( 'trasloco_programmata', 'trasloco_programmata_continua', 'trasloco_cloud', 'trasloco_pulisci' ) as $e ) {
			wp_clear_scheduled_hook( $e );
		}

		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
			$wpdb->esc_like( '_transient_trasloco_' ) . '%', $wpdb->esc_like( '_transient_timeout_trasloco_' ) . '%' ) );
	}
}
