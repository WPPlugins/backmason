<?php
/**
 * Trasloco - sostituzioni nel database: indirizzi del sito d'origine, percorso del server, prefisso delle tabelle.
 * Fuori dalle stringhe SQL si cambia solo il segnaposto del prefisso; dentro, la stringa viene sciolta (escape di
 * MySQL), cambiata e rimessa. I dati serializzati di PHP vengono percorsi pezzo per pezzo e le lunghezze s:N:"..."
 * ricalcolate, senza unserialize (nessun codice eseguito, anche per oggetti di classi che qui non esistono).
 * Gli indirizzi cambiano solo se finiscono li' (non https://esempio.it.altrosito). Le stringhe _binary restano intatte.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions.parse_url_parse_url -- the URLs are absolute, PHP 7.4+ parses them consistently.
namespace Trasloco;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sostituzioni {
	const MAX_LIVELLI = 512;

	/** @var array vecchio (minuscolo) => nuovo, per gli indirizzi */
	private $url = array();
	/** @var array vecchio => nuovo, testo semplice (prefisso, percorsi) */
	private $testo = array();
	/** @var string|null */
	private $re = null;
	/** @var string[] parole da cercare (minuscole) per decidere se guardare un'istruzione */
	private $sentinelle = array();
	/** @var array segnaposto => prefisso, fuori dalle stringhe */
	private $prefissi = array();

	public $cambiati    = 0;
	public $illeggibili = 0;

	/**
	 * @param string[] $vecchi_url  indirizzi del sito d'origine (siteurl, home...)
	 * @param string   $nuovo_url   indirizzo di destinazione ('' = indirizzi non cambiati)
	 * @param string   $vecchio_percorso cartella di WordPress d'origine ('' = non cambiata)
	 * @param string   $nuovo_percorso   cartella di WordPress di destinazione
	 * @param array    $prefissi    segnaposto => prefisso (es. '{{TRASLOCO_PREFISSO}}' => 'wp_')
	 * @param array|null $prefissi_fuori segnaposto => prefisso solo FUORI dalle stringhe (nomi delle tabelle), se diverso:
	 *                   l'importazione scrive in tabelle temporanee ma i dati (wp_user_roles...) hanno il prefisso finale
	 */
	public function __construct( $vecchi_url, $nuovo_url, $vecchio_percorso, $nuovo_percorso, $prefissi, $prefissi_fuori = null ) {
		$this->prefissi = $prefissi_fuori !== null ? $prefissi_fuori : $prefissi;
		$this->testo    = $prefissi;
		$this->aggiungiUrl( $vecchi_url, $nuovo_url );
		$vecchio_percorso = rtrim( str_replace( '\\', '/', (string) $vecchio_percorso ), '/' );
		$nuovo_percorso   = rtrim( str_replace( '\\', '/', (string) $nuovo_percorso ), '/' );
		if ( $vecchio_percorso !== '' && $nuovo_percorso !== '' && $vecchio_percorso !== $nuovo_percorso ) {
			$this->testo[ $vecchio_percorso ]                            = $nuovo_percorso;
			$this->testo[ str_replace( '/', '\\/', $vecchio_percorso ) ] = str_replace( '/', '\\/', $nuovo_percorso );
			$parti = array_filter( explode( '/', $vecchio_percorso ) );
			usort( $parti, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
			if ( $parti ) {
				$this->sentinelle[ strtolower( $parti[0] ) ] = true;
			}
		}
		foreach ( array_keys( $prefissi ) as $s ) {
			$this->sentinelle[ strtolower( $s ) ] = true;
		}
		$this->sentinelle = array_keys( $this->sentinelle );
		if ( $this->url ) {
			$chiavi = array_keys( $this->url );
			usort( $chiavi, function ( $a, $b ) { return strlen( $b ) - strlen( $a ); } );
			$alt      = implode( '|', array_map( function ( $k ) { return preg_quote( $k, '~' ); }, $chiavi ) );
			$this->re = '~(?:' . $alt . ')(?![a-z0-9-]|\.[a-z0-9])~i';
		}
	}

	/** Aggiunge le coppie vecchio->nuovo di un gruppo di indirizzi (con e senza www, schemi, barre e codifiche). */
	private function aggiungiUrl( $vecchi_url, $nuovo_url ) {
		$nuovo = rtrim( (string) $nuovo_url, '/' );
		if ( $nuovo !== '' ) {
			$n_host = preg_replace( '#^[a-z]+://#i', '', $nuovo );
			foreach ( $vecchi_url as $u ) {
				if ( ! is_string( $u ) ) {
					continue;
				}
				$h = strtolower( (string) parse_url( $u, PHP_URL_HOST ) );
				if ( $h === '' || ! preg_match( '/^[a-z0-9.-]+$/', $h ) ) {
					continue;
				}
				$path    = rtrim( (string) parse_url( $u, PHP_URL_PATH ), '/' );
				$porta   = parse_url( $u, PHP_URL_PORT );
				$hosts   = array( $h . ( $porta ? ":$porta" : '' ) );
				$hosts[] = strpos( $h, 'www.' ) === 0 ? substr( $hosts[0], 4 ) : 'www.' . $hosts[0];
				foreach ( $hosts as $hh ) {
					foreach ( array( 'https://' => $nuovo, 'http://' => $nuovo, '//' => '//' . $n_host ) as $schema => $dest ) {
						$v = $schema . $hh . $path;
						$this->url[ strtolower( $v ) ]                            = $dest;
						$this->url[ strtolower( str_replace( '/', '\\/', $v ) ) ] = str_replace( '/', '\\/', $dest );
						$this->url[ strtolower( urlencode( $v ) ) ]               = urlencode( $dest );
					}
				}
				$this->sentinelle[ preg_replace( '/^www\./', '', $h ) ] = true;
			}
		}
	}

	public function quanteCoppie() {
		return count( $this->url ) + count( $this->testo );
	}

	/** Sostituzioni su testo semplice. */
	public function testo( $v ) {
		$nuovo = $v;
		if ( $this->re !== null ) {
			$url   = $this->url;
			$nuovo = preg_replace_callback( $this->re, function ( $m ) use ( $url ) {
				return $url[ strtolower( $m[0] ) ];
			}, $nuovo );
			if ( $nuovo === null ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Replacing the addresses failed (regular expression limit, code %s).', 'backmason' ), preg_last_error() ) );
			}
		}
		if ( $this->testo ) {
			$nuovo = strtr( $nuovo, $this->testo );
		}
		if ( $nuovo !== $v ) {
			$this->cambiati++;
		}
		return $nuovo;
	}

	/** Un valore: serializzato -> percorso e lunghezze ricalcolate; sembra serializzato ma illeggibile -> intatto. */
	public function valore( $v ) {
		if ( strlen( $v ) > 3 && preg_match( '/^(?:[aOsibdNCE]:|N;)/', $v ) ) {
			$i = 0;
			$r = $this->ser( $v, $i, 0 );
			if ( $r !== null && $i === strlen( $v ) ) {
				return $r;
			}
			if ( preg_match( '/^(?:a:\d+:\{.*\}|O:\d+:".*\}|s:\d+:".*";|C:\d+:".*\})$/s', $v ) ) {
				$this->illeggibili++;
				return $v;
			}
		}
		return $this->testo( $v );
	}

	private function ser( $s, &$i, $livello ) {
		if ( $livello > self::MAX_LIVELLI || ! isset( $s[ $i ] ) ) {
			return null;
		}
		$t = $s[ $i ];
		switch ( $t ) {
			case 'N':
				if ( substr( $s, $i, 2 ) !== 'N;' ) {
					return null;
				}
				$i += 2;
				return 'N;';
			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				$fine = strpos( $s, ';', $i );
				if ( $fine === false || ! isset( $s[ $i + 1 ] ) || $s[ $i + 1 ] !== ':' || $fine - $i > 400 ) {
					return null;
				}
				$out = substr( $s, $i, $fine - $i + 1 );
				$i   = $fine + 1;
				return $out;
			case 's':
				if ( ! preg_match( '/\Gs:(\d+):"/', $s, $m, 0, $i ) ) {
					return null;
				}
				$n     = (int) $m[1];
				$start = $i + strlen( $m[0] );
				if ( substr( $s, $start + $n, 2 ) !== '";' ) {
					return null;
				}
				$val = $this->valore( substr( $s, $start, $n ) );
				$i   = $start + $n + 2;
				return 's:' . strlen( $val ) . ':"' . $val . '";';
			case 'E':
				if ( ! preg_match( '/\GE:(\d+):"/', $s, $m, 0, $i ) ) {
					return null;
				}
				$fine = $i + strlen( $m[0] ) + (int) $m[1] + 2;
				if ( substr( $s, $fine - 2, 2 ) !== '";' ) {
					return null;
				}
				$out = substr( $s, $i, $fine - $i );
				$i   = $fine;
				return $out;
			case 'a':
			case 'O':
				if ( $t === 'a' ) {
					if ( ! preg_match( '/\Ga:(\d+):\{/', $s, $m, 0, $i ) ) {
						return null;
					}
					$testa  = $m[0];
					$quanti = (int) $m[1];
				} else {
					if ( ! preg_match( '/\GO:(\d+):"/', $s, $m, 0, $i ) ) {
						return null;
					}
					$p = $i + strlen( $m[0] ) + (int) $m[1];
					if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $p ) ) {
						return null;
					}
					$testa  = substr( $s, $i, $p - $i ) . $m2[0];
					$quanti = (int) $m2[1];
				}
				if ( $quanti * 4 > strlen( $s ) - $i ) {
					return null;
				}
				$i  += strlen( $testa );
				$out = $testa;
				for ( $k = 0; $k < $quanti * 2; $k++ ) {
					$x = $this->ser( $s, $i, $livello + 1 );
					if ( $x === null ) {
						return null;
					}
					$out .= $x;
				}
				if ( ! isset( $s[ $i ] ) || $s[ $i ] !== '}' ) {
					return null;
				}
				$i++;
				return $out . '}';
			case 'C':
				if ( ! preg_match( '/\GC:(\d+):"/', $s, $m, 0, $i ) ) {
					return null;
				}
				$p = $i + strlen( $m[0] ) + (int) $m[1];
				if ( ! preg_match( '/\G":(\d+):\{/', $s, $m2, 0, $p ) ) {
					return null;
				}
				$fine = $p + strlen( $m2[0] ) + (int) $m2[1] + 1;
				if ( ! isset( $s[ $fine - 1 ] ) || $s[ $fine - 1 ] !== '}' ) {
					return null;
				}
				$out = substr( $s, $i, $fine - $i );
				$i   = $fine;
				return $out;
		}
		return null;
	}

	/** Un'istruzione SQL completa: prefisso fuori dalle stringhe, sostituzioni dentro (_binary intatte). */
	public function istruzione( $sql ) {
		$basso    = strtolower( $sql );
		$guardare = false;
		foreach ( $this->sentinelle as $x ) {
			if ( strpos( $basso, $x ) !== false ) {
				$guardare = true;
				break;
			}
		}
		if ( ! $guardare ) {
			return $sql;
		}
		$pezzi = Sql::pezzi( $sql );
		if ( $pezzi === null ) {
			throw new Errore( __( 'SQL statement with an unterminated string.', 'backmason' ) );
		}
		$out   = '';
		$prima = '';
		foreach ( $pezzi as $p ) {
			if ( $p[0] === 'fuori' ) {
				$prima = strtr( $p[1], $this->prefissi );
				$out  .= $prima;
				continue;
			}
			if ( preg_match( '/_binary\s*$/i', $prima ) ) {
				$out  .= "'" . $p[1] . "'";
				$prima = '';
				continue;
			}
			$v     = Sql::sciogli( $p[1] );
			$n     = $this->valore( $v );
			$out  .= $n === $v ? "'" . $p[1] . "'" : "'" . Sql::proteggi( $n ) . "'";
			$prima = '';
		}
		return $out;
	}
}
