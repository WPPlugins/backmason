<?php
/**
 * Trasloco - lettura degli archivi .wpress di All-in-One WP Migration (formato dichiarato aperto da ServMask; codice
 * scritto da zero). Stessa interfaccia del Lettore del formato nostro: indice (costruito scorrendo le intestazioni),
 * manifesto normalizzato, pezzi di una voce con ripresa. Il crc32 si controlla anche tra un passo e l'altro: per ogni
 * pezzo si calcola il suo e si combina con quello dei pezzi prima (crc32_combine, come zlib).
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).
namespace Trasloco;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Crc {
	/** crc32 di A+B conoscendo crc32(A), crc32(B) e la lunghezza di B (algoritmo di zlib). */
	public static function combina( $crc1, $crc2, $len2 ) {
		if ( $len2 <= 0 ) {
			return $crc1;
		}
		$pari    = array_fill( 0, 32, 0 );
		$dispari = array_fill( 0, 32, 0 );
		$dispari[0] = 0xEDB88320;
		$riga = 1;
		for ( $n = 1; $n < 32; $n++ ) {
			$dispari[ $n ] = $riga;
			$riga        <<= 1;
		}
		self::quadrato( $pari, $dispari );
		self::quadrato( $dispari, $pari );
		do {
			self::quadrato( $pari, $dispari );
			if ( $len2 & 1 ) {
				$crc1 = self::per( $pari, $crc1 );
			}
			$len2 >>= 1;
			if ( $len2 === 0 ) {
				break;
			}
			self::quadrato( $dispari, $pari );
			if ( $len2 & 1 ) {
				$crc1 = self::per( $dispari, $crc1 );
			}
			$len2 >>= 1;
		} while ( $len2 !== 0 );
		return ( $crc1 ^ $crc2 ) & 0xFFFFFFFF;
	}

	private static function per( $mat, $vec ) {
		$somma = 0;
		$i     = 0;
		while ( $vec ) {
			if ( $vec & 1 ) {
				$somma ^= $mat[ $i ];
			}
			$vec >>= 1;
			$i++;
		}
		return $somma & 0xFFFFFFFF;
	}

	private static function quadrato( &$quad, $mat ) {
		for ( $n = 0; $n < 32; $n++ ) {
			$quad[ $n ] = self::per( $mat, $mat[ $n ] );
		}
	}
}

class LettoreWpress {
	const INTESTAZIONE = 4377;
	const PEZZO        = 1048576;
	const CONFIG       = array( 'package.json', 'multisite.json', 'blogs.json' );
	const MAX_CONFIG   = 16777216;
	const MAX_COMPRESSO = 16777216;
	const MAX_DECOMPRESSO = 4194304;

	private $f;
	public $dimensione;
	public $indice = array();
	public $package = null;
	public $compressione = null;
	public $fine = null;   // array( tipo v1|v2, posizione, crc dichiarato )
	private $chiave = null; // archivi cifrati: AES-256-CBC, chiave = primi 16 byte di sha1(password), come All-in-One
	const FIRMA_TESTO = '"How long do you want these messages to remain secret? I want them to remain secret for as long as men are capable of evil." - Neal Stephenson';
	const PEZZO_CIFRATO = 512000;

	public function __construct( $file, $password = null ) {
		$this->dimensione = filesize( $file );
		$this->f          = fopen( $file, 'rb' );
		if ( ! $this->f ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot open %s', 'backmason' ), $file ) );
		}
		$this->scorri();
		$this->apriCifratura( $password );
	}

	/** Archivio cifrato: serve la password giusta (controllata sulla firma del package.json) prima di leggere altro. */
	private function apriCifratura( $password ) {
		if ( ! $this->cifrato() ) {
			if ( $password !== null && $password !== '' ) {
				throw new Errore( __( 'The file is not encrypted but a password was given: refused (it may have been replaced).', 'backmason' ) );
			}
			return;
		}
		if ( ! function_exists( 'openssl_decrypt' ) || ! in_array( 'AES-256-CBC', array_map( 'strtoupper', openssl_get_cipher_methods() ), true ) ) {
			throw new Errore( __( 'This server cannot decrypt the archive (the PHP openssl extension is missing).', 'backmason' ) );
		}
		if ( $password === null || $password === '' ) {
			throw new Errore( __( 'The file is encrypted: a password is required.', 'backmason' ) );
		}
		$chiave = substr( sha1( (string) $password, true ), 0, 16 );
		$firma  = base64_decode( (string) ( $this->package['EncryptedSignature'] ?? '' ), true );
		if ( ! is_string( $firma ) || strlen( $firma ) <= 16 || $this->decifra( $firma, $chiave ) !== self::FIRMA_TESTO ) {
			throw new Errore( __( 'Wrong password.', 'backmason' ) );
		}
		$this->chiave = $chiave;
	}

