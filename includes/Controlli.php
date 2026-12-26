<?php
/**
 * «Ci sta su questo hosting?»: prima di importare, confronta il backup con il sito di arrivo. Sono avvisi: non bloccano.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Controlli {

	/**
	 * @param array $manifesto manifesto del backup
	 * @param int   $byte      byte non compressi di file e database nel backup
	 * @return array elenco di array( livello => ok|attenzione|no, testo )
	 */
	public static function hosting( $manifesto, $byte ) {
		$out    = array();
		$libero = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false;
		$serve  = (int) ( $byte * 1.2 ) + 200 * 1048576;   // i file nuovi si scrivono accanto ai vecchi
		if ( $libero === false ) {
			$out[] = self::voce( 'attenzione', __( 'Free space: the hosting does not report it.', 'backmason' ) );
		} elseif ( $libero < $serve ) {
			$out[] = self::voce( 'no', sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Not enough space: about %1$s needed, %2$s free.', 'backmason' ), size_format( $serve, 1 ), size_format( $libero, 1 ) ) );
		} else {
			$out[] = self::voce( 'ok', sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Space: about %1$s needed, %2$s free.', 'backmason' ), size_format( $serve, 1 ), size_format( $libero, 1 ) ) );
		}
		$php = (string) ( $manifesto['php']['versione'] ?? '' );
		if ( $php !== '' && version_compare( self::ramo( PHP_VERSION ), self::ramo( $php ), '<' ) ) {
			$out[] = self::voce( 'attenzione', sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'PHP is older than the source one (%1$s, here %2$s): some plugins may not work.', 'backmason' ), $php, self::ramo( PHP_VERSION ) ) );
		} else {
			$out[] = self::voce( 'ok', sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'PHP %s.', 'backmason' ), self::ramo( PHP_VERSION ) ) );
		}
		global $wp_version;
		$wp = (string) ( $manifesto['wordpress']['versione'] ?? '' );
		if ( $wp !== '' && version_compare( self::ramo( $wp_version ), self::ramo( $wp ), '<' ) ) {
			$out[] = self::voce( 'attenzione', sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'The source WordPress is newer (%1$s): update this site first (%2$s).', 'backmason' ), $wp, $wp_version ) );
		}
		$memoria = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $memoria > 0 && $memoria < 128 * 1048576 ) {
			$out[] = self::voce( 'attenzione', sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Low PHP memory (%s): at least 128 MB recommended.', 'backmason' ), size_format( $memoria ) ) );
		}
		return $out;
	}

	private static function voce( $livello, $testo ) {
		return array( 'livello' => $livello, 'testo' => $testo );
	}

	/** "8.3.12" -> "8.3" */
	private static function ramo( $v ) {
		return implode( '.', array_slice( explode( '.', $v ), 0, 2 ) );
	}
}
