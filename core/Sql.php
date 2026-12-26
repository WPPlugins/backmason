<?php
/**
 * Trasloco - stringhe e istruzioni SQL dei dump (lettore scritto a mano: niente espressioni regolari sulle stringhe,
 * che con righe di molti MB possono fallire senza dirlo). PHP 7.4+.
 */
namespace Trasloco;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Errore extends \RuntimeException {}

class Sql {
	const MAX_ISTRUZIONE = 268435456;   // 256 MB

	/**
	 * Divide un'istruzione in pezzi fuori dalle stringhe e stringhe tra apici (escape di MySQL \x e ''). I nomi tra
	 * backtick e i commenti (# e "-- ") restano nei pezzi "fuori": un apice dentro di loro non apre una stringa (altrimenti
	 * `c'` nascondeva al filtro il resto dell'istruzione).
	 * @return array|null array( array('fuori', testo) | array('stringa', contenuto grezzo) ); null se una stringa o un
	 *                    nome non e' chiuso
	 */
	public static function pezzi( $sql ) {
		$parti = self::scomponi( $sql );
		if ( $parti === null ) {
			return null;
		}
		$pezzi = array();
		$fuori = '';
		foreach ( $parti as $p ) {
			if ( $p[0] === 'stringa' ) {
				if ( $fuori !== '' ) {
					$pezzi[] = array( 'fuori', $fuori );
					$fuori   = '';
				}
				$pezzi[] = $p;
			} else {
				$fuori .= $p[1];
			}
		}
		if ( $fuori !== '' ) {
			$pezzi[] = array( 'fuori', $fuori );
		}
		return $pezzi;
	}

	/**
	 * Come MySQL legge l'istruzione: parti 'fuori', 'stringa' (contenuto grezzo senza apici), 'nome' (con i backtick) e
	 * 'commento' (# o "-- " fino a fine riga, senza l'a capo). I commenti /* e i doppi apici restano 'fuori': ammessa()
	 * li rifiuta. null se una stringa o un nome non e' chiuso.
	 * $contenuto false: le stringhe restano vuote (per il filtro, che non le guarda: con righe di molti MB non si
	 * copiano i dati).
	 */
	public static function scomponi( $sql, $contenuto = true ) {
		$parti = array();
		$fuori = '';
		$i     = 0;
		$n     = strlen( $sql );
		while ( $i < $n ) {
			$k      = strcspn( $sql, "'`#-", $i );
			$fuori .= substr( $sql, $i, $k );
			$i     += $k;
			if ( $i >= $n ) {
				break;
			}
			$c = $sql[ $i ];
			if ( $c === '-' && ! ( $i + 1 < $n && $sql[ $i + 1 ] === '-' && ( $i + 2 >= $n || ord( $sql[ $i + 2 ] ) <= 32 ) ) ) {
				$fuori .= '-';
				$i++;
				continue;
			}
			if ( $fuori !== '' ) {
				$parti[] = array( 'fuori', $fuori );
				$fuori   = '';
			}
			if ( $c === '#' || $c === '-' ) {
				$e = strpos( $sql, "\n", $i );
				$e = $e === false ? $n : $e;
				$parti[] = array( 'commento', substr( $sql, $i, $e - $i ) );
				$i       = $e;
				continue;
			}
			if ( $c === '`' ) {
				$j = $i + 1;
				while ( true ) {
					$p = strpos( $sql, '`', $j );
					if ( $p === false ) {
						return null;
					}
					if ( $p + 1 < $n && $sql[ $p + 1 ] === '`' ) {
						$j = $p + 2;
						continue;
					}
					break;
				}
				$parti[] = array( 'nome', substr( $sql, $i, $p - $i + 1 ) );
				$i       = $p + 1;
				continue;
			}
			$q = $i;
			$j = $q + 1;
			while ( true ) {
				$j += strcspn( $sql, "\\'", $j );
				if ( $j >= $n ) {
					return null;
				}
				if ( $sql[ $j ] === '\\' ) {
					$j += 2;
					continue;
				}
				if ( $j + 1 < $n && $sql[ $j + 1 ] === "'" ) {
					$j += 2;
					continue;
				}
				break;
			}
			$parti[] = array( 'stringa', $contenuto ? substr( $sql, $q + 1, $j - $q - 1 ) : '' );
			$i       = $j + 1;
		}
		if ( $fuori !== '' ) {
			$parti[] = array( 'fuori', $fuori );
		}
		return $parti;
	}

