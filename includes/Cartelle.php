<?php
/**
 * Trasloco - cartelle di lavoro in wp-content/backmason/: backup-<casuale>/ (i file esportati o caricati) e
 * lavori-<casuale>/<id>/ (stato dei lavori in corso). I nomi casuali sono in cartelle.php. Ogni cartella ha index.php, .htaccess e web.config che impediscono di leggerla dal web;
 * i nomi casuali proteggono anche su server che ignorano .htaccess (nginx).
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Cartelle {
	const GUARDIA = "<?php exit; ?>\n";

	/** wp-content/backmason. */
	public static function base() {
		return rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ) . '/backmason';
	}

	/** Legge un file "guardato" (<?php exit; ?> + JSON). */
	public static function leggi( $file ) {
		if ( ! is_file( $file ) ) {
			return null;
		}
		$t = (string) file_get_contents( $file );
		if ( strpos( $t, self::GUARDIA ) !== 0 ) {
			return null;
		}
		$j = json_decode( substr( $t, strlen( self::GUARDIA ) ), true );
		return is_array( $j ) ? $j : null;
	}

	public static function scrivi( $file, $dati ) {
		// il temporaneo finisce in .php come il file vero: se un'interruzione lo lascia li', il server lo esegue (e la
		// guardia esce) invece di mostrarlo come testo, anche su nginx
		$tmp = $file . '.tmp.php';
		@unlink( $file . '.tmp' );   // avanzo delle versioni fino alla 0.4.0 (nome leggibile come testo)
		$t   = self::GUARDIA . json_encode( $dati, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( file_put_contents( $tmp, $t ) !== strlen( $t ) || ! @rename( $tmp, $file ) ) {
			@unlink( $tmp );
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Writing %s failed.', 'backmason' ), $file ) );
		}
	}

	private static function proteggi( $dir ) {
		if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot create the folder %s (wp-content permissions?).', 'backmason' ), $dir ) );
		}
		// solo per chi esegue PHP (backup completi, password del database nei lavori): su un hosting condiviso gli altri
		// account non devono poter entrare, qualunque sia l'umask del server. Il server web non ne ha
		// bisogno: backup e lavori passano sempre da PHP. Non riesce se la cartella non e' nostra: si lascia com'e'.
		@chmod( $dir, 0700 );
		$file = array(
			'index.php'  => "<?php // Silence is golden.\n",
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
			'web.config' => "<?xml version=\"1.0\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $file as $n => $c ) {
			if ( ! is_file( "$dir/$n" ) ) {
				@file_put_contents( "$dir/$n", $c );
			}
		}
	}

	/** Crea (se mancano) le cartelle e restituisce array( 'backup' => percorso, 'lavori' => percorso ). */
	public static function prepara() {
		$base = self::base();
		self::proteggi( $base );
		// con un lucchetto: due prime richieste insieme non devono inventare due coppie di cartelle
		$h = fopen( "$base/cartelle.lock", 'c' );
		if ( ! $h || ! flock( $h, LOCK_EX ) ) {
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Could not lock %s.', 'backmason' ), $base ) );
		}
		try {
		$c = self::leggi( "$base/cartelle.php" );
		if ( ! $c || ! preg_match( '/^backup-[a-f0-9]{24}$/', $c['backup'] ?? '' ) || ! preg_match( '/^lavori-[a-f0-9]{24}$/', $c['lavori'] ?? '' ) ) {
			$c = array( 'backup' => 'backup-' . bin2hex( random_bytes( 12 ) ), 'lavori' => 'lavori-' . bin2hex( random_bytes( 12 ) ) );
			self::scrivi( "$base/cartelle.php", $c );
		}
		} finally {
			flock( $h, LOCK_UN );
			fclose( $h );
		}
		self::proteggi( "$base/{$c['backup']}" );
		self::proteggi( "$base/{$c['lavori']}" );
		return array( 'backup' => "$base/{$c['backup']}", 'lavori' => "$base/{$c['lavori']}" );
	}

	/** Le cartelle senza crearle. */
	public static function trova() {
		$base = self::base();
		$c    = self::leggi( "$base/cartelle.php" );
		if ( ! $c || ! preg_match( '/^backup-[a-f0-9]{24}$/', $c['backup'] ?? '' ) || ! preg_match( '/^lavori-[a-f0-9]{24}$/', $c['lavori'] ?? '' ) ) {
			return null;
		}
		return array( 'backup' => "$base/{$c['backup']}", 'lavori' => "$base/{$c['lavori']}" );
	}

	/** File di backup (.trasloco e .wpress), dal piu' recente. */
	public static function backup() {
		$c   = self::prepara();
		$out = array();
		foreach ( (array) glob( $c['backup'] . '/*' ) as $f ) {
			if ( is_file( $f ) && preg_match( '/\.(trasloco|wpress)$/i', $f ) && ! is_link( $f ) ) {
				$out[] = array( 'nome' => basename( $f ), 'byte' => filesize( $f ), 'data' => filemtime( $f ) ) + self::nota( $f );
			}
		}
		usort( $out, function ( $a, $b ) { return $b['data'] - $a['data']; } );
		return $out;
	}

	/** Nota scritta dall'utente e blocco contro la cancellazione: stanno in un file accanto al backup. */
	public static function nota( $file ) {
		$n = self::leggi( $file . '.nota.php' );
		return array( 'nota' => (string) ( $n['nota'] ?? '' ), 'bloccato' => ! empty( $n['bloccato'] ) );
	}

	public static function annota( $file, $nota, $bloccato ) {
		if ( $nota === '' && ! $bloccato ) {
			@unlink( $file . '.nota.php' );
			return;
		}
		self::scrivi( $file . '.nota.php', array( 'nota' => $nota, 'bloccato' => (bool) $bloccato ) );
	}

	/** Cancella un backup, se non e' bloccato. */
	public static function elimina_backup( $file ) {
		if ( self::nota( $file )['bloccato'] ) {
			return false;
		}
		@unlink( $file . '.nota.php' );
		return @unlink( $file );
	}

	/** Percorso di un backup dal nome (solo nomi semplici dentro la cartella dei backup). */
	public static function file_backup( $nome ) {
		if ( ! is_string( $nome ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}\.(trasloco|wpress)$/i', $nome ) ) {
			return null;
		}
		$c = self::prepara();
		$f = $c['backup'] . '/' . $nome;
		return ( is_file( $f ) && ! is_link( $f ) ) ? $f : null;
	}

	/**
	 * Caricamento a pezzi, usato dalla bacheca (chi chiama ha gia' controllato il permesso). Il pezzo e' una voce di
	 * $_FILES. Restituisce array( ricevuti ), array( fatto, nome ) o array( errore, [atteso], [riprova] ).
	 */
	public static function ricevi( $nome, $uid, $off, $pezzo, $fine ) {
		$nome = preg_replace( '/[^A-Za-z0-9._-]/', '-', $nome );
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}\.(trasloco|wpress)$/i', $nome ) ) {
			return array( 'errore' => __( 'Only .trasloco or .wpress files can be uploaded.', 'backmason' ) );
		}
		// ogni caricamento ha il suo id (due caricamenti dello stesso file non si mescolano)
		if ( ! preg_match( '/^[a-f0-9]{32}$/', $uid ) ) {
			return array( 'errore' => __( 'Upload without an identifier: reload the page.', 'backmason' ) );
		}
		$cart  = self::prepara();
		$parte = $cart['backup'] . '/carica-' . $uid . '.parte';
		// un pezzo alla volta per caricamento, chiusura compresa
		$uno = @fopen( $cart['backup'] . '/carica-' . $uid . '.lock', 'c' );
		if ( ! $uno || ! flock( $uno, LOCK_EX | LOCK_NB ) ) {
			return array( 'errore' => __( 'Another chunk of this upload is arriving: try again.', 'backmason' ), 'riprova' => true );
		}
		// la pulizia puo' averlo tolto mentre lo si prendeva: allora non protegge piu'
		if ( ( fstat( $uno )['nlink'] ?? 1 ) === 0 ) {
			fclose( $uno );
			return array( 'errore' => __( 'Upload expired: try again.', 'backmason' ), 'riprova' => true );
		}
		@touch( $cart['backup'] . '/carica-' . $uid . '.lock' );
		try {
			return self::ricevi_pezzo( $cart, $parte, $nome, $off, $pezzo, $fine );
		} finally {
			flock( $uno, LOCK_UN );
			fclose( $uno );
		}
	}

	private static function ricevi_pezzo( $cart, $parte, $nome, $off, $pezzo, $fine ) {
		// caricamento gia' chiuso (risposta persa): si ripete la stessa risposta, o si finisce la chiusura
		$fatto = substr( $parte, 0, -6 ) . '.fatto.php';
		clearstatcache();
		if ( is_file( $fatto ) ) {
			$finale = $cart['backup'] . '/' . basename( (string) ( self::leggi( $fatto )['nome'] ?? '' ) );
			if ( ! $fine || ( is_file( $parte ) && ! @rename( $parte, $finale ) ) || ! is_file( $finale ) ) {
				return array( 'errore' => __( 'Upload already closed: start again.', 'backmason' ) );
			}
			return array( 'fatto' => true, 'nome' => basename( $finale ) );
		}
		if ( empty( $pezzo['tmp_name'] ) || ! is_uploaded_file( $pezzo['tmp_name'] ) ) {
			return array( 'errore' => __( 'Missing chunk (server upload limit?).', 'backmason' ) );
		}
		$libero = @disk_free_space( $cart['backup'] );
		if ( $libero !== false && $libero < (int) $pezzo['size'] + 200 * 1048576 ) {
			return array( 'errore' => __( 'Disk space almost exhausted: upload stopped (at least 200 MB must stay free besides the file).', 'backmason' ) );
		}
		if ( $off === 0 && is_file( $parte ) ) {
			return array( 'errore' => __( 'Upload already started: reload the page.', 'backmason' ), 'atteso' => filesize( $parte ) );
		}
		$out = @fopen( $parte, 'c+b' );   // un pezzo alla volta per caricamento
		if ( ! $out || ! flock( $out, LOCK_EX | LOCK_NB ) ) {
			return array( 'errore' => __( 'Another chunk of this upload is arriving: try again.', 'backmason' ), 'riprova' => true );
		}
		fseek( $out, 0, SEEK_END );
		$ora = ftell( $out );
		if ( $off !== $ora ) {
			flock( $out, LOCK_UN );
			fclose( $out );
			return array( 'errore' => __( 'Chunk out of place: start the upload again.', 'backmason' ), 'atteso' => $ora );
		}
		$in = fopen( $pezzo['tmp_name'], 'rb' );
		$ok = $in && stream_copy_to_stream( $in, $out ) !== false && fflush( $out );
		if ( $in ) {
			fclose( $in );
		}
		flock( $out, LOCK_UN );
		fclose( $out );
		if ( ! $ok ) {
			return array( 'errore' => __( 'Write failed (disk space?).', 'backmason' ) );
		}
		if ( $fine ) {
			// il nome finale si prenota creandolo in esclusiva ('x'): due caricamenti con lo stesso nome non possono
			// finire sullo stesso file; poi il file caricato prende il posto di quello vuoto
			$finale = null;
			for ( $t = 0; $t < 10 && $finale === null; $t++ ) {
				$prova = $cart['backup'] . '/' . ( $t === 0 ? $nome : preg_replace( '/(\.(trasloco|wpress))$/i', '-' . bin2hex( random_bytes( 3 ) ) . '$1', $nome ) );
				$h     = @fopen( $prova, 'xb' );
				if ( $h ) {
					fclose( $h );
					$finale = $prova;
				}
			}
			if ( $finale === null ) {
				return array( 'errore' => __( 'Could not save the file.', 'backmason' ) );
			}
			try {
				self::scrivi( $fatto, array( 'nome' => basename( $finale ) ) );   // PRIMA: se la risposta si perde si sa il nome
			} catch ( Throwable $e ) {
				@unlink( $finale );
				return array( 'errore' => $e->getMessage() );
			}
			if ( ! @rename( $parte, $finale ) ) {
				return array( 'errore' => __( 'Could not save the file.', 'backmason' ) );   // richiesta ripetuta: si riprova la chiusura
			}
			return array( 'fatto' => true, 'nome' => basename( $finale ) );
		}
		clearstatcache();
		return array( 'ricevuti' => filesize( $parte ) );
	}

	/** Cartella da cancellare (per i lavori finiti): tutto quello che c'e' dentro, poi la cartella. */
	public static function togli( $dir ) {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $it as $f ) {
			if ( $f->isDir() && ! $f->isLink() ) {
				@rmdir( $f->getPathname() );
			} else {
				@unlink( $f->getPathname() );
			}
		}
		@rmdir( $dir );
	}
}
