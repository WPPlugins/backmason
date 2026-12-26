<?php
/**
 * Trasloco - il formato dei file (specifica: progetto\FORMATO.md). Scrittura e lettura a pezzi, con ripresa,
 * SHA-256 per pezzo, cifratura XChaCha20-Poly1305 con chiave Argon2id, indice in fondo. PHP 7.4+ (sodium, zlib).
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).
namespace Trasloco;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Archivio {
	const FIRMA        = 'TRASLOCO';
	const FIRMA_PIEDE  = 'TRASFINE';
	const VERSIONE     = 1;
	const PEZZO        = 1048576;          // dati originali per pezzo
	const MAX_SALVATO  = 1049600;          // PEZZO + margine (compressione che non conviene non si usa; cifratura +40)
	const MAX_TESTATA  = 65536;
	const MAX_INDICE   = 67108864;         // 64 MB: abbastanza per centinaia di migliaia di file, senza esaurire la memoria
	const KDF_OPS_MAX  = 4;
	const KDF_MEM_MIN  = 8388608;          // 8 MB
	const KDF_MEM_MAX  = 268435456;        // 256 MB
	const PIEDE        = 48;
	const VERIFICA     = 'TRASLOCO-OK';
	const MANIFESTO    = '__trasloco/manifest.json';
	const RISERVATI    = '__trasloco/';

	/** Estensioni gia' compresse: non si prova a comprimerle. */
	const GIA_COMPRESSI = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp4', 'mov', 'webm', 'mkv', 'avi', 'mp3', 'm4a', 'ogg', 'opus', 'flac',
		'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2', 'pdf', 'wpress', 'trasloco', 'jar', 'apk', 'docx', 'xlsx', 'pptx', 'odt' );

	public static function u32( $n ) {
		return pack( 'V', $n );
	}

	public static function leggiU32( $b ) {
		return unpack( 'V', $b )[1];
	}

	public static function u64( $n ) {
		return pack( 'V', $n & 0xFFFFFFFF ) . pack( 'V', ( $n >> 32 ) & 0xFFFFFFFF );
	}

	public static function leggiU64( $b ) {
		$p = unpack( 'Vb/Va', $b );
		return $p['b'] + ( $p['a'] << 32 );
	}

	/** Posizioni e dimensioni a 64 bit: PHP a 32 bit sbaglierebbe gli archivi oltre 2 GB. */
	public static function richiede64() {
		if ( PHP_INT_SIZE < 8 ) {
			throw new Errore( __( '64-bit PHP is required.', 'backmason' ) );
		}
	}

	/**
	 * Dati associati che legano la cifratura alla testata: firma, versione, flag "cifrato" e parametri (algoritmo, kdf,
	 * sale, ops, mem). Cambiare uno di questi rende indecifrabili verifica e indice.
	 */
	public static function legame( $c ) {
		return Archivio::FIRMA . chr( Archivio::VERSIONE ) . chr( 1 ) . json_encode( array( $c['alg'], $c['kdf'], $c['sale'], (int) $c['ops'], (int) $c['mem'] ) );
	}

	/** Parametri di cifratura dalla testata, controllati prima di calcolare la chiave: array( sale, ops, mem ). */
	public static function parametri( $c ) {
		if ( ! is_array( $c ) || ( $c['alg'] ?? '' ) !== 'xchacha20poly1305-ietf' || ( $c['kdf'] ?? '' ) !== 'argon2id13' ) {
			throw new Errore( __( 'Unsupported encryption.', 'backmason' ) );
		}
		$sale = is_string( $c['sale'] ?? null ) ? base64_decode( $c['sale'], true ) : false;
		$ops  = $c['ops'] ?? null;
		$mem  = $c['mem'] ?? null;
		if ( $sale === false || strlen( $sale ) !== SODIUM_CRYPTO_PWHASH_SALTBYTES || ! is_int( $ops ) || ! is_int( $mem )
			|| $ops < 1 || $ops > self::KDF_OPS_MAX || $mem < self::KDF_MEM_MIN || $mem > self::KDF_MEM_MAX || ! is_string( $c['verifica'] ?? null ) ) {
			throw new Errore( __( 'Invalid encryption parameters.', 'backmason' ) );
		}
		return array( $sale, $ops, $mem );
	}

	public static function chiave( $password, $sale, $ops, $mem ) {
		if ( ! function_exists( 'sodium_crypto_pwhash' ) ) {
			throw new Errore( __( 'The PHP sodium extension is required for encryption.', 'backmason' ) );
		}
		return sodium_crypto_pwhash( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, $password, $sale, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13 );
	}

	public static function cifra( $dati, $ad, $chiave ) {
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		return $nonce . sodium_crypto_aead_xchacha20poly1305_ietf_encrypt( $dati, $ad, $nonce, $chiave );
	}

	public static function decifra( $dati, $ad, $chiave ) {
		$nl = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
		if ( strlen( $dati ) < $nl + 16 ) {
			return false;
		}
		return sodium_crypto_aead_xchacha20poly1305_ietf_decrypt( substr( $dati, $nl ), $ad, substr( $dati, 0, $nl ), $chiave );
	}

	/** Percorso di una voce valido? (relativo a wp-content, oppure uno dei nomi riservati) */
	public static function percorsoValido( $p ) {
		if ( ! is_string( $p ) || $p === '' || strlen( $p ) > 4096 ) {
			return false;
		}
		if ( strpos( $p, self::RISERVATI ) === 0 ) {
			return $p === self::MANIFESTO || (bool) preg_match( '#^__trasloco/db/\d{4,6}-[A-Za-z0-9_${}\-]{1,80}\.sql$#', $p );
		}
		return Percorsi::sicuro( $p ) !== null;
	}

	public static function comprimibile( $p ) {
		$ext = strtolower( pathinfo( $p, PATHINFO_EXTENSION ) );
		return ! in_array( $ext, self::GIA_COMPRESSI, true );
	}
}