	/** Solo commenti a riga intera e righe vuote? */
	public static function soloCommenti( $s ) {
		foreach ( explode( "\n", $s ) as $riga ) {
			$t = ltrim( $riga, " \t\r" );
			if ( $t !== '' && strncmp( $t, '--', 2 ) !== 0 && $t[0] !== '#' ) {
				return false;
			}
		}
		return true;
	}

	/** Istruzione finita: nessuna stringa aperta e termina con ; (oppure solo commenti). */
	public static function completa( $buf ) {
		if ( self::scomponi( $buf, false ) === null ) {
			return false;
		}
		return rtrim( $buf ) !== '' && substr( rtrim( $buf ), -1 ) === ';' || self::soloCommenti( $buf );
	}

	public static function sciogli( $s ) {
		if ( strpos( $s, '\\' ) === false && strpos( $s, "''" ) === false ) {
			return $s;
		}
		$out   = '';
		$n     = strlen( $s );
		$mappa = array( '0' => "\0", 'n' => "\n", 'r' => "\r", 't' => "\t", 'Z' => "\x1a", 'b' => "\x08" );
		for ( $i = 0; $i < $n; ) {
			$k    = strcspn( $s, "\\'", $i );
			$out .= substr( $s, $i, $k );
			$i   += $k;
			if ( $i >= $n ) {
				break;
			}
			if ( $s[ $i ] === '\\' && $i + 1 < $n ) {
				$c    = $s[ $i + 1 ];
				$out .= isset( $mappa[ $c ] ) ? $mappa[ $c ] : $c;
				$i   += 2;
			} elseif ( $s[ $i ] === "'" && $i + 1 < $n && $s[ $i + 1 ] === "'" ) {
				$out .= "'";
				$i   += 2;
			} else {
				$out .= $s[ $i ];
				$i++;
			}
		}
		return $out;
	}

