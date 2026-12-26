<?php
/**
 * Trasloco - i lavori (esportazione, importazione): una cartella lavori-<casuale>/<id>/ con lavoro.php (impostazioni,
 * protetto da <?php exit; ?>), la cartella di stato del motore e un lucchetto. Ogni passo si fa con id + token
 * (32 byte casuali, nel file c'e' solo la sua impronta). Usato da Passo.php (admin-ajax) e dalle copie programmate.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Lavori {
	const DURATA  = 86400;    // un lavoro scade dopo un giorno senza passi

	/**
	 * Crea un lavoro. $c: tipo ('esporta'|'importa'), archivio, password, db, prefisso, wp, contenuto, url, opzioni,
	 * salta, proprio. Restituisce array( id, token ).
	 */
	public static function crea( $c ) {
		$cart = Trasloco_Cartelle::prepara();
		self::pulisci( $cart['lavori'] );
		$id    = bin2hex( random_bytes( 16 ) );
		$token = bin2hex( random_bytes( 32 ) );
		// una sola importazione alla volta nello stesso sito (lucchetto anche qui: due "Importa" insieme)
		$gen = fopen( $cart['lavori'] . '/crea.lock', 'c' );
		if ( ! $gen || ! flock( $gen, LOCK_EX ) ) {
			throw new Trasloco\Errore( __( 'Cannot prepare the job (lock).', 'backmason' ) );
		}
		try {
			$dir = $cart['lavori'] . '/' . $id;
			clearstatcache();
			if ( $c['tipo'] === 'importa' && self::importazione_in_corso( $cart['lavori'] ) ) {
				throw new Trasloco\Errore( __( 'An import is already running on this site: wait for it to finish (or to expire, after one day).', 'backmason' ) );
			}
			if ( ! is_dir( $dir ) && ! @mkdir( $dir, 0700 ) ) {
				throw new Trasloco\Errore( __( 'Cannot create the job folder.', 'backmason' ) );
			}
			@file_put_contents( "$dir/index.php", "<?php // Silence is golden.\n" );
			// la password dell'archivio serve a ogni passo ma non si scrive in chiaro: cifrata con una chiave ricavata dal
			// token, che sul server non c'e' (solo la sua impronta)
			if ( isset( $c['password'] ) && $c['password'] !== '' ) {
				if ( ! function_exists( 'sodium_crypto_secretbox' ) ) {
					throw new Trasloco\Errore( __( 'The PHP sodium extension is required for password-protected archives.', 'backmason' ) );
				}
				$nonce                = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
				$c['passwordCifrata'] = base64_encode( $nonce . sodium_crypto_secretbox( (string) $c['password'], $nonce, self::chiave( $token ) ) );
			}
			$c['password'] = null;
			$c['token']  = hash( 'sha256', $token );
			$c['creato'] = time();
			$c['stato']  = 'in corso';
			Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		} finally {
			flock( $gen, LOCK_UN );
			fclose( $gen );
		}
		return array( $id, $token );
	}

	private static function chiave( $token ) {
		return hash( 'sha256', 'trasloco-password|' . $token, true );
	}

	/** Restano file nella cartella "attesa" (mu-plugins, drop-in)? */
	private static function restano( $dir ) {
		if ( ! is_dir( "$dir/attesa" ) ) {
			return false;
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( "$dir/attesa", FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS ) );
		foreach ( $it as $f ) {
			if ( $f->isFile() ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * I file rimasti in attesa non si buttano mai: passano nella cartella dei backup (protetta), con un nome che dipende
	 * dal lavoro: se il processo cade subito dopo, alla ripresa si sa ancora dove sono. Nome, null = niente.
	 */
	private static function conserva( $dir ) {
		$cart = Trasloco_Cartelle::trova();
		$nome = 'da-rimettere-' . substr( basename( $dir ), 0, 16 );
		if ( ! self::restano( $dir ) ) {
			return $cart && is_dir( $cart['backup'] . '/' . $nome ) ? $nome : null;
		}
		if ( $cart && is_dir( $cart['backup'] . '/' . $nome ) ) {
			$nome .= '-' . bin2hex( random_bytes( 3 ) );
		}
		self::disinnesca( "$dir/attesa" );
		if ( ! $cart || ! @rename( "$dir/attesa", $cart['backup'] . '/' . $nome ) ) {
			throw new Trasloco\Errore( __( 'Cannot keep the files on hold.', 'backmason' ) );
		}
		return $nome;
	}

	/** Prima di conservarli nella cartella dei backup i file PHP cambiano nome (index.php diventa index_php.txt): li' non resta niente di eseguibile. */
	private static function disinnesca( $dir ) {
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
		foreach ( iterator_to_array( $it ) as $f ) {
			$vero = Trasloco\Importatore::nomeVero( $f->getFilename() );
			if ( ! $f->isFile() || ! preg_match( '/(\.(' . implode( '|', Trasloco\Importatore::CODICE ) . ')(\.|$))|^(\.htaccess|\.user\.ini)$/i', $vero ) ) {
				continue;
			}
			$base  = $f->getPath() . '/' . ltrim( str_replace( '.', '_', $vero ), '_' );
			$nuovo = "$base.txt";
			for ( $n = 2; file_exists( $nuovo ); $n++ ) {   // un file gia' conservato con quel nome non si sovrascrive
				$nuovo = "$base-$n.txt";
			}
			if ( ! @rename( $f->getPathname(), $nuovo ) ) {
				throw new Trasloco\Errore( __( 'Cannot keep the files on hold.', 'backmason' ) );
			}
		}
	}

	private static function svuota_cache() {
		if ( function_exists( 'wp_cache_flush' ) ) {
			wp_cache_flush();   // una cache persistente terrebbe l'elenco dei plugin di prima
		}
	}

	private static function scrivi_attivi( $c, $valore ) {
		$db = Trasloco\Db::connetti( $c['db'] );
		Trasloco\Finitura::scriviAttivi( $db, $c['prefisso'], $valore );
		$db->close();
		self::svuota_cache();
	}

	/**
	 * Prima che i file nuovi prendano il posto di quelli veri restano accesi solo noi: la posa puo' durare piu' passi, e
	 * un plugin con i file a meta' non farebbe piu' caricare WordPress (quindi nemmeno finire o tornare indietro).
	 * L'elenco di prima si annota nel lavoro PRIMA di cambiarlo.
	 */
	private static function sospendi_plugin( $dir, &$c ) {
		if ( ! isset( $c['attiviPrima'] ) ) {
			$db                = Trasloco\Db::connetti( $c['db'] );
			$c['attiviPrima'] = Trasloco\Finitura::attivi( $db, $c['prefisso'] );
			$db->close();
			Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		}
		self::scrivi_attivi( $c, serialize( array( $c['proprio'] ) ) );
		if ( empty( $c['sospesi'] ) ) {
			$c['sospesi'] = true;
			Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		}
	}

	/**
	 * Rimette i plugin di prima senza cancellare cio' che e' cambiato nel frattempo: se l'elenco e' ancora quello ridotto
	 * si rimette com'era; se qualcuno ne ha acceso altri si sommano; se lo spegnimento non e' mai avvenuto non si tocca.
	 */
	private static function riaccendi_plugin( $c ) {
		$db  = Trasloco\Db::connetti( $c['db'] );
		$ora = @unserialize( Trasloco\Finitura::attivi( $db, $c['prefisso'] ), array( 'allowed_classes' => false ) );
		$db->close();
		$ora = is_array( $ora ) ? array_values( $ora ) : array();
		if ( $ora === array( $c['proprio'] ) ) {
			self::scrivi_attivi( $c, (string) $c['attiviPrima'] );
		} elseif ( ! empty( $c['sospesi'] ) ) {
			$prima = @unserialize( (string) $c['attiviPrima'], array( 'allowed_classes' => false ) );
			self::scrivi_attivi( $c, serialize( array_values( array_unique( array_merge( is_array( $prima ) ? $prima : array(), $ora ) ) ) ) );
		}
	}

	/**
	 * Torna indietro da un'importazione fermata (segno 'da-annullare' gia' messo nel motore). Se non riesce, il lavoro resta
	 * 'da annullare' con cio' che serve e si riprova (passo dopo, o pulizia).
	 */
	private static function annulla( $dir, $c ) {
		try {
			$lv      = new Trasloco\Lavoro( "$dir/motore" );
			// deciso una volta sola, prima di toccare: a ritorno indietro gia' iniziato non si distinguerebbe piu'
			$fine = is_file( "$dir/fine-importa" ) ? (string) file_get_contents( "$dir/fine-importa" ) : '';
			if ( $fine !== 'sostituito' && $fine !== 'annullato' ) {
				$fine = Trasloco\Importatore::scambiato( $c['db'], $lv->stato() ) ? 'sostituito' : 'annullato';
				@file_put_contents( "$dir/fine-importa", $fine );
			}
			$vecchie = Trasloco\Importatore::abbandona( $c['db'], $lv->stato(), "$dir/motore", array( $c['contenuto'], "$dir/attesa" ) );
		} catch ( Throwable $e ) {
			return array( 'stato' => 'da annullare', 'errore' => ( $c['errore'] ?? __( 'Import stopped.', 'backmason' ) ) . sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( ' WARNING, the site may be half done: %s', 'backmason' ), $e->getMessage() ) );
		}
		if ( $fine === 'annullato' && isset( $c['attiviPrima'] ) ) {
			try {   // i file sono tornati quelli di prima: ora si riaccendono i plugin
				self::riaccendi_plugin( $c );
				unset( $c['attiviPrima'], $c['sospesi'] );
			} catch ( Throwable $e ) {
				return array( 'stato' => 'da annullare', 'errore' => ( $c['errore'] ?? __( 'Import stopped.', 'backmason' ) ) . sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( ' The plugins are still off: %s', 'backmason' ), $e->getMessage() ) );
			}
		}
		$c['fine'] = $fine;
		if ( $vecchie ) {
			$c['errore'] .= sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( ' The database had already been replaced: the previous one is still in the to*_ tables (%s) (and in the backup made before the import, if you asked for it).', 'backmason' ), $vecchie );
		}
		try {
			$resto = self::conserva( $dir );
			if ( $resto ) {
				$c['errore'] .= sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( ' The files not yet put back are in the backup folder, in %s.', 'backmason' ), $resto );
			}
		} catch ( Throwable $e ) {
			$c['errore'] .= ' ' . $e->getMessage();
		}
		$c['stato'] = 'errore';
		$c['db']    = null;
		unset( $c['passwordCifrata'] );
		try {
			Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		} catch ( Throwable $e ) {
			// resta 'da annullare': ripeterlo non fa danni
		}
		return array( 'errore' => $c['errore'], 'stato' => $fine );
	}

	/**
	 * Ferma un lavoro in corso (scaduto o annullato). Un'esportazione finisce li' e il file a meta'
	 * sparisce; un'importazione torna indietro. Se il database e' gia' quello nuovo restituisce null: tornare indietro non
	 * si puo', conviene finire. Con il lucchetto del lavoro gia' preso.
	 */
	private static function ferma( $dir, $c, $motivo ) {
		$c['errore'] = $motivo;
		if ( $c['tipo'] === 'importa' ) {
			$lv = new Trasloco\Lavoro( "$dir/motore" );
			if ( Trasloco\Importatore::scambiato( $c['db'], $lv->stato() ) ) {
				return null;
			}
			$lv->annullare();
			$c['stato'] = 'da annullare';
			Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
			return self::annulla( $dir, $c );
		}
		$c['stato'] = 'scaduto';
		$c['db']    = null;
		unset( $c['passwordCifrata'] );
		Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		// il file a meta' sparisce, solo se sta nella cartella dei backup
		$cart = Trasloco_Cartelle::trova();
		if ( $cart && is_file( $c['archivio'] ) && realpath( dirname( $c['archivio'] ) ) === realpath( $cart['backup'] ) ) {
			@unlink( $c['archivio'] );
		}
		return array( 'errore' => $motivo, 'stato' => 'scaduto' );
	}

	private static function scaduto( $dir, $c ) {
		clearstatcache();
		return max( (int) ( $c['creato'] ?? 0 ), is_file( "$dir/ultimo" ) ? (int) filemtime( "$dir/ultimo" ) : 0 ) < time() - self::DURATA;
	}

	/**
	 * C'e' un'importazione ancora viva? Conta ogni importazione "in corso" rimasta (anche oltre la scadenza: pulisci(),
	 * chiamata subito prima, toglie quelle scadute e ferme; se ne resta una scaduta e' perche' un suo passo sta ancora
	 * lavorando).
	 */
	public static function importazione_in_corso( $lavori ) {
		foreach ( (array) glob( $lavori . '/*', GLOB_ONLYDIR ) as $d ) {
			if ( ! preg_match( '/[a-f0-9]{32}$/', $d ) ) {
				continue;
			}
			$l = Trasloco_Cartelle::leggi( "$d/lavoro.php" );
			if ( $l && ( $l['tipo'] ?? '' ) === 'importa' && in_array( $l['stato'] ?? '', array( 'in corso', 'da annullare' ), true ) ) {
				return true;
			}
		}
		return false;
	}

	public static function dir( $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{32}$/', $id ) ) {
			return null;
		}
		$cart = Trasloco_Cartelle::trova();
		if ( ! $cart ) {
			return null;
		}
		$d = $cart['lavori'] . '/' . $id;
		return ( is_dir( $d ) && ! is_link( $d ) ) ? $d : null;
	}

	/**
	 * Lavori scaduti: via. Un'importazione lasciata a meta' prima toglie le sue tabelle e i suoi file temporanei (con il
	 * lucchetto del lavoro: uno che sta ancora lavorando non si tocca). Anche i caricamenti interrotti (.parte) scaduti.
	 */
	public static function pulisci( $lavori ) {
		foreach ( (array) glob( $lavori . '/*', GLOB_ONLYDIR ) as $d ) {
			if ( ! preg_match( '/[a-f0-9]{32}$/', $d ) ) {
				continue;
			}
			$l      = Trasloco_Cartelle::leggi( "$d/lavoro.php" );
			if ( $l ? ! self::scaduto( $d, $l ) : (int) filemtime( $d ) >= time() - self::DURATA ) {
				continue;
			}
			$h = @fopen( "$d/lucchetto", 'c' );
			if ( ! $h || ! flock( $h, LOCK_EX | LOCK_NB ) ) {
				if ( $h ) {
					fclose( $h );
				}
				continue;   // un passo sta lavorando: non si tocca
			}
			try {
				// riletto CON il lucchetto: lo stato giusto e' questo, non quello letto prima
				$l = Trasloco_Cartelle::leggi( "$d/lavoro.php" );
				if ( $l && ! self::scaduto( $d, $l ) ) {
					throw new Trasloco\Errore( __( 'another step arrived in the meantime', 'backmason' ) );
				}
				if ( $l && ( $l['tipo'] ?? '' ) === 'importa' && in_array( $l['stato'] ?? '', array( 'in corso', 'da annullare' ), true ) && ! empty( $l['db'] ) ) {
					$finito = self::finisci_da_solo( $d, $l );
					if ( $finito ) {
						$l = $finito;
					} else {
						// segnato PRIMA di tornare indietro: un'importazione annullata a meta' non deve mai ripartire in avanti
						$lv = new Trasloco\Lavoro( "$d/motore" );
						$lv->annullare();
						$l['errore'] = $l['errore'] ?? __( 'Import stalled for more than a day.', 'backmason' );
						$r           = self::annulla( $d, $l );
						if ( $r['stato'] === 'da annullare' ) {
							throw new Trasloco\Errore( $r['errore'] );
						}
						$l           = Trasloco_Cartelle::leggi( "$d/lavoro.php" );
						$l['stato']  = 'errore';
						$l['errore'] = $r['errore'];
						$l['fine']   = $r['stato'];
					}
				} elseif ( $l && ( $l['tipo'] ?? '' ) === 'esporta' && ( $l['stato'] ?? '' ) === 'in corso' ) {
					self::ferma( $d, $l, __( 'Job expired.', 'backmason' ) );
					$l['stato'] = 'scaduto';
				} elseif ( $l && ( $l['tipo'] ?? '' ) === 'importa' && ( $l['stato'] ?? '' ) === 'finito' && ! empty( $l['pulizia'] ) && ! empty( $l['db'] ) ) {
					$lv = new Trasloco\Lavoro( "$d/motore" );
					Trasloco\Importatore::togliVecchie( $l['db'], $lv->stato() );
					Trasloco\Importatore::togliFileVecchi( "$d/motore", $lv->stato(), array( $l['contenuto'] ?? WP_CONTENT_DIR, "$d/attesa" ) );
				}
				self::conserva( $d );
				if ( $l ) {
					// segnato prima di lasciare il lucchetto: un passo che arriva ora lo trova chiuso e non lavora
					if ( ! in_array( $l['stato'], array( 'finito', 'errore' ), true ) ) {
						$l['stato'] = 'scaduto';
					}
					unset( $l['pulizia'] );
					$l['db']       = null;
					$l['password'] = null;
					unset( $l['passwordCifrata'] );
					Trasloco_Cartelle::scrivi( "$d/lavoro.php", $l );
				}
			} catch ( Throwable $e ) {
				// il database non risponde: si riprova alla prossima pulizia
				flock( $h, LOCK_UN );
				fclose( $h );
				continue;
			}
			flock( $h, LOCK_UN );
			fclose( $h );
			Trasloco_Cartelle::togli( $d );
		}
		$cart = Trasloco_Cartelle::trova();
		if ( $cart ) {
			// caricamenti fermi da un giorno: si tolgono con il loro lucchetto, lo stesso dei pezzi in arrivo
			$uid = array();
			foreach ( (array) glob( $cart['backup'] . '/carica-*' ) as $f ) {
				if ( preg_match( '/^carica-([a-f0-9]{32})\.(parte|lock|fatto\.php)$/', basename( $f ), $m ) ) {
					$uid[ $m[1] ] = max( $uid[ $m[1] ] ?? 0, (int) filemtime( $f ) );
				}
			}
			foreach ( $uid as $u => $ultimo ) {
				$f = $cart['backup'] . '/carica-' . $u;
				$h = $ultimo < time() - self::DURATA ? @fopen( "$f.lock", 'c' ) : false;
				if ( ! $h ) {
					continue;
				}
				if ( flock( $h, LOCK_EX | LOCK_NB ) ) {
					clearstatcache();
					// riletto con il lucchetto: un pezzo puo' essere arrivato adesso
					if ( ! is_file( "$f.parte" ) || filemtime( "$f.parte" ) < time() - self::DURATA ) {
						foreach ( array( '.parte', '.fatto.php', '.lock' ) as $x ) {
							if ( is_file( $f . $x ) ) {
								@unlink( $f . $x );   // dove si puo' (non Windows) anche il lucchetto, ancora in mano
							}
						}
					}
					flock( $h, LOCK_UN );
				}
				fclose( $h );
				if ( DIRECTORY_SEPARATOR === '\\' && is_file( "$f.lock" ) && ! is_file( "$f.parte" ) && ! is_file( "$f.fatto.php" ) ) {
					@unlink( "$f.lock" );   // su Windows non riesce se qualcuno lo ha aperto
				}
			}
		}
	}

	/**
	 * Un passo del lavoro. Restituisce array( finito, percento, fase, messaggio, [esito], [errore] ).
	 * Con 'errore' c'e' 'stato': annullato, sostituito (sito gia' nuovo, ultimi ritocchi non fatti), fermato, scaduto,
	 * assente = finito per sempre; gli altri (da annullare, riprovare, non autorizzato) no.
	 */
	public static function passo( $id, $token, $budget ) {
		$dir = self::dir( $id );
		if ( ! $dir ) {
			return array( 'stato' => 'assente', 'errore' => __( 'Job not found (expired or already finished).', 'backmason' ) );
		}
		// un passo alla volta: il lucchetto PRIMA di leggere il lavoro, cosi' nessuno lavora su una copia vecchia dello
		// stato
		$lucchetto = @fopen( "$dir/lucchetto", 'c' );
		if ( ! $lucchetto || ! flock( $lucchetto, LOCK_EX | LOCK_NB ) ) {
			if ( $lucchetto ) {
				fclose( $lucchetto );
			}
			return array( 'occupato' => true, 'finito' => false );
		}
		try {
			$c = Trasloco_Cartelle::leggi( "$dir/lavoro.php" );
			if ( ! $c || ! is_string( $token ) || ! hash_equals( (string) $c['token'], hash( 'sha256', $token ) ) ) {
				return array( 'stato' => 'non autorizzato', 'errore' => __( 'Unauthorised job.', 'backmason' ) );
			}
			if ( $c['tipo'] === 'importa' && ( $c['stato'] === 'da annullare' || ( $c['stato'] === 'in corso' && is_file( "$dir/motore/da-annullare" ) ) ) ) {
				$c['errore'] = $c['errore'] ?? __( 'Import stopped by an error.', 'backmason' );
				return self::annulla( $dir, $c );
			}
			if ( $c['stato'] === 'finito' ) {
				if ( ! empty( $c['pulizia'] ) ) {   // interrotto dopo l'esito: si finisce la pulizia
					$lv = new Trasloco\Lavoro( "$dir/motore" );
					$c  = self::pulizia( $dir, $c, $lv->stato() );
				}
				return array( 'finito' => true, 'stato' => 'finito', 'percento' => 100, 'esito' => $c['esito'] ?? array() );
			}
			if ( $c['stato'] === 'errore' ) {
				return array( 'stato' => $c['fine'] ?? 'fermato', 'errore' => $c['errore'] ?? __( 'Job stopped by an error.', 'backmason' ) );
			}
			if ( $c['stato'] !== 'in corso' ) {
				return array( 'stato' => 'scaduto', 'errore' => __( 'Job expired.', 'backmason' ) );
			}
			$motivo = self::scaduto( $dir, $c ) ? __( 'Job expired.', 'backmason' ) : null;
			if ( $motivo !== null ) {
				try {
					$r = self::ferma( $dir, $c, $motivo );
				} catch ( Throwable $e ) {
					return array( 'stato' => 'riprovare', 'errore' => "$motivo " . $e->getMessage() );
				}
				if ( $r !== null ) {
					return $r;
				}
			}
			@touch( "$dir/ultimo" );
			$password = null;
			if ( ! empty( $c['passwordCifrata'] ) ) {
				$b        = (string) base64_decode( $c['passwordCifrata'] );
				$password = sodium_crypto_secretbox_open( substr( $b, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
					substr( $b, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), self::chiave( $token ) );
				if ( $password === false ) {
					return array( 'stato' => 'non autorizzato', 'errore' => __( 'Unauthorised job.', 'backmason' ) );
				}
			}
			return self::lavora( $dir, $c, $budget, $password );
		} finally {
			flock( $lucchetto, LOCK_UN );
			fclose( $lucchetto );
		}
	}

	/**
	 * Dopo un lavoro finito (esito gia' scritto): via le tabelle e i file del sito di prima, poi lo stato del motore e i
	 * dati del database. Se il database non risponde, la pulizia resta da fare (si riprova al passo dopo).
	 */
	private static function pulizia( $dir, $c, $stato ) {
		if ( $c['tipo'] === 'importa' && is_array( $stato ) ) {
			try {
				Trasloco\Importatore::togliVecchie( $c['db'], $stato );
			} catch ( Throwable $e ) {
				$c['esito']['avvisi'][] = sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Tables of the previous site not removed yet (to*_): %s', 'backmason' ), $e->getMessage() );
				Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
				return $c;
			}
			try {
				Trasloco\Importatore::togliFileVecchi( "$dir/motore", $stato, array( $c['contenuto'], "$dir/attesa" ) );
			} catch ( Throwable $e ) {
				$c['esito']['avvisi'][] = $e->getMessage();
				Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
				return $c;
			}
		}
		$lv = new Trasloco\Lavoro( "$dir/motore" );
		$lv->finisci();
		$c['db'] = null;
		unset( $c['pulizia'] );
		Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		return $c;
	}

	/** Ultimi ritocchi dopo lo scambio del database. Restituisce l'esito; null = qualche file non e' ancora al suo posto. */
	private static function finitura( $dir, &$c, $stato, $manifesto ) {
		$esito = array( 'conteggi' => $stato['conteggi'] ?? array(), 'sospetti' => $stato['conteggi']['sospetti'] ?? array() );
		if ( ! empty( $c['solo'] ) && ! in_array( 'database', $c['solo'], true ) ) {
			// ripristinati solo dei file: il database non si tocca, si riaccendono i plugin di prima
			if ( isset( $c['attiviPrima'] ) ) {
				self::riaccendi_plugin( $c );
			}
			self::svuota_cache();
			$resto = self::conserva( $dir );
			$esito['avvisi'] = $resto ? array( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Some files uploaded by WordPress itself were not put back: they are in the backup folder, in %s', 'backmason' ), $resto ) ) : array();
			return $esito;
		}
		$db              = Trasloco\Db::connetti( $c['db'] );
		$esito['avvisi'] = Trasloco\Finitura::esegui( $db, $c['prefisso'], $manifesto, $c['contenuto'], "$dir/attesa", $c['proprio'] );
		$db->close();
		self::svuota_cache();
		// un mu-plugin o drop-in non rimesso = finitura incompleta: si riprova, poi si conserva e si dice
		if ( self::restano( $dir ) ) {
			$c['finiture'] = (int) ( $c['finiture'] ?? 0 ) + 1;
			if ( $c['finiture'] < 3 ) {
				Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
				return null;
			}
		}
		$resto = self::conserva( $dir );
		if ( $resto ) {
			$esito['avvisi'][] = sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'IMPORTANT: some files were not put in place and are kept in the backup folder (PHP files renamed to .txt), in %s', 'backmason' ), $resto );
		}
		return $esito;
	}

	/**
	 * Il database e' gia' quello nuovo e nessuno ha piu' chiesto passi: si finisce qui, senza archivio e senza password (plugin
	 * e tema da riattivare sono stati annotati all'inizio). Restituisce il lavoro; null = niente da finire cosi'.
	 */
	private static function finisci_da_solo( $dir, $c ) {
		$lv = new Trasloco\Lavoro( "$dir/motore" );
		$m  = Trasloco_Cartelle::leggi( "$dir/manifesto.php" );
		if ( $c['stato'] !== 'in corso' || ! $m || $lv->daAnnullare() || (int) ( $c['dasolo'] ?? 0 ) >= 24 ||
			! Trasloco\Importatore::scambiato( $c['db'], $lv->stato() ) ) {
			return null;
		}
		$c['dasolo'] = (int) ( $c['dasolo'] ?? 0 ) + 1;   // al massimo un giorno di tentativi, uno all'ora
		Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		$esito = self::finitura( $dir, $c, $lv->stato(), $m );
		if ( $esito === null ) {
			throw new Trasloco\Errore( __( 'last files not in place yet', 'backmason' ) );
		}
		$c['stato']   = 'finito';
		$c['esito']   = $esito;
		$c['pulizia'] = true;
		unset( $c['passwordCifrata'] );
		Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
		$c = self::pulizia( $dir, $c, $lv->stato() );
		if ( ! empty( $c['pulizia'] ) ) {
			throw new Trasloco\Errore( __( 'cleanup not finished yet', 'backmason' ) );
		}
		return $c;
	}

	/** Il passo vero e proprio (con il lucchetto del lavoro gia' preso). */
	private static function lavora( $dir, $c, $budget, $password ) {
		try {
			$lv         = new Trasloco\Lavoro( "$dir/motore" );
			$stato      = $lv->stato();
			$interrotto = $stato !== null && $lv->interrotto();
			if ( $c['tipo'] === 'esporta' ) {
				// una tabella senza chiave primaria si legge in un passo solo: se il server lo interrompe ogni volta, meglio
				// un errore chiaro che riprovare per sempre
				if ( $interrotto && ( $stato['fase'] ?? '' ) === 'database' ) {
					$t = (int) ( $stato['t'] ?? 0 );
					$n = ( ( $c['interruzioni']['t'] ?? -1 ) === $t ? (int) $c['interruzioni']['n'] : 0 ) + 1;
					$c['interruzioni'] = array( 't' => $t, 'n' => $n );
					Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
					if ( $n >= 5 ) {
						throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The server keeps interrupting the read of table %s (too large for its time limits, perhaps without a primary key): raise the server time limits.', 'backmason' ), ( $stato['tabelle'][ $t ] ?? '?' ) ) );
					}
				}
				$x = new Trasloco\Esportatore( array(
					'archivio' => $c['archivio'], 'lavoro' => "$dir/motore", 'wp' => $c['wp'], 'contenuto' => $c['contenuto'],
					'prefisso' => $c['prefisso'], 'db' => $c['db'], 'password' => $password,
					'generatore' => sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Backmason %s (plugin)', 'backmason' ), Trasloco\VERSIONE ), 'opzioni' => $c['opzioni'] ?? array(),
				), $stato );
			} else {
				$o = Trasloco\Origini::apri( $c['archivio'], $password );
				if ( ! is_file( "$dir/manifesto.php" ) ) {   // serve a finire anche senza archivio e password
					$m = $o->manifesto();
					$ridotto = array( 'plugin' => $m['plugin'] ?? array(), 'tema' => $m['tema'] ?? array() );
					Trasloco_Cartelle::scrivi( "$dir/manifesto.php", $ridotto );
				}
				$x = new Trasloco\Importatore( $o, array(
					'contenuto' => $c['contenuto'], 'trattieni' => "$dir/attesa", 'lavoro' => "$dir/motore", 'url' => $c['url'],
					'percorso' => $c['wp'], 'prefisso' => $c['prefisso'], 'db' => $c['db'], 'salta' => $c['salta'] ?? array(),
					'proprio' => $c['proprio'], 'solo' => $c['solo'] ?? array(), 'inerte' => ! empty( $c['inerte'] ),
				), $stato, $interrotto );
			}
			if ( $c['tipo'] === 'importa' && ( $stato['fase'] ?? '' ) === 'posa' ) {
				self::sospendi_plugin( $dir, $c );
			}
			$lv->inizia();
			$finito = $x->passo( $budget );
			$stato  = $x->stato();
			$lv->salva( $stato );
			if ( $c['tipo'] === 'importa' && $finito ) {
				self::svuota_cache();
			}
			$r = self::avanzamento( $c['tipo'], $stato, $finito );
			if ( $finito ) {
				$esito = array( 'conteggi' => $stato['conteggi'] ?? array() );
				if ( $c['tipo'] === 'esporta' ) {
					$esito['file'] = basename( $c['archivio'] );
					$esito['byte'] = is_file( $c['archivio'] ) ? filesize( $c['archivio'] ) : 0;
				} else {
					$esito = self::finitura( $dir, $c, $stato, $o->manifesto() );
					if ( $esito === null ) {
						return array( 'finito' => false, 'percento' => 99, 'fase' => 'fine', 'messaggio' => __( 'Last files into place: retrying...', 'backmason' ) );
					}
				}
				// l'esito si scrive PRIMA di togliere lo stato del motore: se il processo cade qui, il lavoro risulta
				// finito e non riparte da capo su un sito gia' sostituito. I dati del database restano
				// finche' la pulizia (tabelle e file di prima) non e' fatta.
				$c['stato']    = 'finito';
				$c['esito']    = $esito;
				unset( $c['passwordCifrata'] );   // non serve piu'
				$c['pulizia']  = true;
				if ( $c['tipo'] === 'esporta' ) {
					$c['db'] = null;
				}
				Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
				do_action( 'backmason_lavoro_chiuso', $c );
				$c          = self::pulizia( $dir, $c, $stato );
				$r['esito'] = $c['esito'];
				if ( isset( $o ) ) {
					$o->chiudi();
				}
			}
			return $r;
		} catch ( Throwable $e ) {
			$c['errore'] = $e->getMessage();
			if ( $c['stato'] === 'finito' ) {
				return array( 'stato' => 'riprovare', 'errore' => $c['errore'] );   // esito gia' scritto: manca solo la pulizia, si riprova
			}
			if ( $c['tipo'] === 'importa' ) {
				// col database gia' scambiato non si torna indietro: chiudere il lavoro con errore lascerebbe il sito nuovo
				// senza i suoi plugin e il suo tema. Resta in corso: riprova il passo dopo, poi la pulizia oraria
				try {
					$lv     = new Trasloco\Lavoro( "$dir/motore" );
					$oltre  = Trasloco\Importatore::scambiato( $c['db'], $lv->stato() );
				} catch ( Throwable $e2 ) {
					return array( 'stato' => 'riprovare', 'errore' => $c['errore'] . ' (' . $e2->getMessage() . ')' );
				}
				if ( $oltre ) {
					$c['falliti'] = (int) ( $c['falliti'] ?? 0 ) + 1;
					$motivo       = $c['errore'];
					unset( $c['errore'] );
					try {
						Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
					} catch ( Throwable $e2 ) {
						$motivo .= ' (' . $e2->getMessage() . ')';
					}
					if ( $c['falliti'] < 5 ) {
						return array( 'finito' => false, 'percento' => 99, 'fase' => 'fine', 'messaggio' => __( 'New database in place, finishing the job: retrying...', 'backmason' ) );
					}
					return array( 'stato' => 'riprovare', 'errore' => sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The new database is in place but the import cannot complete: %s', 'backmason' ), $motivo ) );
				}
				// segnato PRIMA di tornare indietro (una rinomina: riesce anche a disco pieno). Se non si riesce a segnarlo
				// non si torna indietro: il lavoro resta com'e' e puo' riprendere in avanti, come dopo un'interruzione
				try {
					$lv = new Trasloco\Lavoro( "$dir/motore" );
					$lv->annullare();
				} catch ( Throwable $e2 ) {
					return array( 'stato' => 'riprovare', 'errore' => $c['errore'] . ' (' . $e2->getMessage() . ')' );
				}
				$c['stato'] = 'da annullare';
				try {
					Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
				} catch ( Throwable $e2 ) {
					$c['errore'] .= ' (' . $e2->getMessage() . ')';
				}
				return self::annulla( $dir, $c );
			}
			$c['stato'] = 'errore';
			$c['db']    = null;
			unset( $c['passwordCifrata'] );
			try {
				Trasloco_Cartelle::scrivi( "$dir/lavoro.php", $c );
			} catch ( Throwable $e2 ) {
				// niente da fare
			}
			if ( is_file( $c['archivio'] ) ) {
				@unlink( $c['archivio'] );   // archivio a meta': inutile
			}
			do_action( 'backmason_lavoro_chiuso', $c );
			return array( 'stato' => 'fermato', 'errore' => $c['errore'] );
		}
	}

	/** Percentuale e descrizione dal punto in cui e' il motore. */
	private static function avanzamento( $tipo, $s, $finito ) {
		if ( $finito ) {
			return array( 'finito' => true, 'percento' => 100, 'fase' => 'fine', 'messaggio' => __( 'Done.', 'backmason' ) );
		}
		$f = $s['fase'] ?? '';
		if ( $tipo === 'esporta' ) {
			switch ( $f ) {
				case 'elenco':
					return array( 'finito' => false, 'percento' => 2, 'fase' => $f, 'messaggio' => __( 'Listing files...', 'backmason' ) );
				case 'database':
					$n = max( 1, count( $s['tabelle'] ?? array() ) );
					return array( 'finito' => false, 'percento' => 3 + (int) ( 27 * ( $s['t'] ?? 0 ) / $n ), 'fase' => $f,
						'messaggio' => sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Database: table %1$s of %2$s', 'backmason' ), min( $n, ( $s['t'] ?? 0 ) + 1 ), $n ) );
				case 'file':
					$tot = max( 1, (int) ( $s['totale'] ?? 1 ) );
					$fat = (int) ( $s['conteggi']['file'] ?? 0 );
					return array( 'finito' => false, 'percento' => 30 + (int) ( 69 * $fat / $tot ), 'fase' => $f, 'messaggio' => sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'File: %1$s of %2$s', 'backmason' ), $fat, $tot ) );
				default:
					return array( 'finito' => false, 'percento' => 99, 'fase' => $f, 'messaggio' => __( 'Closing the archive...', 'backmason' ) );
			}
		}
		switch ( $f ) {
			case 'controllo':
				$n = max( 1, count( $s['db'] ?? array() ) );
				return array( 'finito' => false, 'percento' => (int) ( 10 * ( $s['i'] ?? 0 ) / $n ), 'fase' => $f, 'messaggio' => __( 'Checking the database...', 'backmason' ) );
			case 'db':
				$n = max( 1, count( $s['db'] ?? array() ) );
				return array( 'finito' => false, 'percento' => 10 + (int) ( 30 * ( $s['i'] ?? 0 ) / $n ), 'fase' => $f,
					'messaggio' => sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Database: part %1$s of %2$s', 'backmason' ), min( $n, ( $s['i'] ?? 0 ) + 1 ), $n ) );
			case 'file':
				$n = max( 1, count( $s['file'] ?? array() ) );
				return array( 'finito' => false, 'percento' => 40 + (int) ( 57 * ( $s['i'] ?? 0 ) / $n ), 'fase' => $f,
					'messaggio' => sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'File: %1$s of %2$s', 'backmason' ), ( $s['i'] ?? 0 ), $n ) );
			case 'posa':
				return array( 'finito' => false, 'percento' => 97, 'fase' => $f, 'messaggio' => __( 'New files into place...', 'backmason' ) );
			case 'scambio':
				return array( 'finito' => false, 'percento' => 98, 'fase' => $f, 'messaggio' => __( 'New database into place...', 'backmason' ) );
		}
		return array( 'finito' => false, 'percento' => 99, 'fase' => $f, 'messaggio' => '...' );
	}

	/** Impostazioni comuni prese da WordPress (database, percorsi, prefisso, indirizzo). */
	public static function impostazioni_wp() {
		global $wpdb;
		$host   = DB_HOST;
		$porta  = null;
		$socket = null;
		if ( method_exists( $wpdb, 'parse_db_host' ) ) {
			$p = $wpdb->parse_db_host( DB_HOST );
			if ( $p ) {
				list( $host, $porta, $socket ) = $p;
			}
		}
		return array(
			'db'        => array( 'host' => $host ? $host : 'localhost', 'porta' => $porta, 'socket' => $socket, 'utente' => DB_USER, 'password' => DB_PASSWORD, 'nome' => DB_NAME ),
			'prefisso'  => $wpdb->prefix,
			'wp'        => rtrim( str_replace( '\\', '/', ABSPATH ), '/' ),
			'contenuto' => rtrim( str_replace( '\\', '/', WP_CONTENT_DIR ), '/' ),
			'url'       => untrailingslashit( get_option( 'home' ) ),
			'proprio'   => TRASLOCO_PLUGIN,
			// durante un'importazione: il plugin che lavora e le sue cartelle di dati (anche quella del nome di prima) non si toccano
			'salta'     => array( 'plugins/' . dirname( TRASLOCO_PLUGIN ) . '/', basename( Trasloco_Cartelle::base() ) . '/', 'trasloco/' ),
			// mu-plugins e drop-in aspettano con un nome che il server non esegue
			'inerte'    => true,
		);
	}
}
