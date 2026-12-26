<?php
/**
 * Trasloco - connessione al database e passi finali dell'importazione dentro WordPress.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).
namespace Trasloco;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Cio' che il motore usa di una connessione. Le istruzioni che non leggono righe tornano true, anche se non toccano niente. */
abstract class Connessione {
	const NUMERO  = 1;
	const BINARIO = 2;
	const TESTO   = 3;

	public $error         = '';
	public $affected_rows = 0;
	public $insert_id     = 0;
	public $server_info   = '';

	/** false = errore; true = eseguita (anche se non tocca niente); Righe per le letture. */
	abstract public function query( $sql );

	/** L'istruzione con i valori al posto di %s (testo, tra apici) e %d (numero); %% e' un percento. */
	abstract public function prepara( $sql, ...$valori );

	abstract public function close();

	/** Tipo e set di caratteri di una colonna, come li dice il protocollo del database. */
	public static function genere( $tipo, $charset ) {
		// TINY, SHORT, LONG, INT24, LONGLONG, DECIMAL, NEWDECIMAL, FLOAT, DOUBLE, BIT
		if ( in_array( (int) $tipo, array( 1, 2, 3, 9, 8, 0, 246, 4, 5, 16 ), true ) ) {
			return self::NUMERO;
		}
		// set "binary" (63), tranne date, ore e JSON
		return (int) $charset === 63 && ! in_array( (int) $tipo, array( 7, 12, 10, 11, 13, 245, 14 ), true ) ? self::BINARIO : self::TESTO;
	}
}

/** Il risultato di una lettura. */
interface Righe {
	public function fetch_row();

	public function fetch_assoc();

	/** nome => genere, nell'ordine delle righe. */
	public function colonne();

	public function free();
}

class Db {
	/** Chi apre le connessioni: function ( array $d ): Connessione. */
	public static $apri = null;

	/** Chi apre le connessioni da ora in poi. */
	public static function usa( $funzione ) {
		self::$apri = $funzione;
	}

	/** Un nome (tabella, colonna) da mettere tra apici inversi. */
	public static function nome( $s ) {
		return str_replace( '`', '``', (string) $s );
	}

	/**
	 * $d = array( host, porta (facoltativa), socket (facoltativo), utente, password, nome ).
	 * Sugli hosting il database e' spesso su "localhost" con un socket, oppure "host:porta".
	 */
	public static function connetti( $d ) {
		return call_user_func( self::$apri, $d );
	}
}

/**
 * Ultimi passi di un'importazione fatta dal plugin: rimette mu-plugins e drop-in tenuti da parte,
 * riattiva plugin e tema del sito d'origine (solo quelli presenti e con nomi semplici) e il plugin Trasloco stesso,
 * toglie le regole di riscrittura (WordPress le rifa'). I PHP sospetti trovati in uploads non si scrivono.
 */
