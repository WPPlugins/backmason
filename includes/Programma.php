<?php
/**
 * Copie programmate: WP-Cron crea il lavoro e lo porta avanti un passo alla volta, poi tiene solo le ultime N copie
 * automatiche (mai quelle manuali, mai quelle bloccate) e avvisa per email.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Programma {
	const OPZIONE  = 'trasloco_programma';
	const LAVORO   = 'trasloco_programma_lavoro';
	const INIZIO   = 'trasloco_programmata';
	const CONTINUA = 'trasloco_programmata_continua';
	const PREFISSO = 'auto-';
	const BUDGET   = 20;   // secondi di lavoro per richiesta di WP-Cron

	public static function avvia() {
		add_action( self::INIZIO, array( __CLASS__, 'inizia' ) );
		add_action( self::CONTINUA, array( __CLASS__, 'continua_lavoro' ) );
		add_filter( 'cron_schedules', array( __CLASS__, 'intervalli' ) );
		add_action( 'init', array( __CLASS__, 'prenota' ) );
	}

	public static function intervalli( $s ) {
		$s['trasloco_mensile'] = array( 'interval' => 30 * DAY_IN_SECONDS, 'display' => __( 'Every month (Backmason)', 'backmason' ) );
		if ( ! isset( $s['weekly'] ) ) {
			$s['weekly'] = array( 'interval' => WEEK_IN_SECONDS, 'display' => __( 'Every week', 'backmason' ) );
		}
		return $s;
	}

	public static function impostazioni() {
		return (array) get_option( self::OPZIONE, array() ) + array( 'frequenza' => '', 'ora' => 3, 'tieni' => 5, 'email' => '', 'sempre' => false, 'senzaMedia' => false );
	}

	/** Salva le impostazioni (gia' controllato il permesso) e rimette in calendario. */
	public static function salva( $dati ) {
		$freq = array( '', 'daily', 'weekly', 'trasloco_mensile' );
		$n    = array(
			'frequenza'  => in_array( $dati['frequenza'] ?? '', $freq, true ) ? (string) ( $dati['frequenza'] ?? '' ) : '',
			'ora'        => min( 23, max( 0, (int) ( $dati['ora'] ?? 3 ) ) ),
			'tieni'      => max( 1, (int) ( $dati['tieni'] ?? 5 ) ),
			'email'      => sanitize_email( (string) ( $dati['email'] ?? '' ) ),
			'sempre'     => ! empty( $dati['sempre'] ),
			'senzaMedia' => ! empty( $dati['senzaMedia'] ),
		);
		update_option( self::OPZIONE, $n, false );
		wp_clear_scheduled_hook( self::INIZIO );
		self::prenota();
		return $n;
	}

	/** La prossima partenza all'ora scelta (ora del sito). */
	public static function partenza( $ora, $adesso = null ) {
		$adesso = $adesso === null ? time() : $adesso;
		$g      = ( new DateTimeImmutable( '@' . $adesso ) )->setTimezone( wp_timezone() )->setTime( $ora, 0 );
		return $g->getTimestamp() > $adesso ? $g->getTimestamp() : $g->modify( '+1 day' )->getTimestamp();
	}

	public static function prenota() {
		$i = self::impostazioni();
		if ( $i['frequenza'] !== '' && ! wp_next_scheduled( self::INIZIO ) ) {
			wp_schedule_event( self::partenza( (int) $i['ora'] ), $i['frequenza'], self::INIZIO );
		}
	}

	public static function spegni() {
		wp_clear_scheduled_hook( self::INIZIO );
		wp_clear_scheduled_hook( self::CONTINUA );
	}

	/** Dopo il cambio dell'ora legale la partenza si rimette all'ora scelta. */
	private static function riallinea() {
		$i = self::impostazioni();
		$p = wp_next_scheduled( self::INIZIO );
		if ( ! $p || $i['frequenza'] === '' ) {
			return;
		}
		$d = (int) $i['ora'] - (int) wp_date( 'G', $p );
		if ( abs( $d ) === 1 || abs( $d ) === 23 ) {
			$d = abs( $d ) === 23 ? ( $d > 0 ? -1 : 1 ) : $d;
			wp_clear_scheduled_hook( self::INIZIO );
			wp_schedule_event( $p + $d * HOUR_IN_SECONDS, $i['frequenza'], self::INIZIO );
		}
	}

	public static function inizia() {
		self::riallinea();
		if ( self::in_corso() ) {
			self::continua_lavoro();   // quella di prima non ha finito: si porta avanti, non se ne apre un'altra
			return;
		}
		$i = self::impostazioni();
		try {
			$cart = Trasloco_Cartelle::prepara();
			if ( Trasloco_Lavori::importazione_in_corso( $cart['lavori'] ) ) {
				throw new Trasloco\Errore( __( 'An import is running: the copy is postponed to the next time.', 'backmason' ) );
			}
			$file = $cart['backup'] . '/' . self::inizio_nome() . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) ) . '.trasloco';
			$base = Trasloco_Lavori::impostazioni_wp();
			list( $id, $token ) = Trasloco_Lavori::crea( $base + array(
				'tipo'     => 'esporta',
				'archivio' => $file,
				'password' => null,
				'opzioni'  => array( 'senzaMedia' => (bool) $i['senzaMedia'], 'senzaSpam' => true, 'senzaTransient' => true, 'senzaCache' => true ),
			) );
			update_option( self::LAVORO, array( 'id' => $id, 'token' => $token, 'file' => basename( $file ) ), false );
		} catch ( Throwable $e ) {
			self::fallita( $e->getMessage() );
			return;
		}
		self::continua_lavoro();
	}

	/** Come cominciano i nomi delle copie automatiche di questo sito. */
	public static function inizio_nome() {
		// host e percorso: due installazioni sullo stesso dominio non si devono confondere nella stessa cartella del cloud
		$chi = wp_parse_url( home_url(), PHP_URL_HOST ) . '/' . wp_parse_url( home_url(), PHP_URL_PATH );
		return self::PREFISSO . trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $chi ) ), '-' ) . '-';
	}

	/** E' una copia programmata fatta da questo sito? (il nome intero, non solo l'inizio) */
	public static function mia( $nome ) {
		return (bool) preg_match( '/^' . preg_quote( self::inizio_nome(), '/' ) . '\d{8}-\d{6}-[0-9a-f]{6}\.trasloco$/', $nome );
	}

	private static function in_corso() {
		$l = get_option( self::LAVORO );
		return is_array( $l ) && ! empty( $l['id'] ) && Trasloco_Lavori::dir( $l['id'] );
	}

	/** Passi fino al budget; se non basta si riprenota tra un minuto. */
	public static function continua_lavoro() {
		$l = get_option( self::LAVORO );
		if ( ! is_array( $l ) || empty( $l['id'] ) ) {
			return;
		}
		// prenotata prima di lavorare: se l'host uccide la richiesta, il lavoro non resta fermo
		if ( ! wp_next_scheduled( self::CONTINUA ) ) {
			wp_schedule_single_event( time() + 120, self::CONTINUA );
		}
		$budget = (float) apply_filters( 'backmason_budget_programma', self::BUDGET );
		$fine   = microtime( true ) + $budget;
		do {
			$r = Trasloco_Lavori::passo( $l['id'], $l['token'], min( 5.0, $budget ) );
			if ( ! empty( $r['finito'] ) ) {
				delete_option( self::LAVORO );
				wp_clear_scheduled_hook( self::CONTINUA );
				self::riuscita( $l['file'] );
				return;
			}
			if ( isset( $r['errore'] ) ) {
				delete_option( self::LAVORO );
				wp_clear_scheduled_hook( self::CONTINUA );
				self::fallita( $r['errore'] );
				return;
			}
		} while ( empty( $r['occupato'] ) && microtime( true ) < $fine );
	}

	private static function riuscita( $file ) {
		$tolte = self::sfoltisci( (int) self::impostazioni()['tieni'] );
		Trasloco_Registro::scrivi( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Scheduled backup done: %1$s%2$s', 'backmason' ), $file, ( $tolte ? sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( ' (%s old copies removed)', 'backmason' ), $tolte ) : '' ) ) );
		do_action( 'backmason_copia_fatta', $file );
		if ( self::impostazioni()['sempre'] ) {
			self::avvisa( __( 'Backup done', 'backmason' ), sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The scheduled backup succeeded: %s', 'backmason' ), $file ) );
		}
	}

	private static function fallita( $motivo ) {
		Trasloco_Registro::scrivi( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Scheduled backup failed. %s', 'backmason' ), $motivo ), true );
		self::avvisa( __( 'Backup FAILED', 'backmason' ), sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The scheduled backup failed: %s', 'backmason' ), $motivo ) );
	}

	private static function avvisa( $oggetto, $testo ) {
		$a = self::impostazioni()['email'];
		if ( $a !== '' ) {
			wp_mail( $a, "[Backmason] $oggetto - " . wp_parse_url( home_url(), PHP_URL_HOST ), $testo );
		}
	}

	/** Tiene le ultime $tieni copie automatiche non bloccate. Restituisce quante ne ha tolte. */
	public static function sfoltisci( $tieni ) {
		$cart  = Trasloco_Cartelle::prepara();
		$tolte = 0;
		$n     = 0;
		foreach ( Trasloco_Cartelle::backup() as $b ) {   // dalla piu' recente
			if ( ! self::mia( $b['nome'] ) || $b['bloccato'] ) {
				continue;
			}
			if ( ++$n > max( 1, $tieni ) && Trasloco_Cartelle::elimina_backup( $cart['backup'] . '/' . $b['nome'] ) ) {
				$tolte++;
			}
		}
		return $tolte;
	}
}