	public static function proteggi( $s ) {
		return strtr( $s, array( '\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "\x1a" => '\\Z', "'" => "\\'", '"' => '\\"' ) );
	}

	/**
	 * La parte dopo VALUES contiene solo righe di valori letterali? (stringhe, numeri, NULL, esadecimali, _charset'...')
	 * Niente espressioni ne' funzioni (es. (SELECT ...), LOAD_FILE(), SLEEP()). $resto ha le stringhe gia' sostituite
	 * da '' (le stringhe sono comunque solo dati). Controllo a mano, senza espressioni regolari ripetute.
	 */
	public static function soloValori( $resto ) {
		$s = preg_replace( '/_[A-Za-z0-9]+\s*\'\'|[xXbB]\'\'|\'\'|\bNULL\b|\bTRUE\b|\bFALSE\b|0x[0-9A-Fa-f]+|[-+]?\d+(?:\.\d+)?(?:[eE][-+]?\d+)?|[-+]?\.\d+(?:[eE][-+]?\d+)?/i', 'L', $resto );
		if ( $s === null ) {
			return false;
		}
		$s     = preg_replace( '/\s+/', '', $s );
		$n     = strlen( $s );
		$stato = 0;   // 0 = attesa '(', 1 = attesa L, 2 = dopo L (',' o ')'), 3 = dopo ')' (',' o ';'), 4 = fine
		for ( $i = 0; $i < $n; $i++ ) {
			$c = $s[ $i ];
			if ( $stato === 0 && $c === '(' ) {
				$stato = 1;
			} elseif ( $stato === 1 && $c === 'L' ) {
				$stato = 2;
			} elseif ( $stato === 2 && $c === ',' ) {
				$stato = 1;
			} elseif ( $stato === 2 && $c === ')' ) {
				$stato = 3;
			} elseif ( $stato === 3 && $c === ',' ) {
				$stato = 0;
			} elseif ( $stato === 3 && $c === ';' ) {
				$stato = 4;
			} else {
				return false;
			}
		}
		return $stato === 4;
	}

	/**
	 * Istruzioni ammesse in un dump da importare. Tutto il resto (USE, GRANT, DROP DATABASE, viste, trigger,
	 * database.tabella, commenti eseguibili, DATA DIRECTORY, comandi \ del programma mariadb...) e' rifiutato.
	 * Con $segnaposto ogni tabella nominata deve iniziare con il segnaposto del prefisso (nessuna
	 * tabella di altri programmi nello stesso database); nelle INSERT solo valori letterali; motori di tabella comuni.
	 * @return true|string true se ammessa, altrimenti il motivo
	 */
	public static function ammessa( $sql, $segnaposto = null ) {
		// senza il contenuto delle stringhe: una riga da 50 MB non si copia
		$parti = self::scomponi( $sql, false );
		if ( $parti === null ) {
			return __( 'unterminated string or name', 'backmason' );
		}
		// $testo: stringhe ridotte a ''; $nudo: anche i nomi ridotti a `n` (per cercare parole chiave senza farsi
		// ingannare da una colonna che si chiama `select`)
		$testo = '';
		$nudo  = '';
		$testa = true;   // commenti e spazi in testa: MySQL li ignora
		foreach ( $parti as $p ) {
			if ( $testa && ( $p[0] === 'commento' || ( $p[0] === 'fuori' && trim( $p[1] ) === '' ) ) ) {
				continue;
			}
			$testa = false;
			if ( $p[0] === 'commento' ) {
				return __( 'comment inside the statement', 'backmason' );
			}
			if ( $p[0] === 'stringa' ) {
				$testo .= "''";
				$nudo  .= "''";
			} else {
				$testo .= $p[1];
				$nudo  .= $p[0] === 'nome' ? '`n`' : $p[1];
			}
		}
		unset( $parti );
		$testo = trim( $testo );
		$nudo  = trim( $nudo );
		if ( $testo === '' ) {
			return true;
		}
		if ( preg_match( '/^SET\b/i', $nudo ) ) {
			// SET e' sempre corta: solo qui serve l'istruzione com'e', stringhe comprese (commenti in testa saltati)
			$grezzo = '';
			$testa  = true;
			foreach ( self::scomponi( $sql ) as $p ) {
				if ( $testa && ( $p[0] === 'commento' || ( $p[0] === 'fuori' && trim( $p[1] ) === '' ) ) ) {
					continue;
				}
				$testa   = false;
				$grezzo .= $p[0] === 'stringa' ? "'" . $p[1] . "'" : $p[1];
			}
			return self::setAmmesso( trim( $grezzo ) );
		}
		if ( preg_match( '/\/\*|\\\\|"|\bDATA\s+DIRECTORY\b|\bINDEX\s+DIRECTORY\b/i', $testo ) ) {
			return __( 'contains /*...*/ comments, \\-commands, double quotes or DATA/INDEX DIRECTORY', 'backmason' );
		}
		// nomi database.tabella, con o senza backtick (i numeri decimali come 1.5 restano ammessi)
		if ( preg_match( '/[`A-Za-z_$]\s*\.|\.\s*[`A-Za-z_$]/', $nudo ) ) {
			return __( 'contains database.table names', 'backmason' );
		}
		if ( substr_count( $nudo, ';' ) > 1 ) {
			return __( 'several statements together', 'backmason' );
		}
		$nome = '`[A-Za-z0-9_$\-{}]{1,80}`';
		$ok   = preg_match( "/^DROP TABLE IF EXISTS $nome\s*;\s*$/i", $testo )
			|| preg_match( "/^CREATE TABLE (IF NOT EXISTS )?$nome\s*\(/i", $testo )
			|| preg_match( "/^INSERT( IGNORE)? INTO $nome\s*(\([^()]*\)\s*)?VALUES\s*\(/i", $testo )
			|| preg_match( '/^(START TRANSACTION|BEGIN|COMMIT|UNLOCK TABLES)\s*;\s*$/i', $testo )
			|| preg_match( "/^LOCK TABLES $nome WRITE\s*;\s*$/i", $testo )
			|| preg_match( "/^ALTER TABLE $nome (DISABLE|ENABLE) KEYS\s*;\s*$/i", $testo );
		if ( ! $ok ) {
			return sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'statement not allowed: %s', 'backmason' ), substr( preg_replace( '/\s+/', ' ', $testo ), 0, 80 ) );
		}
		if ( preg_match( '/^CREATE TABLE/i', $testo ) ) {
			$c = self::corpoCreate( $nudo );
			if ( $c !== true ) {
				return $c;
			}
		}
		// tabelle nominate: solo quelle del sito (segnaposto del prefisso), anche nelle chiavi esterne
		if ( $segnaposto !== null && preg_match( '/^(DROP|CREATE|INSERT|LOCK|ALTER)\b/i', $testo ) ) {
			if ( ! preg_match( '/^(?:DROP TABLE IF EXISTS|CREATE TABLE(?: IF NOT EXISTS)?|INSERT(?: IGNORE)? INTO|LOCK TABLES|ALTER TABLE)\s*`([^`]*)`/i', $testo, $m )
				|| strpos( $m[1], $segnaposto ) !== 0 ) {
				return sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'table outside the site: %s', 'backmason' ), ( isset( $m[1] ) ? $m[1] : '?' ) );
			}
			// ogni REFERENCES deve nominare la tabella tra backtick (senza, sfuggirebbe al controllo)
			if ( preg_match_all( '/\bREFERENCES\b/i', $nudo ) !== preg_match_all( '/\bREFERENCES\s*`n`/i', $nudo ) ) {
				return __( 'foreign key without a backticked table name', 'backmason' );
			}
			if ( preg_match_all( '/\bREFERENCES\s*`([^`]*)`/i', $testo, $rr ) ) {
				foreach ( $rr[1] as $r ) {
					if ( strpos( $r, $segnaposto ) !== 0 ) {
						return sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'foreign key to a table outside the site: %s', 'backmason' ), $r );
					}
				}
			}
		}
		if ( preg_match( '/^INSERT/i', $testo ) ) {
			$p = stripos( $nudo, 'VALUES' );
			if ( $p === false || ! self::soloValori( substr( $nudo, $p + 6 ) ) ) {
				return __( 'INSERT with something that is not a plain value (expressions or functions)', 'backmason' );
			}
		}
		return true;
	}

	/**
	 * CREATE TABLE (con nomi e stringhe gia' ridotti): nelle colonne niente SELECT, funzioni che leggono file o
	 * aspettano, variabili; dopo la parentesi solo opzioni della tabella da una lista bianca (motori comuni: CONNECT,
	 * FEDERATED... leggono file o server esterni; niente "... SELECT" ne' PARTITION).
	 */
	private static function corpoCreate( $nudo ) {
		$a = strpos( $nudo, '(' );
		$n = strlen( $nudo );
		$l = 0;
		$z = null;
		for ( $i = $a; $i < $n; $i++ ) {
			if ( $nudo[ $i ] === '(' ) {
				$l++;
			} elseif ( $nudo[ $i ] === ')' && --$l === 0 ) {
				$z = $i;
				break;
			}
		}
		if ( $z === null ) {
			return __( 'CREATE TABLE without a closing parenthesis', 'backmason' );
		}
		// sequenze (NEXT VALUE FOR x, NEXTVAL(x)...): toccherebbero oggetti fuori dal sito
		if ( preg_match( '/\bSELECT\b|\bLOAD_FILE\b|\bSLEEP\b|\bBENCHMARK\b|@|\b(?:NEXT|PREVIOUS)\s+VALUE\b|\b(?:NEXTVAL|LASTVAL|SETVAL)\b/i', substr( $nudo, $a, $z - $a ) ) ) {
			return __( 'CREATE TABLE with column expressions that are not allowed', 'backmason' );
		}
		$opz = '(?:ENGINE\s*=?\s*(?:InnoDB|MyISAM|Aria|MEMORY|HEAP)\b|(?:DEFAULT\s+)?(?:CHARSET|CHARACTER\s+SET)\s*=?\s*\w+|(?:DEFAULT\s+)?COLLATE\s*=?\s*\w+'
			. '|AUTO_INCREMENT\s*=?\s*\d+|ROW_FORMAT\s*=?\s*\w+|COMMENT\s*=?\s*\'\'|(?:PAGE_CHECKSUM|TRANSACTIONAL|KEY_BLOCK_SIZE|STATS_PERSISTENT'
			. '|STATS_AUTO_RECALC|STATS_SAMPLE_PAGES|PACK_KEYS|CHECKSUM|DELAY_KEY_WRITE|AVG_ROW_LENGTH|MAX_ROWS|MIN_ROWS)\s*=?\s*(?:\d+|DEFAULT)\b)';
		if ( ! preg_match( "/^(?:\s*,?\s*$opz)*\s*;?\s*$/i", substr( $nudo, $z + 1 ) ) ) {
			return sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'CREATE TABLE with options that are not allowed: %s', 'backmason' ), substr( preg_replace( '/\s+/', ' ', trim( substr( $nudo, $z + 1 ) ) ), 0, 60 ) );
		}
		return true;
	}

	/**
	 * SET: una sola voce per istruzione, con valori da liste bianche. NAMES e set di caratteri solo compatibili con
	 * ASCII (con gbk, big5, sjis... un byte \ dentro un carattere cambia il modo di leggere le stringhe); SQL_MODE senza
	 * ANSI_QUOTES e NO_BACKSLASH_ESCAPES (cambiano anche loro il modo di leggere stringhe e nomi).
	 */
	private static function setAmmesso( $s ) {
		$cs  = '(?:utf8mb4|utf8mb3|utf8|latin1|ascii|binary)';
		$col = $cs . '(?:_[A-Za-z0-9_]+)?';
		$ok  = preg_match( '/^SET\s+NAMES\s+([\'"]?)' . $cs . '\1(?:\s+COLLATE\s+([\'"]?)' . $col . '\2)?\s*;?\s*$/i', $s )
			|| preg_match( '/^SET\s+(?:FOREIGN_KEY_CHECKS|UNIQUE_CHECKS|AUTOCOMMIT)\s*=\s*[01]\s*;?\s*$/i', $s )
			|| preg_match( '/^SET\s+(?:CHARACTER_SET_CLIENT|CHARACTER_SET_RESULTS)\s*=\s*([\'"]?)' . $cs . '\1\s*;?\s*$/i', $s )
			|| preg_match( '/^SET\s+COLLATION_CONNECTION\s*=\s*([\'"]?)' . $col . '\1\s*;?\s*$/i', $s )
			|| preg_match( '/^SET\s+TIME_ZONE\s*=\s*([\'"])[+\-0-9:A-Za-z_\/]{1,64}\1\s*;?\s*$/i', $s );
		if ( ! $ok && preg_match( '/^SET\s+SQL_MODE\s*=\s*([\'"])([A-Za-z_, ]*)\1\s*;?\s*$/i', $s, $m ) ) {
			$ok = true;
			foreach ( explode( ',', strtoupper( $m[2] ) ) as $modo ) {
				if ( ! in_array( trim( $modo ), array( '', 'NO_AUTO_VALUE_ON_ZERO', 'NO_ENGINE_SUBSTITUTION', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES',
					'ERROR_FOR_DIVISION_BY_ZERO', 'NO_ZERO_DATE', 'NO_ZERO_IN_DATE', 'ONLY_FULL_GROUP_BY', 'NO_AUTO_CREATE_USER', 'TRADITIONAL',
					'ALLOW_INVALID_DATES', 'NO_DIR_IN_CREATE', 'NO_UNSIGNED_SUBTRACTION', 'PAD_CHAR_TO_FULL_LENGTH', 'REAL_AS_FLOAT',
					'SIMULTANEOUS_ASSIGNMENT', 'TIME_ROUND_FRACTIONAL' ), true ) ) {
					return sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'SQL_MODE not allowed: %s', 'backmason' ), trim( $modo ) );
				}
			}
		}
		return $ok ? true : sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'SET not allowed: %s', 'backmason' ), substr( preg_replace( '/\s+/', ' ', $s ), 0, 80 ) );
	}
}
