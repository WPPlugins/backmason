<?php
/**
 * Registro leggibile: cosa e' stato fatto e com'e' andata. Sta in un file (un'importazione sostituisce il database).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Registro {
	const RIGHE = 200;

	public static function avvia() {
		add_action( 'backmason_lavoro_chiuso', array( __CLASS__, 'lavoro' ) );
	}

	private static function file() {
		return Trasloco_Cartelle::base() . '/registro.php';
	}

	public static function scrivi( $testo, $errore = false ) {
		try {
			Trasloco_Cartelle::prepara();
			$r   = self::righe();
			array_unshift( $r, array( 'quando' => time(), 'testo' => (string) $testo, 'errore' => (bool) $errore ) );
			Trasloco_Cartelle::scrivi( self::file(), array_slice( $r, 0, self::RIGHE ) );
		} catch ( Throwable $e ) {
			return;   // il registro non deve mai far fallire un lavoro
		}
	}

	/** Le righe, dalla piu' recente. */
	public static function righe() {
		return array_values( (array) Trasloco_Cartelle::leggi( self::file() ) );
	}

	/** Un lavoro e' finito o fallito. */
	public static function lavoro( $c ) {
		$cosa = ( $c['tipo'] ?? '' ) === 'importa' ? __( 'Import job', 'backmason' ) : __( 'Export job', 'backmason' );
		$file = basename( (string) ( $c['archivio'] ?? '' ) );
		if ( ( $c['stato'] ?? '' ) === 'finito' ) {
			self::scrivi( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( '%1$s succeeded: %2$s', 'backmason' ), $cosa, $file ) );
		} else {
			self::scrivi( sprintf( /* translators: %1$s, %2$s, %3$s: names, numbers or messages filled in at run time. */ __( '%1$s did not succeed: %2$s. %3$s', 'backmason' ), $cosa, $file, ( $c['errore'] ?? '' ) ), true );
		}
	}
}