class Finitura {
	/**
	 * @param Connessione $db
	 * @param string  $prefisso    prefisso delle tabelle della destinazione
	 * @param array   $manifesto   manifesto normalizzato
	 * @param string  $contenuto   wp-content
	 * @param string  $trattieni   cartella con i file tenuti da parte
	 * @param string  $proprio     il plugin stesso ("backmason/backmason.php"), sempre attivo dopo l'importazione
	 * @return array avvisi
	 */
	public static function esegui( $db, $prefisso, $manifesto, $contenuto, $trattieni, $proprio ) {
		$avvisi    = array();
		$contenuto = rtrim( str_replace( '\\', '/', $contenuto ), '/' );
		$trattieni = rtrim( str_replace( '\\', '/', $trattieni ), '/' );
		// file tenuti da parte -> al loro posto
		if ( is_dir( $trattieni ) ) {
			$it = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $trattieni, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS ) );
			foreach ( $it as $f ) {
				$rel = substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $trattieni ) + 1 );
				if ( $f->isLink() || ! $f->isFile() ) {
					continue;
				}
				$origine = $f->getPathname();
				$rel     = Importatore::nomeVero( $rel );
				if ( Percorsi::sicuro( $rel ) === null ) {
					continue;
				}
				$viste = array();
				$cart  = strpos( $rel, '/' ) === false ? '' : substr( $rel, 0, strrpos( $rel, '/' ) );
				Percorsi::cartella( $contenuto, $cart, $viste );
				$dest = $contenuto . '/' . $rel;
				if ( is_link( $dest ) || is_dir( $dest ) || ! @rename( $origine, $dest ) ) {
					$avvisi[] = sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'cannot put back %s', 'backmason' ), $rel );
				}
			}
		}
		$p    = Db::nome( $prefisso );
		$nome = '/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/';
		// plugin
		$attivi = array();
		foreach ( (array) ( $manifesto['plugin'] ?? array() ) as $pl ) {
			if ( ! is_string( $pl ) ) {
				continue;
			}
			if ( $pl === 'trasloco/trasloco.php' && $proprio !== $pl ) {
				continue;   // il nome di prima di questo plugin: acceso insieme a lui sarebbe un errore fatale
			}
			$parti = explode( '/', $pl );
			$ok    = count( $parti ) <= 2 && preg_match( $nome, $parti[0] ) && ( count( $parti ) === 1 || preg_match( $nome, $parti[1] ) )
				&& substr( $pl, -4 ) === '.php' && is_file( $contenuto . '/plugins/' . $pl );
			if ( $ok ) {
				$attivi[] = $pl;
			} else {
				$avvisi[] = sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'plugin %s not reactivated (missing or invalid name)', 'backmason' ), $pl );
			}
		}
		if ( ! in_array( $proprio, $attivi, true ) ) {
			$attivi[] = $proprio;
		}
		self::opzione( $db, $p, 'active_plugins', serialize( array_values( $attivi ) ) );
		// tema
		foreach ( array( 'template', 'stylesheet' ) as $k ) {
			$t = (string) ( $manifesto['tema'][ $k ] ?? '' );
			if ( $t !== '' && preg_match( $nome, $t ) && is_dir( $contenuto . '/themes/' . $t ) ) {
				self::opzione( $db, $p, $k, $t );
			} elseif ( $t !== '' ) {
				$avvisi[] = sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'theme %s is not there', 'backmason' ), $t );
			}
		}
		$db->query( "DELETE FROM `{$p}options` WHERE option_name = 'rewrite_rules'" );
		return $avvisi;
	}

	/** L'elenco dei plugin attivi cosi' com'e' scritto nel database. */
	public static function attivi( $db, $prefisso ) {
		$p = Db::nome( $prefisso );
		$r = $db->query( "SELECT option_value FROM `{$p}options` WHERE option_name = 'active_plugins'" );
		if ( ! $r ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Could not read the active plugins: %s', 'backmason' ), $db->error ) );
		}
		$x = $r->fetch_row();
		return $x ? (string) $x[0] : serialize( array() );
	}

	public static function scriviAttivi( $db, $prefisso, $valore ) {
		self::opzione( $db, Db::nome( $prefisso ), 'active_plugins', $valore );
	}

	private static function opzione( $db, $p, $nome, $valore ) {
		if ( ! $db->query( $db->prepara( "UPDATE `{$p}options` SET option_value = %s WHERE option_name = %s", $valore, $nome ) ) ) {
			throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Updating %1$s failed: %2$s', 'backmason' ), $nome, $db->error ) );
		}
		if ( $db->affected_rows === 0 ) {
			$c = $db->query( $db->prepara( "SELECT COUNT(*) FROM `{$p}options` WHERE option_name = %s", $nome ) )->fetch_row();
			if ( (int) $c[0] === 0 ) {
				$db->query( $db->prepara( "INSERT INTO `{$p}options` (option_name, option_value, autoload) VALUES (%s, %s, 'yes')", $nome, $valore ) );
			}
		}
	}
}
