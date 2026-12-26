<?php
/**
 * Prova di ripristino: controlla ogni file del backup (impronte) e carica il database in tabelle temporanee, che poi
 * toglie. Il sito non si tocca. Una prova alla volta; a passi, come il resto.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Prova {

	private static function dir() {
		$d = Trasloco_Cartelle::prepara()['lavori'] . '/prova';
		if ( ! is_dir( $d ) && ! @mkdir( $d, 0700, true ) && ! is_dir( $d ) ) {
			throw new Trasloco\Errore( __( 'Cannot prepare the test.', 'backmason' ) );
		}
		return $d;
	}

	/**
	 * Un passo. $id vuoto = prova nuova. Restituisce array( finito, percento, messaggio, id ) e alla fine 'riuscita'
	 * (con 'errore' se il backup non va).
	 */
	public static function passo( $nome, $password, $id = '', $budget = 20.0 ) {
		$file = Trasloco_Cartelle::file_backup( $nome );
		if ( ! $file ) {
			return array( 'finito' => true, 'riuscita' => false, 'errore' => __( 'File not found.', 'backmason' ) );
		}
		$dir = self::dir();
		$h   = @fopen( "$dir/lucchetto", 'c' );
		if ( ! $h || ! flock( $h, LOCK_EX | LOCK_NB ) ) {
			return array( 'finito' => false, 'occupato' => true, 'id' => $id );
		}
		try {
			$p = Trasloco_Cartelle::leggi( "$dir/stato.php" );
			if ( $id === '' || ! $p || ! hash_equals( (string) $p['id'], (string) $id ) || $p['nome'] !== $nome ) {
				if ( $p && $id !== '' ) {
					return array( 'finito' => true, 'riuscita' => false, 'errore' => __( 'Another test has started.', 'backmason' ) );
				}
				self::abbandona( $dir, $p );
				$p = array( 'id' => bin2hex( random_bytes( 16 ) ), 'nome' => $nome, 'fase' => 'file', 'v' => array( 'k' => 0, 'da' => null ), 'motore' => null, 'in_corso' => false, 'quando' => time() );
			}
			if ( Trasloco_Lavori::importazione_in_corso( Trasloco_Cartelle::prepara()['lavori'] ) ) {
				throw new Trasloco\Errore( __( 'An import is running: try again when it has finished.', 'backmason' ) );
			}
			if ( $p['fase'] === 'db' && $p['in_corso'] ) {   // il passo di prima e' caduto a meta': si ricomincia il database
				self::abbandona( $dir, $p );
				$p['motore'] = null;
			}
			$o = Trasloco\Origini::apri( $file, $password === '' ? null : $password );
			if ( $p['fase'] === 'file' ) {
				if ( method_exists( $o, 'verificaPasso' ) ) {
					$fatta = $o->verificaPasso( $p['v'], $budget );
					$perc  = (int) ( 60 * $p['v']['k'] / max( 1, count( $o->indice ) ) );
				} else {
					$problemi = $o->verifica();
					if ( $problemi ) {
						throw new Trasloco\Errore( implode( '; ', array_slice( (array) $problemi, 0, 3 ) ) );
					}
					$fatta = true;
					$perc  = 60;
				}
				if ( $fatta ) {
					$p['fase'] = 'db';
				}
				$r = array( 'finito' => false, 'percento' => $perc, 'messaggio' => __( 'Checking the files...', 'backmason' ), 'id' => $p['id'] );
			} else {
				$c             = Trasloco_Lavori::impostazioni_wp();
				if ( ! is_dir( "$dir/motore" ) && ! @mkdir( "$dir/motore", 0700 ) ) {   // li' il motore tiene i riporti tra i passi
					throw new Trasloco\Errore( __( 'Cannot prepare the test.', 'backmason' ) );
				}
				$p['in_corso'] = true;
				Trasloco_Cartelle::scrivi( "$dir/stato.php", $p );
				$x = new Trasloco\Importatore( $o, array(
					'contenuto' => $c['contenuto'], 'trattieni' => "$dir/attesa", 'lavoro' => "$dir/motore", 'url' => $c['url'],
					'percorso' => $c['wp'], 'prefisso' => $c['prefisso'], 'db' => $c['db'], 'salta' => array(), 'proprio' => $c['proprio'],
					'soloProva' => true,
				), $p['motore'] );
				try {
					$fatta = $x->passo( $budget );
				} finally {
					$p['motore']   = $x->stato();   // anche con un errore: serve sapere quali tabelle togliere
					$p['in_corso'] = false;
					Trasloco_Cartelle::scrivi( "$dir/stato.php", $p );
				}
				$n = max( 1, count( $p['motore']['db'] ?? array() ) );
				$r = array( 'finito' => false, 'percento' => 60 + (int) ( 39 * min( $n, $p['motore']['i'] ?? 0 ) / $n ), 'messaggio' => __( 'Database into temporary tables...', 'backmason' ), 'id' => $p['id'] );
				if ( $fatta ) {
					self::abbandona( $dir, $p );
					@unlink( "$dir/stato.php" );
					Trasloco_Registro::scrivi( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Restore test passed: %s', 'backmason' ), $nome ) );
					$r = array( 'finito' => true, 'riuscita' => true, 'percento' => 100, 'id' => $p['id'] );
				}
			}
			$o->chiudi();
			if ( empty( $r['finito'] ) ) {
				Trasloco_Cartelle::scrivi( "$dir/stato.php", $p );
			}
			return $r;
		} catch ( Throwable $e ) {
			try {
				self::abbandona( $dir, Trasloco_Cartelle::leggi( "$dir/stato.php" ) );
				@unlink( "$dir/stato.php" );
			} catch ( Throwable $e2 ) {
				return array( 'finito' => true, 'riuscita' => false, 'errore' => $e->getMessage() . ' (' . $e2->getMessage() . ')' );
			}
			Trasloco_Registro::scrivi( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Restore test failed: %1$s. %2$s', 'backmason' ), $nome, $e->getMessage() ), true );
			return array( 'finito' => true, 'riuscita' => false, 'errore' => $e->getMessage() );
		} finally {
			flock( $h, LOCK_UN );
			fclose( $h );
		}
	}

	/** Toglie le tabelle temporanee e i file di lavoro di una prova. */
	private static function abbandona( $dir, $p ) {
		if ( ! empty( $p['motore'] ) ) {
			$s         = $p['motore'];
			$s['fase'] = 'db';   // mai "fine": senza tabelle nuove si crederebbe uno scambio avvenuto
			Trasloco\Importatore::abbandona( Trasloco_Lavori::impostazioni_wp()['db'], $s );
		}
		Trasloco_Cartelle::togli( "$dir/motore" );
		Trasloco_Cartelle::togli( "$dir/attesa" );
	}

	/** Una prova lasciata a meta' da un giorno: si toglie (dal giro orario). */
	public static function pulisci() {
		$cart = Trasloco_Cartelle::trova();
		if ( ! $cart || ! is_file( $cart['lavori'] . '/prova/stato.php' ) || filemtime( $cart['lavori'] . '/prova/stato.php' ) > time() - DAY_IN_SECONDS ) {
			return;
		}
		$dir = $cart['lavori'] . '/prova';
		$h   = @fopen( "$dir/lucchetto", 'c' );
		clearstatcache();
		if ( $h && flock( $h, LOCK_EX | LOCK_NB ) && filemtime( "$dir/stato.php" ) <= time() - DAY_IN_SECONDS ) {
			self::abbandona( $dir, Trasloco_Cartelle::leggi( "$dir/stato.php" ) );
			@unlink( "$dir/stato.php" );
			flock( $h, LOCK_UN );
		}
		if ( $h ) {
			fclose( $h );
		}
	}
}