	private function decifra( $dati, $chiave ) {
		$r = @openssl_decrypt( substr( $dati, 16 ), 'AES-256-CBC', $chiave, OPENSSL_RAW_DATA, substr( $dati, 0, 16 ) );
		return is_string( $r ) ? $r : null;
	}

	public static function campo( $b ) {
		$p = strpos( $b, "\0" );
		return trim( $p === false ? $b : substr( $b, 0, $p ) );
	}

	/** Scorre le intestazioni (senza leggere i contenuti): indice delle voci e package.json. */
	private function scorri() {
		while ( true ) {
			$pos = ftell( $this->f );
			$b   = fread( $this->f, self::INTESTAZIONE );
			if ( $b === false || strlen( $b ) < self::INTESTAZIONE ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Archive truncated at position %s: the end block is missing.', 'backmason' ), $pos ) );
			}
			if ( $b === str_repeat( "\0", self::INTESTAZIONE ) ) {
				$this->fine = array( 'v1', $pos, null, null );
				break;
			}
			if ( substr( $b, 0, 255 ) === str_repeat( "\0", 255 ) && substr( $b, 269, 4100 ) === str_repeat( "\0", 4100 ) ) {
				$crc = self::campo( substr( $b, 4369, 8 ) );
				$dim = self::campo( substr( $b, 255, 14 ) );
				if ( preg_match( '/^[0-9a-f]{8}$/i', $crc ) && ( $dim === '' || ctype_digit( $dim ) ) ) {
					$this->fine = array( 'v2', $pos, strtolower( $crc ), $dim === '' ? null : (int) $dim );
					break;
				}
			}
			$nome = self::campo( substr( $b, 0, 255 ) );
			$dim  = self::campo( substr( $b, 255, 14 ) );
			$data = self::campo( substr( $b, 269, 12 ) );
			$cart = self::campo( substr( $b, 281, 4088 ) );
			$crc  = strtolower( self::campo( substr( $b, 4369, 8 ) ) );
			if ( $nome === '' || ! ctype_digit( $dim ) || ( $crc !== '' && ! preg_match( '/^[0-9a-f]{8}$/', $crc ) ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Invalid header at position %s: this is not a .wpress archive or it is damaged.', 'backmason' ), $pos ) );
			}
			$dim = (int) $dim;
			if ( $dim > $this->dimensione - $pos - 2 * self::INTESTAZIONE ) {
				throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Invalid header at position %1$s: size %2$s goes past the end of the archive.', 'backmason' ), $pos, $dim ) );
			}
			$p = str_replace( '\\', '/', ( $cart === '' || $cart === '.' ) ? $nome : $cart . '/' . $nome );
			$this->indice[] = array( 'p' => $p, 's' => $dim, 't' => ctype_digit( $data ) ? (int) $data : 0, 'o' => $pos, 'crc' => $crc,
				'crcI' => crc32( $b ) );
			if ( $p === 'package.json' && $this->package === null ) {
				if ( $dim > self::MAX_CONFIG ) {
					throw new Errore( __( 'package.json is too large: invalid archive.', 'backmason' ) );
				}
				$this->package = json_decode( (string) fread( $this->f, $dim ), true );
				fseek( $this->f, $pos + self::INTESTAZIONE + $dim );
				continue;
			}
			fseek( $this->f, $dim, SEEK_CUR );
		}
		$dopo = $this->dimensione - $this->fine[1] - self::INTESTAZIONE;
		if ( $dopo !== 0 ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s bytes after the end block: invalid archive.', 'backmason' ), $dopo ) );
		}
		if ( $this->fine[0] === 'v2' && $this->fine[3] !== null && $this->fine[3] !== $this->fine[1] ) {
			throw new Errore( __( 'The end block declares a different size: invalid archive.', 'backmason' ) );
		}
		if ( ! is_array( $this->package ) ) {
			throw new Errore( __( 'The archive has no package.json: this is not a site export.', 'backmason' ) );
		}
		if ( ! empty( $this->package['Compression']['Enabled'] ) ) {
			$t = strtolower( (string) ( $this->package['Compression']['Type'] ?? 'gzip' ) );
			if ( $t === 'bzip2' && ! in_array( 'bzip2.*', stream_get_filters(), true ) ) {
				throw new Errore( __( 'The archive is compressed with bzip2: the PHP bz2 extension is required.', 'backmason' ) );
			}
			$this->compressione = $t === 'bzip2' ? 'bzip2' : 'gzip';
		}
	}

	public function cifrato() {
		return ! empty( $this->package['Encrypted'] );
	}

	/** Manifesto nello stesso formato del nostro. */
	public function manifesto() {
		$pk = $this->package;
		$s  = function ( $x ) { return is_string( $x ) ? $x : ''; };
		return array(
			'formato'    => 'wpress',
			'generatore' => 'All-in-One WP Migration ' . $s( $pk['Plugin']['Version'] ?? '' ),
			'sito'       => array( 'url' => $s( $pk['SiteURL'] ?? '' ), 'home' => $s( $pk['HomeURL'] ?? '' ), 'percorso' => $s( $pk['WordPress']['Absolute'] ?? '' ),
				'altri' => array_values( array_filter( array( $s( $pk['InternalSiteURL'] ?? '' ), $s( $pk['InternalHomeURL'] ?? '' ) ) ) ) ),
			'wordpress'  => array( 'versione' => $s( $pk['WordPress']['Version'] ?? '' ) ),
			'php'        => array( 'versione' => $s( $pk['PHP']['Version'] ?? '' ) ),
			'database'   => array( 'versione' => $s( $pk['Database']['Version'] ?? '' ), 'prefisso' => $s( $pk['Database']['Prefix'] ?? '' ), 'segnaposto' => 'SERVMASK_PREFIX_' ),
			'plugin'     => array_values( array_filter( (array) ( $pk['Plugins'] ?? array() ), 'is_string' ) ),
			'tema'       => array( 'template' => $s( $pk['Template'] ?? '' ), 'stylesheet' => $s( $pk['Stylesheet'] ?? '' ) ),
		);
	}

	/** Tipo di una voce: 'meta' (config), 'db' (database.sql) o 'file'. */
	public function tipo( $k ) {
		$p = $this->indice[ $k ]['p'];
		if ( in_array( $p, self::CONFIG, true ) ) {
			return 'meta';
		}
		return $p === 'database.sql' ? 'db' : 'file';
	}

	private function decomprimi( $grezzo ) {
		if ( $this->compressione === 'gzip' ) {
			$d = @gzuncompress( $grezzo, self::MAX_DECOMPRESSO );
			return is_string( $d ) ? $d : null;
		}
		$m = fopen( 'php://temp', 'w+b' );
		fwrite( $m, $grezzo );
		rewind( $m );
		if ( ! @stream_filter_append( $m, 'bzip2.decompress', STREAM_FILTER_READ ) ) {
			fclose( $m );
			return null;
		}
		$d = @stream_get_contents( $m, self::MAX_DECOMPRESSO + 1 );
		fclose( $m );
		return ( is_string( $d ) && strlen( $d ) <= self::MAX_DECOMPRESSO ) ? $d : null;
	}

	/**
	 * Pezzi di una voce dal punto indicato: genera array('dati','pos','n','crc','s') dove crc e' il crc32 (intero) dei
	 * dati letti finora e s i loro byte. Alla fine controlla il crc dichiarato.
	 */
	public function pezzi( $k, $da = null ) {
		$v     = $this->indice[ $k ];
		$inizio = $v['o'] + self::INTESTAZIONE;
		$fine  = $inizio + $v['s'];
		$pos   = $da ? $da['pos'] : $inizio;
		$crc   = $da ? $da['crc'] : 0;
		$s     = $da ? $da['s'] : 0;
		$n     = $da ? $da['n'] : 0;
		$conf  = in_array( $v['p'], self::CONFIG, true );
		while ( $pos < $fine ) {
			fseek( $this->f, $pos );   // file condiviso con altre letture: ci si riposiziona sempre
			$resto = $fine - $pos;
			if ( ( $this->compressione || $this->chiave !== null ) && ! $conf ) {
				if ( $this->compressione ) {
					if ( $resto < 4 ) {
						throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s: incomplete compressed chunk.', 'backmason' ), $v['p'] ) );
					}
					$l = unpack( 'N', (string) fread( $this->f, 4 ) )[1];
					if ( $l < 1 || $l > $resto - 4 || $l > self::MAX_COMPRESSO ) {
						throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( '%1$s: compressed chunk with an invalid length (%2$s).', 'backmason' ), $v['p'], $l ) );
					}
					$salto = 4 + $l;
				} else {
					// cifrato senza compressione: pezzi da 512000 byte (+32 di IV e riempimento), l'ultimo e' il resto
					$l     = $resto > self::PEZZO_CIFRATO ? min( self::PEZZO_CIFRATO + 32, $resto ) : $resto;
					$salto = $l;
				}
				$grezzo = fread( $this->f, $l );
				if ( strlen( $grezzo ) !== $l ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s: truncated content.', 'backmason' ), $v['p'] ) );
				}
				if ( $this->chiave !== null ) {
					$grezzo = strlen( $grezzo ) > 16 ? $this->decifra( $grezzo, $this->chiave ) : null;
					if ( $grezzo === null ) {
						throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s: encrypted chunk unreadable (wrong password or damaged archive).', 'backmason' ), $v['p'] ) );
					}
				}
				$dati = $this->compressione ? $this->decomprimi( $grezzo ) : $grezzo;
				if ( $dati === null ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s: compressed chunk unreadable or too large.', 'backmason' ), $v['p'] ) );
				}
				$pos += $salto;
			} else {
				$dati = fread( $this->f, min( self::PEZZO, $resto ) );
				if ( $dati === false || $dati === '' ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s: truncated content.', 'backmason' ), $v['p'] ) );
				}
				$pos += strlen( $dati );
			}
			$crc = Crc::combina( $crc, crc32( $dati ), strlen( $dati ) );
			$s  += strlen( $dati );
			$n++;
			yield array( 'dati' => $dati, 'pos' => $pos, 'n' => $n, 'crc' => $crc, 's' => $s );
		}
		if ( $v['crc'] !== '' && sprintf( '%08x', $crc ) !== $v['crc'] ) {
			throw new Errore( sprintf( /* translators: %1$s, %2$s, %3$s: names, numbers or messages filled in at run time. */ __( '%1$s: crc %2$s expected, %3$s computed (damaged archive).', 'backmason' ), $v['p'], $v['crc'], sprintf( '%08x', $crc ) ) );
		}
	}

	/** Controllo completo: crc di ogni voce e (v2) dell'archivio. Restituisce i problemi. */
	public function verifica() {
		$problemi = array();
		$crc_a    = 0;
		foreach ( $this->indice as $k => $v ) {
			$crc_a = Crc::combina( $crc_a, $v['crcI'], self::INTESTAZIONE );
			fseek( $this->f, $v['o'] + self::INTESTAZIONE );
			$resto = $v['s'];
			while ( $resto > 0 ) {
				$d     = fread( $this->f, min( self::PEZZO, $resto ) );
				if ( $d === false || $d === '' ) {
					break;
				}
				$crc_a = Crc::combina( $crc_a, crc32( $d ), strlen( $d ) );
				$resto -= strlen( $d );
			}
			try {
				foreach ( $this->pezzi( $k ) as $p ) {
					// solo lettura
				}
			} catch ( Errore $e ) {
				$problemi[] = $e->getMessage();
			}
		}
		if ( $this->fine[0] === 'v2' && sprintf( '%08x', $crc_a ) !== $this->fine[2] ) {
			$problemi[] = __( 'the archive crc differs from the declared one', 'backmason' );
		}
		return $problemi;
	}

	public function chiudi() {
		if ( $this->f ) {
			fclose( $this->f );
			$this->f = null;
		}
	}
}