/** Controlli sui percorsi (anche per i .wpress). */
class Percorsi {
	/** Percorso relativo sicuro (niente .., assoluti, unita', caratteri o nomi vietati su Windows); null se no. */
	public static function sicuro( $rel ) {
		$rel = str_replace( '\\', '/', (string) $rel );
		if ( $rel === '' || $rel[0] === '/' || preg_match( '#^[a-zA-Z]:#', $rel ) || preg_match( '#(^|/)\.\.?(/|$)#', $rel ) ) {
			return null;
		}
		foreach ( explode( '/', $rel ) as $parte ) {
			if ( $parte === '' || preg_match( '/[<>:"|?*\x00-\x1f]/', $parte ) || preg_match( '/[ .]$/', $parte )
				|| preg_match( '/^(con|prn|aux|nul|com[1-9]|lpt[1-9])(\..*)?$/i', $parte ) ) {
				return null;
			}
		}
		return $rel;
	}

	/** Crea le cartelle sotto $base senza passare per collegamenti (symlink/junction) gia' presenti. */
	public static function cartella( $base, $rel_cartella, &$viste ) {
		$corrente = $base;
		foreach ( $rel_cartella === '' ? array() : explode( '/', $rel_cartella ) as $parte ) {
			$corrente .= '/' . $parte;
			if ( isset( $viste[ $corrente ] ) ) {
				continue;
			}
			if ( is_link( $corrente ) || ( file_exists( $corrente ) && ! is_dir( $corrente ) ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Unsafe destination path: %s is a link or a file.', 'backmason' ), $corrente ) );
			}
			if ( ! is_dir( $corrente ) && ! @mkdir( $corrente ) && ! is_dir( $corrente ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot create the folder %s', 'backmason' ), $corrente ) );
			}
			$viste[ $corrente ] = true;
		}
	}

	public static function scrivi( $o, $d ) {
		$n = strlen( $d );
		if ( $n > 0 && fwrite( $o, $d ) !== $n ) {
			throw new Errore( __( 'Write failed (disk full?).', 'backmason' ) );
		}
	}
}

/**
 * Scrittura di un archivio, a passi: lo stato (array) si salva tra un passo e l'altro e con riprendi() si continua.
 * Le voci dell'indice si accumulano in un file a parte (una riga JSON per voce) indicato nello stato.
 */
class Scrittore {
	private $f;
	private $chiave = null;
	private $stato;
	private $buffer = '';

	/** Nuovo archivio. $password null = non cifrato. */
	public static function crea( $file, $file_indice, $password = null, $generatore = 'Trasloco' ) {
		Archivio::richiede64();
		$testata = array( 'formato' => Archivio::VERSIONE, 'creato' => gmdate( 'Y-m-d\TH:i:s\Z' ), 'generatore' => $generatore );
		$chiave  = null;
		if ( $password !== null && $password !== '' ) {
			$sale    = random_bytes( SODIUM_CRYPTO_PWHASH_SALTBYTES );
			$ops     = SODIUM_CRYPTO_PWHASH_OPSLIMIT_INTERACTIVE;
			$mem     = SODIUM_CRYPTO_PWHASH_MEMLIMIT_INTERACTIVE;
			$chiave  = Archivio::chiave( $password, $sale, $ops, $mem );
			$c       = array( 'alg' => 'xchacha20poly1305-ietf', 'kdf' => 'argon2id13', 'sale' => base64_encode( $sale ), 'ops' => $ops, 'mem' => $mem );
			$c['verifica']        = base64_encode( Archivio::cifra( Archivio::VERIFICA, 'v' . Archivio::legame( $c ), $chiave ) );
			$testata['cifratura'] = $c;
		}
		$j = json_encode( $testata, JSON_UNESCAPED_SLASHES );
		$f = fopen( $file, 'w+b' );   // anche in lettura: alla chiusura l'indice si rilegge per l'impronta
		if ( ! $f ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot create %s', 'backmason' ), $file ) );
		}
		Percorsi::scrivi( $f, Archivio::FIRMA . chr( Archivio::VERSIONE ) . chr( $chiave ? 1 : 0 ) . "\0\0" . Archivio::u32( strlen( $j ) ) . $j );
		if ( file_put_contents( $file_indice, '' ) === false ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot create %s', 'backmason' ), $file_indice ) );
		}
		$s         = new self();
		$s->f      = $f;
		$s->chiave = $chiave;
		$s->stato  = array( 'file' => $file, 'indice' => $file_indice, 'lunIndice' => 0, 'pos' => ftell( $f ), 'voci' => 0, 'aperta' => null,
			'cifrato' => (bool) $chiave, 'testata' => $testata, 'chiuso' => false );
		return $s;
	}

	/**
	 * Riprende da uno stato salvato: prima controlla la password, poi accorcia l'archivio E il file dell'indice al
	 * punto salvato (un'interruzione tra la scrittura di una voce e il salvataggio dello stato non lascia voci doppie).
	 */
	public static function riprendi( $stato, $password = null ) {
		Archivio::richiede64();
		$chiave = null;
		if ( $stato['cifrato'] ) {
			$c = $stato['testata']['cifratura'];
			list( $sale, $ops, $mem ) = Archivio::parametri( $c );
			$chiave = Archivio::chiave( (string) $password, $sale, $ops, $mem );
			if ( Archivio::decifra( (string) base64_decode( $c['verifica'] ), 'v' . Archivio::legame( $c ), $chiave ) !== Archivio::VERIFICA ) {
				throw new Errore( __( 'Wrong password.', 'backmason' ) );
			}
		}
		$f = fopen( $stato['file'], 'r+b' );
		if ( ! $f ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot reopen %s', 'backmason' ), $stato['file'] ) );
		}
		if ( ! ftruncate( $f, $stato['pos'] ) || fseek( $f, $stato['pos'] ) !== 0 ) {
			throw new Errore( __( 'Could not resume the archive.', 'backmason' ) );
		}
		$fi = fopen( $stato['indice'], 'r+b' );
		if ( ! $fi || ! ftruncate( $fi, (int) ( $stato['lunIndice'] ?? 0 ) ) || ! fclose( $fi ) ) {
			throw new Errore( __( 'Could not resume the index.', 'backmason' ) );
		}
		$s         = new self();
		$s->f      = $f;
		$s->stato  = $stato;
		$s->chiave = $chiave;
		return $s;
	}

	/** Stato da salvare (scrive prima i dati in attesa). */
	public function stato() {
		$this->svuota();
		fflush( $this->f );
		$this->stato['pos'] = ftell( $this->f );
		clearstatcache( true, $this->stato['indice'] );
		$this->stato['lunIndice'] = (int) @filesize( $this->stato['indice'] );
		return $this->stato;
	}

	public function voceAperta() {
		return $this->stato['aperta'];
	}

	public function apriVoce( $p, $mtime ) {
		if ( $this->stato['aperta'] ) {
			throw new Errore( __( 'An entry is already open.', 'backmason' ) );
		}
		if ( ! Archivio::percorsoValido( $p ) ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Invalid path in the archive: %s', 'backmason' ), $p ) );
		}
		$n = $this->stato['voci'];
		$h = json_encode( array( 'p' => $p, 't' => (int) $mtime ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( $this->chiave ) {
			$h = Archivio::cifra( $h, 'h' . Archivio::u32( $n ), $this->chiave );
		}
		$o = ftell( $this->f );
		Percorsi::scrivi( $this->f, 'V' . Archivio::u32( strlen( $h ) ) . $h );
		$this->stato['aperta'] = array( 'p' => $p, 't' => (int) $mtime, 'o' => $o, 'n' => $n, 'c' => 0, 's' => 0, 'hh' => '',
			'comprimi' => Archivio::comprimibile( $p ) );
	}

	/** Aggiunge dati alla voce aperta (a pezzi da 1 MB). */
	public function scrivi( $dati ) {
		$this->buffer .= $dati;
		while ( strlen( $this->buffer ) >= Archivio::PEZZO ) {
			$this->pezzo( substr( $this->buffer, 0, Archivio::PEZZO ) );
			$this->buffer = (string) substr( $this->buffer, Archivio::PEZZO );
		}
	}

	private function svuota() {
		if ( $this->buffer !== '' ) {
			$this->pezzo( $this->buffer );
			$this->buffer = '';
		}
	}

	private function pezzo( $dati ) {
		$v    = &$this->stato['aperta'];
		$flag = 0;
		$out  = $dati;
		if ( $v['comprimi'] ) {
			$z = gzdeflate( $dati, 6 );
			if ( $z !== false && strlen( $z ) < strlen( $dati ) ) {
				$out   = $z;
				$flag |= 1;
			}
		}
		if ( $this->chiave ) {
			$out   = Archivio::cifra( $out, 'c' . Archivio::u32( $v['n'] ) . Archivio::u32( $v['c'] ), $this->chiave );
			$flag |= 2;
		}
		$h = hash( 'sha256', $out, true );
		// ogni 32 pezzi (circa 32 MB): il disco non deve scendere sotto la riserva, o il sito intero ne soffre
		if ( ( $v['c'] & 31 ) === 0 && function_exists( 'disk_free_space' ) ) {
			$d = dirname( (string) ( $this->stato['file'] ?? '' ) );
			$l = $d !== '' && $d !== '.' ? @disk_free_space( $d ) : false;
			if ( $l !== false && $l < 33554432 ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The disk is almost full (%s free): stopping before it runs out. The site has not been changed.', 'backmason' ), number_format( $l / 1048576, 0, '.', '' ) . ' MB' ) );
			}
		}
		Percorsi::scrivi( $this->f, Archivio::u32( strlen( $out ) ) . chr( $flag ) . $out . $h );
		$v['c']++;
		$v['s']  += strlen( $dati );
		$v['hh'] .= bin2hex( $h );
	}

	public function chiudiVoce() {
		$this->svuota();
		$v = $this->stato['aperta'];
		Percorsi::scrivi( $this->f, Archivio::u32( 0 ) );
		$riga = json_encode( array( 'p' => $v['p'], 's' => $v['s'], 't' => $v['t'], 'o' => $v['o'], 'c' => $v['c'],
			'h' => hash( 'sha256', hex2bin( $v['hh'] ) ) ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		// scrittura intera o errore: una riga scritta a meta' (disco quasi pieno) renderebbe il backup inservibile
		if ( file_put_contents( $this->stato['indice'], $riga . "\n", FILE_APPEND ) !== strlen( $riga ) + 1 ) {
			throw new Errore( __( 'Could not write the index.', 'backmason' ) );
		}
		$this->stato['aperta'] = null;
		$this->stato['voci']++;
	}

	/** Scrive indice e piede: l'archivio e' finito. */
	public function chiudi() {
		if ( $this->stato['aperta'] ) {
			throw new Errore( __( 'An entry is still open.', 'backmason' ) );
		}
		// l'indice e' un array JSON costruito riga per riga dal file delle voci (senza decodificarlo tutto in memoria);
		// cifrato serve intero (un solo blocco autenticato), con il limite MAX_INDICE
		clearstatcache( true, $this->stato['indice'] );
		if ( filesize( $this->stato['indice'] ) > Archivio::MAX_INDICE - 1024 ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Too many files: the index exceeds %s MB.', 'backmason' ), ( Archivio::MAX_INDICE >> 20 ) ) );
		}
		$pos_indice = ftell( $this->f );
		$fi         = fopen( $this->stato['indice'], 'rb' );
		$hash       = hash_init( 'sha256' );
		$voci       = 0;
		if ( $this->chiave ) {
			$j = '[';
			while ( ( $r = fgets( $fi ) ) !== false ) {
				if ( trim( $r ) !== '' ) {
					$j .= ( $voci++ ? ',' : '' ) . rtrim( $r, "\r\n" );
				}
			}
			$j     .= ']';
			$j      = Archivio::cifra( $j, 'i' . Archivio::legame( $this->stato['testata']['cifratura'] ), $this->chiave );
			$indice = 'I' . Archivio::u32( strlen( $j ) ) . $j;
			hash_update( $hash, $indice );
			Percorsi::scrivi( $this->f, $indice );
		} else {
			Percorsi::scrivi( $this->f, 'I' . Archivio::u32( 0 ) );   // lunghezza scritta alla fine
			$lun = 0;
			$pez = '[';
			while ( ( $r = fgets( $fi ) ) !== false ) {
				if ( trim( $r ) !== '' ) {
					$pez .= ( $voci++ ? ',' : '' ) . rtrim( $r, "\r\n" );
				}
				if ( strlen( $pez ) > 1048576 ) {
					Percorsi::scrivi( $this->f, $pez );
					$lun += strlen( $pez );
					$pez  = '';
				}
			}
			$pez .= ']';
			Percorsi::scrivi( $this->f, $pez );
			$lun += strlen( $pez );
			$fine = ftell( $this->f );
			fseek( $this->f, $pos_indice + 1 );
			Percorsi::scrivi( $this->f, Archivio::u32( $lun ) );
			// impronta dell'indice: si rilegge dal file (cosi' e' quella dei byte veri)
			fseek( $this->f, $pos_indice );
			$resto = $fine - $pos_indice;
			while ( $resto > 0 ) {
				$d = fread( $this->f, min( 1048576, $resto ) );
				if ( $d === false || $d === '' ) {
					throw new Errore( __( 'Could not read the index back.', 'backmason' ) );
				}
				hash_update( $hash, $d );
				$resto -= strlen( $d );
			}
			fseek( $this->f, $fine );
		}
		fclose( $fi );
		Percorsi::scrivi( $this->f, Archivio::FIRMA_PIEDE . Archivio::u64( $pos_indice ) . hash_final( $hash, true ) );
		if ( ! fclose( $this->f ) ) {
			throw new Errore( __( 'Could not close the archive.', 'backmason' ) );
		}
		$this->stato['chiuso'] = true;
		@unlink( $this->stato['indice'] );
		return $voci;
	}

	public function chiudiFile() {
		$s = $this->stato();
		fclose( $this->f );
		return $s;
	}
}

/** Lettura di un archivio: testata, indice (subito), voci a pezzi con controllo di ogni impronta. */
class Lettore {
	private $f;
	private $file;
	private $chiave = null;
	private $legame = '';
	public $testata;
	public $indice;
	public $dimensione;

	/**
	 * $password data = l'archivio DEVE essere cifrato: un archivio in chiaro messo al posto di uno cifrato viene
	 * rifiutato.
	 */
	public function __construct( $file, $password = null ) {
		Archivio::richiede64();
		$this->file       = $file;
		$this->dimensione = filesize( $file );
		$this->f          = fopen( $file, 'rb' );
		if ( ! $this->f ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot open %s', 'backmason' ), $file ) );
		}
		$t = fread( $this->f, 16 );
		if ( strlen( $t ) < 16 || substr( $t, 0, 8 ) !== Archivio::FIRMA ) {
			throw new Errore( __( 'This is not a Backmason file.', 'backmason' ) );
		}
		if ( ord( $t[8] ) !== Archivio::VERSIONE ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Unsupported format version: %s', 'backmason' ), ord( $t[8] ) ) );
		}
		$n = Archivio::leggiU32( substr( $t, 12, 4 ) );
		if ( $n > Archivio::MAX_TESTATA ) {
			throw new Errore( __( 'Invalid header.', 'backmason' ) );
		}
		$this->testata = json_decode( (string) fread( $this->f, $n ), true );
		if ( ! is_array( $this->testata ) ) {
			throw new Errore( __( 'Invalid header.', 'backmason' ) );
		}
		$cifrato = ( ord( $t[9] ) & 1 ) === 1;
		if ( ! $cifrato && $password !== null && $password !== '' ) {
			throw new Errore( __( 'The file is not encrypted but a password was given: refused (it may have been replaced).', 'backmason' ) );
		}
		if ( $cifrato ) {
			$c = isset( $this->testata['cifratura'] ) ? $this->testata['cifratura'] : null;
			// parametri controllati prima di calcolare la chiave (un file cattivo potrebbe chiedere memoria enorme)
			list( $sale, $ops, $mem ) = Archivio::parametri( $c );
			if ( $password === null || $password === '' ) {
				throw new Errore( __( 'The file is encrypted: a password is required.', 'backmason' ) );
			}
			$this->legame = Archivio::legame( $c );
			$this->chiave = Archivio::chiave( $password, $sale, $ops, $mem );
			if ( Archivio::decifra( (string) base64_decode( $c['verifica'] ), 'v' . $this->legame, $this->chiave ) !== Archivio::VERIFICA ) {
				throw new Errore( __( 'Wrong password.', 'backmason' ) );
			}
		}
		$this->leggiIndice();
	}

	public function cifrato() {
		return $this->chiave !== null;
	}

	private function leggiIndice() {
		if ( $this->dimensione < 16 + Archivio::PIEDE ) {
			throw new Errore( __( 'File too short: incomplete archive.', 'backmason' ) );
		}
		fseek( $this->f, $this->dimensione - Archivio::PIEDE );
		$piede = fread( $this->f, Archivio::PIEDE );
		if ( substr( $piede, 0, 8 ) !== Archivio::FIRMA_PIEDE ) {
			throw new Errore( __( 'The end of the archive is missing: the export did not finish or the file is incomplete.', 'backmason' ) );
		}
		$pos = Archivio::leggiU64( substr( $piede, 8, 8 ) );
		$lun = $this->dimensione - Archivio::PIEDE - $pos;
		if ( $pos < 16 || $lun < 5 || $lun > Archivio::MAX_INDICE ) {
			throw new Errore( __( 'Invalid index.', 'backmason' ) );
		}
		fseek( $this->f, $pos );
		$b = fread( $this->f, $lun );
		if ( strlen( $b ) !== $lun || ! hash_equals( substr( $piede, 16, 32 ), hash( 'sha256', $b, true ) ) ) {
			throw new Errore( __( 'Damaged index (checksum mismatch).', 'backmason' ) );
		}
		if ( $b[0] !== 'I' || Archivio::leggiU32( substr( $b, 1, 4 ) ) !== $lun - 5 ) {
			throw new Errore( __( 'Invalid index.', 'backmason' ) );
		}
		$j = substr( $b, 5 );
		if ( $this->chiave ) {
			$j = Archivio::decifra( $j, 'i' . $this->legame, $this->chiave );
			if ( $j === false ) {
				throw new Errore( __( 'The index cannot be decrypted (tampered file?).', 'backmason' ) );
			}
		}
		$voci = json_decode( $j, true );
		if ( ! is_array( $voci ) ) {
			throw new Errore( __( 'Invalid index.', 'backmason' ) );
		}
		$fine_dati = $pos;
		foreach ( $voci as $k => $v ) {
			if ( ! is_array( $v ) || ! Archivio::percorsoValido( $v['p'] ?? null ) || ! is_int( $v['s'] ?? null ) || $v['s'] < 0
				|| ! is_int( $v['o'] ?? null ) || $v['o'] < 16 || $v['o'] >= $fine_dati || ! is_int( $v['c'] ?? null ) || $v['c'] < 0
				|| ! preg_match( '/^[0-9a-f]{64}$/', (string) ( $v['h'] ?? '' ) ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s of the index is not valid.', 'backmason' ), $k ) );
			}
		}
		$this->indice = $voci;
	}

	/**
	 * Pezzi di una voce, dal punto indicato (per riprendere): genera array('dati', 'pos', 'n', 'hh').
	 * Alla fine controlla numero dei pezzi, impronta e dimensione della voce.
	 * @param int        $k     numero della voce nell'indice
	 * @param array|null $da    array('pos' => posizione del prossimo pezzo, 'n' => pezzi gia' letti, 'hh' => impronte, 's' => byte)
	 */
	public function pezzi( $k, $da = null ) {
		$v = $this->indice[ $k ];
		if ( $da === null ) {
			fseek( $this->f, $v['o'] );
			$t = fread( $this->f, 5 );
			if ( strlen( $t ) < 5 || $t[0] !== 'V' ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s: header not found.', 'backmason' ), $v['p'] ) );
			}
			$hl = Archivio::leggiU32( substr( $t, 1, 4 ) );
			if ( $hl > Archivio::MAX_TESTATA ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s: invalid header.', 'backmason' ), $v['p'] ) );
			}
			$h = fread( $this->f, $hl );
			if ( $this->chiave ) {
				$h = Archivio::decifra( $h, 'h' . Archivio::u32( $k ), $this->chiave );
			}
			$hj = $h === false ? null : json_decode( $h, true );
			if ( ! is_array( $hj ) || ( $hj['p'] ?? null ) !== $v['p'] ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s: header differs from the index (tampered file?).', 'backmason' ), $v['p'] ) );
			}
			$da = array( 'pos' => ftell( $this->f ), 'n' => 0, 'hh' => '', 's' => 0 );
		}
		$pos = $da['pos'];
		$n   = $da['n'];
		$hh  = $da['hh'];
		$s   = $da['s'];
		while ( true ) {
			// il file e' condiviso (es. il manifesto letto mentre si scorre un'altra voce): ci si riposiziona sempre
			fseek( $this->f, $pos );
			$l = fread( $this->f, 4 );
			if ( strlen( $l ) < 4 ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s: truncated archive.', 'backmason' ), $v['p'] ) );
			}
			$len = Archivio::leggiU32( $l );
			if ( $len === 0 ) {
				break;
			}
			if ( $len > Archivio::MAX_SALVATO || $n >= $v['c'] ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s: invalid chunk.', 'backmason' ), $v['p'] ) );
			}
			$flag = ord( (string) fread( $this->f, 1 ) );
			$dati = fread( $this->f, $len );
			$imp  = fread( $this->f, 32 );
			if ( strlen( $dati ) !== $len || strlen( $imp ) !== 32 || ! hash_equals( $imp, hash( 'sha256', $dati, true ) ) ) {
				throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Entry %1$s: chunk %2$s is damaged (checksum mismatch).', 'backmason' ), $v['p'], $n ) );
			}
			$hh .= bin2hex( $imp );
			if ( $flag & 2 ) {
				if ( ! $this->chiave ) {
					throw new Errore( __( 'Encrypted chunk in an unencrypted archive.', 'backmason' ) );
				}
				$dati = Archivio::decifra( $dati, 'c' . Archivio::u32( $k ) . Archivio::u32( $n ), $this->chiave );
				if ( $dati === false ) {
					throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Entry %1$s: chunk %2$s cannot be decrypted (tampered file?).', 'backmason' ), $v['p'], $n ) );
				}
			} elseif ( $this->chiave ) {
				throw new Errore( __( 'Unencrypted chunk in an encrypted archive (tampered file?).', 'backmason' ) );
			}
			if ( $flag & 1 ) {
				$dati = @gzinflate( $dati, Archivio::PEZZO );
				if ( $dati === false ) {
					throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Entry %1$s: chunk %2$s cannot be decompressed or is too large.', 'backmason' ), $v['p'], $n ) );
				}
			}
			if ( strlen( $dati ) > Archivio::PEZZO ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s: chunk too large.', 'backmason' ), $v['p'] ) );
			}
			$n++;
			$s  += strlen( $dati );
			$pos = $pos + 4 + 1 + $len + 32;
			yield array( 'dati' => $dati, 'pos' => $pos, 'n' => $n, 'hh' => $hh, 's' => $s );
		}
		if ( $n !== $v['c'] || hash( 'sha256', (string) hex2bin( $hh ) ) !== $v['h'] || $s !== $v['s'] ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s: incomplete or different from the index (tampered file?).', 'backmason' ), $v['p'] ) );
		}
	}

	/** Tutta una voce in memoria (solo per voci piccole, es. il manifesto). */
	public function leggiTutta( $k, $max = 16777216 ) {
		if ( $this->indice[ $k ]['s'] > $max ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Entry %s is too large.', 'backmason' ), $this->indice[ $k ]['p'] ) );
		}
		$out = '';
		foreach ( $this->pezzi( $k ) as $p ) {
			$out .= $p['dati'];
		}
		return $out;
	}

	public function trova( $p ) {
		foreach ( $this->indice as $k => $v ) {
			if ( $v['p'] === $p ) {
				return $k;
			}
		}
		return null;
	}

	/**
	 * Come verifica(), a passi: $v = array( k => voce, da => punto nella voce ). Vero quando ha controllato tutto; il primo
	 * problema e' un errore. Si riprende anche a meta' di un file.
	 */
	public function verificaPasso( &$v, $budget ) {
		$fine = microtime( true ) + $budget;
		$n    = count( $this->indice );
		if ( $n === 0 ) {
			throw new Errore( __( 'Empty archive.', 'backmason' ) );
		}
		while ( $v['k'] < $n ) {
			foreach ( $this->pezzi( $v['k'], $v['da'] ) as $p ) {
				unset( $p['dati'] );
				$v['da'] = $p;
				if ( microtime( true ) > $fine ) {
					return false;
				}
			}
			$v['k']++;
			$v['da'] = null;
		}
		return true;
	}

	/** Controlla tutte le voci (impronte di ogni pezzo); restituisce l'elenco dei problemi. */
	public function verifica() {
		$problemi = array();
		foreach ( array_keys( $this->indice ) as $k ) {
			try {
				foreach ( $this->pezzi( $k ) as $p ) {
					// solo lettura
				}
			} catch ( Errore $e ) {
				$problemi[] = $e->getMessage();
			}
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
