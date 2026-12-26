<?php
/**
 * Trasloco - un passo di un lavoro (esportazione o importazione), chiesto ad admin-ajax.php.
 *
 * Si risponde appena caricati i plugin, prima del tema: durante un'importazione i file del tema cambiano sotto i piedi
 * (e gli altri plugin vengono spenti prima di toccare i loro file, vedi Trasloco_Lavori::sospendi_plugin).
 * Autorizzazione: id del lavoro + token casuale di 32 byte dato solo a chi ha creato il lavoro. Niente nonce ne'
 * cookie: dopo lo scambio del database gli utenti sono quelli del sito importato. Solo POST.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Passo {
	const AZIONE = 'trasloco_passo';

	public static function url() {
		return admin_url( 'admin-ajax.php?action=' . self::AZIONE );
	}

	public static function avvia() {
		// $_REQUEST: e' lo stesso che usa admin-ajax.php per scegliere l'azione
		if ( wp_doing_ajax() && ( $_REQUEST['action'] ?? '' ) === self::AZIONE ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with a constant, nothing is stored or printed
			add_action( 'plugins_loaded', array( __CLASS__, 'rispondi' ), 0 );
		}
	}

	public static function rispondi() {
		nocache_headers();
		// qui siamo prima di "init": WordPress 6.7+ lo segnala come traduzione caricata presto, e l'avviso romperebbe la risposta
		add_filter( 'doing_it_wrong_trigger_error', function ( $avvisa, $funzione ) {
			return $funzione === '_load_textdomain_just_in_time' ? false : $avvisa;
		}, 10, 2 );
		header( 'X-Content-Type-Options: nosniff' );
		if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) !== 'POST' ) { // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- only compared with a constant
			wp_send_json( array( 'errore' => __( 'POST only.', 'backmason' ) ), 405 );
		}
		if ( function_exists( 'set_time_limit' ) ) {   // disabilitata da certi hosting: su PHP 8 chiamarla sarebbe un errore fatale
			@set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged
		}
		if ( function_exists( 'ignore_user_abort' ) ) {   // disabilitata da certi hosting: su PHP 8 chiamarla sarebbe un errore fatale
			@ignore_user_abort( true );   // se il browser chiude la richiesta, il passo finisce comunque e salva lo stato
		}
		$max    = (int) ini_get( 'max_execution_time' );
		$budget = $max > 0 ? max( 3.0, min( 15.0, $max * 0.4 ) ) : 15.0;
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- autorizza il token del lavoro
		$id    = isset( $_POST['id'] ) && is_string( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : '';
		$token = isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? sanitize_key( wp_unslash( $_POST['token'] ) ) : '';
		// phpcs:enable
		try {
			$r = Trasloco_Lavori::passo( $id, $token, $budget );
		} catch ( Throwable $e ) {
			$r = array( 'stato' => 'riprovare', 'errore' => $e->getMessage() );
		}
		while ( ob_get_level() ) {   // avvisi stampati da altri non devono rompere la risposta
			ob_end_clean();
		}
		$codice = isset( $r['errore'] ) && $r['errore'] === __( 'Unauthorised job.', 'backmason' ) ? 403 : 200;
		wp_send_json( $r, $codice, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
	}
}
