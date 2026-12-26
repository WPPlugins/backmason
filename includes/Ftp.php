<?php
/**
 * FTP (estensione ftp di PHP), FTPS (wrapper ftps:// di PHP, con il controllo del certificato) e SFTP (libreria phpseclib):
 * caricamento e scaricamento a pezzi (si riprende da dove si era), elenco ed eliminazione.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Ftp {
	const PARTE  = 8388608;
	const ATTESA = 30;   // secondi

	private static $aperte = array();   // connessioni della richiesta in corso
	private static $da_chiudere = false;

	/** Si puo' usare questo tipo di collegamento su questo hosting? null = si', altrimenti il perche'. */
	public static function impedimento( $d ) {
		if ( $d['tipo'] === 'ftp' && ! function_exists( 'ftp_connect' ) ) {
			return __( 'FTP needs the PHP "ftp" extension, which this hosting does not have: ask your host to enable it, or use SFTP.', 'backmason' );
		}
		if ( $d['tipo'] === 'ftps' && ( ! ini_get( 'allow_url_fopen' ) || ! in_array( 'ftps', stream_get_wrappers(), true ) ) ) {
			return __( 'FTPS needs the PHP setting "allow_url_fopen" and OpenSSL, which this hosting does not offer: ask your host, or use SFTP.', 'backmason' );
		}
		if ( $d['tipo'] === 'ftps' && (int) $d['porta'] === 990 ) {
			return __( 'Implicit FTPS (port 990) is not supported: use the port for explicit FTPS (usually 21).', 'backmason' );
		}
		return null;
	}

	/** Esegue una funzione senza stampare i suoi avvisi (anche quelli che la libreria SFTP lancia con user_error); l'ultimo e' il messaggio. */
	private static function prova_ftp( $funzione ) {
		$avviso = '';
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- the ftp extension, the ftps:// wrapper and phpseclib report errors only as warnings or notices, which would break the JSON of the steps.
			function ( $n, $testo ) use ( &$avviso ) {
				if ( $n === E_DEPRECATED || $n === E_USER_DEPRECATED ) {
					return true;   // phpseclib su PHP recenti: non sono errori del server
				}
				if ( $avviso === '' ) {   // il primo e' il piu' preciso: i successivi ripetono (errno 0)
					$avviso = trim( preg_replace( '/^\w+\([^)]*\):\s*/', '', $testo ) );
				}
				return true;
			}
		);
		try {
			$r = $funzione();
		} finally {
			restore_error_handler();
		}
		return array( $r, $avviso );
	}

	private static function esegui( $funzione ) {
		list( $r, $avviso ) = self::prova_ftp( $funzione );
		if ( $r === false ) {
			self::chiudi();
			// l'estensione ftp a volte risponde "no" senza dire perche' (un elenco rifiutato dal server)
			$avviso = $avviso !== '' ? $avviso : __( 'the server refused the request', 'backmason' );
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot talk to the server: %s', 'backmason' ), $avviso ) );
		}
		return $r;
	}

	private static function chiave_connessione( $d ) {
		return md5( implode( "\0", array( $d['tipo'], $d['host'], $d['porta'], $d['utente'], $d['password'], $d['cartella'], (string) ( $d['impronta'] ?? '' ) ) ) );
	}

	/** Connessione FTP, gia' dentro la cartella scelta (che si crea se manca). */
	private static function ftp( $d ) {
		$k = self::chiave_connessione( $d );
		if ( isset( self::$aperte[ $k ] ) ) {
			return self::$aperte[ $k ];
		}
		$no = self::impedimento( $d );
		if ( $no !== null ) {
			throw new Trasloco\Errore( $no );
		}
		$f = self::esegui(
			function () use ( $d ) {
				return ftp_connect( $d['host'], (int) $d['porta'], self::ATTESA );
			}
		);
		try {
			self::esegui(
				function () use ( $f, $d ) {
					return ftp_login( $f, $d['utente'], $d['password'] );
				}
			);
		} catch ( Trasloco\Errore $e ) {
			self::prova_ftp(
				function () use ( &$f ) {
					$r = ftp_close( $f );
					$f = null;
					return $r;
				}
			);
			throw $e;
		}
		ftp_set_option( $f, FTP_USEPASVADDRESS, false );   // dietro un NAT l'indirizzo che il server dichiara e' spesso sbagliato
		self::esegui(
			function () use ( $f ) {
				return ftp_pasv( $f, true );
			}
		);
		$cart = (string) $d['cartella'];
		if ( trim( $cart, '/' ) !== '' ) {
			self::esegui(
				function () use ( $f, $cart ) {
					if ( $cart[0] === '/' && ! ftp_chdir( $f, '/' ) ) {
						return false;
					}
					foreach ( array_filter( explode( '/', $cart ), 'strlen' ) as $pezzo ) {
						if ( ! @ftp_chdir( $f, $pezzo ) && ( ftp_mkdir( $f, $pezzo ) === false || ! ftp_chdir( $f, $pezzo ) ) ) {
							return false;
						}
					}
					return true;
				}
			);
		}
		self::$aperte[ $k ] = $f;
		if ( ! self::$da_chiudere ) {
			self::$da_chiudere = true;
			register_shutdown_function( array( __CLASS__, 'chiudi' ) );
		}
		return $f;
	}

	/**
	 * FTPS esplicito con il wrapper ftps:// di PHP: a differenza dell'estensione ftp controlla il certificato del server (con i
	 * certificati di WordPress), salvo che l'utente abbia scelto di accettare un certificato autofirmato. Ogni operazione apre il
	 * suo collegamento. La cartella parte dalla radice del server (come per un utente chiuso nella sua cartella).
	 */
	private static function ftps_url( $d, $nome = '' ) {
		$cart = trim( (string) $d['cartella'], '/' );
		$url  = 'ftps://' . rawurlencode( $d['utente'] ) . ':' . rawurlencode( $d['password'] ) . '@' . $d['host'] . ':' . (int) $d['porta'] . '/'
			. implode( '/', array_map( 'rawurlencode', array_filter( explode( '/', $cart ), 'strlen' ) ) );
		return $nome === '' ? $url : rtrim( $url, '/' ) . '/' . rawurlencode( $nome );
	}

	private static function ftps_contesto( $d, $ftp = array() ) {
		if ( ! empty( $d['autofirmato'] ) ) {
			$ssl = array( 'verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true );
		} else {
			$ssl = array(
				'verify_peer'      => true,
				'verify_peer_name' => true,
				'peer_name'        => $d['host'],
				'cafile'           => $d['cafile'] ?? ABSPATH . WPINC . '/certificates/ca-bundle.crt',
			);
		}
		return stream_context_create( array( 'ftp' => $ftp + array( 'overwrite' => true ), 'ssl' => $ssl ) );
	}

	/** Una operazione del wrapper: false = non riuscita, con il messaggio del server o del certificato. */
	private static function ftps( $d, $funzione, $nome_op = true ) {
		$no = self::impedimento( $d );
		if ( $no !== null ) {
			throw new Trasloco\Errore( $no );
		}
		list( $r, $avviso ) = self::prova_ftp( $funzione );
		if ( $r === false && $nome_op ) {
			if ( stripos( $avviso, 'certificate' ) !== false && empty( $d['autofirmato'] ) ) {
				$avviso .= ' ' . __( '(If you trust this server and it uses a self-signed certificate, you can accept it in the settings.)', 'backmason' );
			}
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot talk to the server: %s', 'backmason' ), $avviso ) );
		}
		return $r;
	}

	/** La cartella c'e' (si crea se manca) e se ne leggono i nomi. */
	private static function ftps_nomi( $d ) {
		$url  = self::ftps_url( $d );
		$nomi = self::ftps( $d, function () use ( $url, $d ) {
			return scandir( $url, 0, self::ftps_contesto( $d ) );
		}, false );
		if ( $nomi === false ) {
			self::ftps( $d, function () use ( $url, $d ) {
				return mkdir( $url, 0777, true, self::ftps_contesto( $d ) );
			}, false );
			$nomi = self::ftps( $d, function () use ( $url, $d ) {
				return scandir( $url, 0, self::ftps_contesto( $d ) );
			} );
		}
		return $nomi;
	}

	/** phpseclib si carica solo quando si usa SFTP. */
	private static function libreria() {
		static $fatto = false;
		if ( $fatto ) {
			return;
		}
		$fatto = true;
		spl_autoload_register(
			function ( $classe ) {
				$radici = array(
					'phpseclib3\\'              => 'phpseclib/phpseclib/phpseclib/',
					'ParagonIE\\ConstantTime\\' => 'paragonie/constant_time_encoding/src/',
				);
				foreach ( $radici as $prefisso => $cartella ) {
					if ( strncmp( $classe, $prefisso, strlen( $prefisso ) ) === 0 ) {
						$file = TRASLOCO_DIR . '/vendor/' . $cartella . str_replace( '\\', '/', substr( $classe, strlen( $prefisso ) ) ) . '.php';
						if ( is_file( $file ) ) {
							require $file;
						}
					}
				}
			}
		);
	}

	/** Collegamento SFTP senza ancora dire chi siamo. */
	private static function sftp_nuovo( $d ) {
		self::libreria();
		$s = new phpseclib3\Net\SFTP( $d['host'], (int) $d['porta'], 20 );
		$s->setTimeout( 300 );
		$s->disableStatCache();
		return $s;
	}

	/** L'impronta MD5 della chiave che il server presenta. */
	private static function impronta_di( $s ) {
		$chiave = $s->getServerPublicHostKey();
		$parti  = is_string( $chiave ) ? explode( ' ', $chiave ) : array();
		if ( count( $parti ) < 2 ) {
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot read the server key: %s', 'backmason' ), (string) $s->getLastError() ) );
		}
		return md5( base64_decode( $parti[1] ) );
	}

	private static function sftp( $d ) {
		$k = self::chiave_connessione( $d );
		if ( isset( self::$aperte[ $k ] ) ) {
			return self::$aperte[ $k ];
		}
		try {
			list( $s ) = self::prova_ftp(
				function () use ( $d ) {
					return self::sftp_nuovo( $d );
				}
			);
			// si parla solo con il server gia' visto: la chiave si controlla prima di dare la password
			list( $impronta ) = self::prova_ftp(
				function () use ( $s, $d ) {
					return empty( $d['impronta'] ) ? '' : self::impronta_di( $s );
				}
			);
			if ( ! empty( $d['impronta'] ) && ! hash_equals( $d['impronta'], $impronta ) ) {
				throw new Trasloco\Errore( __( 'The server key is not the one remembered. If you changed server, empty the key field and save again.', 'backmason' ) );
			}
			list( $dentro ) = self::prova_ftp(
				function () use ( $s, $d ) {
					return $s->login( $d['utente'], $d['password'] );
				}
			);
			if ( ! $dentro ) {
				throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot talk to the server: %s', 'backmason' ), __( 'user or password not accepted', 'backmason' ) ) );
			}
		} catch ( Trasloco\Errore $e ) {
			throw $e;
		} catch ( \Exception $e ) {
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot talk to the server: %s', 'backmason' ), $e->getMessage() ) );
		}
		self::$aperte[ $k ] = $s;
		return $s;
	}

	/** Collegamento lasciato cosi' com'e', senza salutare il server: serve quando un trasferimento e' rimasto a meta'. */
	private static function abbandona() {
		self::prova_ftp(
			function () {
				self::$aperte = array();
				return true;
			}
		);
	}

	public static function chiudi() {
		foreach ( self::$aperte as $k => $c ) {
			unset( self::$aperte[ $k ] );
			// chiuse qui, non quando capita: certi server FTPS chiudono male e PHP lo scriverebbe nella risposta
			if ( ! $c instanceof phpseclib3\Net\SFTP ) {
				self::prova_ftp(
					function () use ( $c ) {
						return ftp_close( $c );
					}
				);
			}
		}
	}

	public static function impronta( $d ) {
		try {
			list( $i ) = self::prova_ftp(
				function () use ( $d ) {
					return self::impronta_di( self::sftp_nuovo( $d ) );
				}
			);
			return $i;
		} catch ( \Exception $e ) {
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot read the server key: %s', 'backmason' ), $e->getMessage() ) );
		}
	}

	/** Un'operazione SFTP: false = non riuscita; anche le eccezioni della libreria diventano il nostro errore. */
	private static function su_sftp( $d, $funzione ) {
		$s = self::sftp( $d );
		try {
			list( $r ) = self::prova_ftp(
				function () use ( $funzione, $s ) {
					return $funzione( $s );
				}
			);
		} catch ( \Exception $e ) {
			self::chiudi();
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot talk to the server: %s', 'backmason' ), $e->getMessage() ) );
		}
		if ( $r === false ) {
			$errore = (string) $s->getLastSFTPError();
			self::chiudi();
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot talk to the server: %s', 'backmason' ), $errore ) );
		}
		return $r;
	}

	/** Percorso SFTP: relativo alla cartella dell'utente, salvo che la cartella scelta cominci con "/". */
	private static function remoto( $d, $nome ) {
		$cart = rtrim( (string) $d['cartella'], '/' );
		if ( $cart === '' ) {
			return ( isset( $d['cartella'][0] ) && $d['cartella'][0] === '/' ? '/' : '' ) . $nome;
		}
		return "$cart/$nome";
	}

	/** Quanto c'e' gia' sul server (0 se non c'e'). */
	private static function quanto( $d, $nome ) {
		if ( $d['tipo'] === 'sftp' ) {
			$s = self::sftp( $d );
			list( $n ) = self::prova_ftp(
				function () use ( $s, $d, $nome ) {
					return $s->filesize( self::remoto( $d, $nome ) );
				}
			);
			return max( 0, (int) $n );
		}
		if ( $d['tipo'] === 'ftps' ) {
			// filesize() non accetta un contesto (non controllerebbe il certificato): la misura arriva dalla notifica del
			// wrapper, che fa SIZE aprendo il file in lettura
			$url    = self::ftps_url( $d, $nome );
			$misura = 0;
			$ctx    = self::ftps_contesto( $d );
			stream_context_set_params(
				$ctx,
				array(
					'notification' => function ( $codice, $gravita, $messaggio, $numero, $fatti, $totale ) use ( &$misura ) {
						if ( $codice === STREAM_NOTIFY_FILE_SIZE_IS ) {
							$misura = (int) $totale;
						}
					},
				)
			);
			self::prova_ftp(
				function () use ( $url, $ctx ) {
					$h = fopen( $url, 'rb', false, $ctx );
					if ( $h ) {
						fclose( $h );
					}
					return true;
				}
			);
			return max( 0, $misura );
		}
		$f = self::ftp( $d );
		list( $n ) = self::prova_ftp(
			function () use ( $f, $nome ) {
				return ftp_size( $f, $nome );
			}
		);
		return max( 0, (int) $n );
	}

	/** Un pezzo in coda al file remoto (si scrive come nome.parte e alla fine si rinomina). Vero quando e' tutto su. */
	public static function carica( $d, $file, $nome, &$s ) {
		$tot = filesize( $file );
		$da  = isset( $s['fatti'] ) ? self::quanto( $d, "$nome.parte" ) : 0;
		if ( isset( $s['fatti'] ) && $da < $s['fatti'] ) {
			// interrotti subito dopo la rinomina: il .parte non c'e' piu' ma il file finale e' completo (misura giusta)
			if ( $da === 0 && self::quanto( $d, $nome ) === $tot ) {
				return true;
			}
			// il server non tiene quello che si aggiunge in coda: ripartire sarebbe un giro senza fine
			throw new Trasloco\Errore( __( 'The server does not keep what is added to a file: resumable upload is not possible there.', 'backmason' ) );
		}
		if ( $da > $tot ) {
			$da = 0;
		}
		$lungo = min( self::PARTE, $tot - $da );
		if ( $lungo > 0 ) {
			if ( $d['tipo'] === 'sftp' ) {
				$dati = (string) file_get_contents( $file, false, null, $da, $lungo );
				$dove = self::remoto( $d, "$nome.parte" );
				self::su_sftp(
					$d,
					function ( $sftp ) use ( $dove, $dati, $da ) {
						// si scrive alla posizione giusta (da capo: il file si tronca)
						return $sftp->put( $dove, $dati, phpseclib3\Net\SFTP::SOURCE_STRING, $da > 0 ? $da : -1 );
					}
				);
			} elseif ( $d['tipo'] === 'ftps' ) {
				$dati = (string) file_get_contents( $file, false, null, $da, $lungo );
				$url  = self::ftps_url( $d, "$nome.parte" );
				if ( $da === 0 ) {
					self::ftps_nomi( $d );   // la cartella c'e' (si crea)
				}
				self::ftps(
					$d,
					function () use ( $url, $d, $dati, $da ) {
						$h = fopen( $url, $da > 0 ? 'ab' : 'wb', false, self::ftps_contesto( $d ) );
						if ( ! $h ) {
							return false;
						}
						$scritti = fwrite( $h, $dati );
						fclose( $h );
						return $scritti === strlen( $dati ) ? true : false;
					}
				);
			} else {
				// l'estensione ftp accoda un file intero: il pezzo si prepara accanto al backup (cartella protetta)
				$pezzo = $file . '.pezzo';
				if ( file_put_contents( $pezzo, (string) file_get_contents( $file, false, null, $da, $lungo ) ) !== $lungo ) {
					@unlink( $pezzo );
					throw new Trasloco\Errore( __( 'Could not write the work file (disk full?).', 'backmason' ) );
				}
				try {
					$f = self::ftp( $d );
					self::esegui(
						function () use ( $f, $nome, $pezzo, $da ) {
							return $da > 0 ? ftp_append( $f, "$nome.parte", $pezzo, FTP_BINARY ) : ftp_put( $f, "$nome.parte", $pezzo, FTP_BINARY );
						}
					);
				} finally {
					@unlink( $pezzo );
				}
			}
		}
		$s['fatti'] = $da + $lungo;
		if ( $d['tipo'] === 'sftp' && $lungo > 0 && self::quanto( $d, "$nome.parte" ) !== $s['fatti'] ) {
			unset( $s['fatti'] );   // il prossimo tentativo riparte da capo
			throw new Trasloco\Errore( __( 'The file on the server does not have the right size.', 'backmason' ) );
		}
		if ( $s['fatti'] < $tot ) {
			return false;
		}
		if ( $lungo > 0 && self::quanto( $d, "$nome.parte" ) !== $tot ) {   // se in questo giro non si e' scritto, la misura e' quella appena letta
			throw new Trasloco\Errore( __( 'The file on the server does not have the right size.', 'backmason' ) );
		}
		// se il file finale c'e' gia' (un giro interrotto dopo la rinomina): con la misura giusta e' fatto, altrimenti si toglie
		// (la rinomina non sovrascrive su tutti i server). La misura basta perche' i nomi dei backup sono unici (data e ora piu'
		// una parte casuale, o un nome che l'utente sceglie una volta): un file con lo stesso nome e la stessa misura e' lo stesso
		$esiste = self::quanto( $d, $nome );
		if ( $esiste === $tot ) {
			self::elimina( $d, "$nome.parte" );
			return true;
		}
		if ( $esiste > 0 ) {
			self::elimina( $d, $nome );
		}
		if ( $d['tipo'] === 'sftp' ) {
			$da_nome = self::remoto( $d, "$nome.parte" );
			$a_nome  = self::remoto( $d, $nome );
			self::su_sftp(
				$d,
				function ( $sftp ) use ( $da_nome, $a_nome ) {
					return $sftp->rename( $da_nome, $a_nome );
				}
			);
		} elseif ( $d['tipo'] === 'ftps' ) {
			$da_url = self::ftps_url( $d, "$nome.parte" );
			$a_url  = self::ftps_url( $d, $nome );
			self::ftps(
				$d,
				function () use ( $da_url, $a_url, $d ) {
					return rename( $da_url, $a_url, self::ftps_contesto( $d ) );
				}
			);
		} else {
			$f = self::ftp( $d );
			self::esegui(
				function () use ( $f, $nome ) {
					return ftp_rename( $f, "$nome.parte", $nome );
				}
			);
		}
		return true;
	}

	/** nome => byte dei file sotto il prefisso. */
	public static function elenco( $d, $prefisso ) {
		if ( $d['tipo'] === 'sftp' ) {
			$cart = rtrim( (string) $d['cartella'], '/' );
			$cart = $cart === '' ? ( isset( $d['cartella'][0] ) && $d['cartella'][0] === '/' ? '/' : '.' ) : $cart;
			$nomi = self::su_sftp(
				$d,
				function ( $sftp ) use ( $cart ) {
					if ( ! $sftp->is_dir( $cart ) && ! $sftp->mkdir( $cart, -1, true ) ) {   // SFTP non la crea da solo
						return false;
					}
					return $sftp->nlist( $cart );
				}
			);
		} elseif ( $d['tipo'] === 'ftps' ) {
			$nomi = self::ftps_nomi( $d );
		} else {
			$f    = self::ftp( $d );
			$nomi = self::esegui(
				function () use ( $f ) {
					return ftp_nlist( $f, '.' );
				}
			);
		}
		$out = array();
		foreach ( $nomi as $n ) {
			$n = basename( trim( (string) $n ) );
			if ( $n !== '' && $n !== '.' && $n !== '..' && ( $prefisso === '' || strpos( $n, $prefisso ) === 0 ) && substr( $n, -6 ) !== '.parte' ) {
				$out[ $n ] = self::quanto( $d, $n );
			}
		}
		return $out;
	}

	public static function elimina( $d, $nome ) {
		if ( $d['tipo'] === 'sftp' ) {
			$dove = self::remoto( $d, $nome );
			self::su_sftp(
				$d,
				function ( $sftp ) use ( $dove ) {
					return $sftp->delete( $dove, false );
				}
			);
			return;
		}
		if ( $d['tipo'] === 'ftps' ) {
			$url = self::ftps_url( $d, $nome );
			self::ftps(
				$d,
				function () use ( $url, $d ) {
					return unlink( $url, self::ftps_contesto( $d ) );
				}
			);
			return;
		}
		$f = self::ftp( $d );
		self::esegui(
			function () use ( $f, $nome ) {
				return ftp_delete( $f, $nome );
			}
		);
	}

	public static function scarica( $d, $nome, $destinazione, $totale ) {
		clearstatcache();
		$da = is_file( $destinazione ) ? filesize( $destinazione ) : 0;
		if ( $da < $totale ) {
			$lungo = min( $totale - $da, self::PARTE );
			if ( $d['tipo'] === 'sftp' ) {
				$dove = self::remoto( $d, $nome );
				$r    = (string) self::su_sftp(
					$d,
					function ( $sftp ) use ( $dove, $da, $lungo ) {
						return $sftp->get( $dove, false, $da, $lungo );
					}
				);
				$scritti = file_put_contents( $destinazione, $r, FILE_APPEND );
			} elseif ( $d['tipo'] === 'ftps' ) {
				$scritti = self::scarica_ftps( $d, $nome, $destinazione, $da, $lungo );
			} else {
				$scritti = self::scarica_ftp( $d, $nome, $destinazione, $da, $lungo );
			}
			if ( $scritti !== $lungo ) {
				throw new Trasloco\Errore( __( 'Incomplete download.', 'backmason' ) );
			}
			$da += $lungo;
		}
		return $da >= $totale;
	}

	/** FTPS: si apre il file dalla posizione giusta (resume_pos), si legge un pezzo e si chiude. Restituisce i byte aggiunti. */
	private static function scarica_ftps( $d, $nome, $destinazione, $da, $lungo ) {
		$url = self::ftps_url( $d, $nome );
		return (int) self::ftps(
			$d,
			function () use ( $url, $d, $destinazione, $da, $lungo ) {
				$h = fopen( $url, 'rb', false, self::ftps_contesto( $d, array( 'resume_pos' => $da ) ) );
				if ( ! $h ) {
					return false;
				}
				$fuori = fopen( $destinazione, 'ab' );
				$presi = 0;
				while ( $presi < $lungo && ! feof( $h ) ) {
					$b = fread( $h, min( 65536, $lungo - $presi ) );
					if ( $b === false || $b === '' ) {
						break;
					}
					$presi += fwrite( $fuori, $b );
				}
				fclose( $fuori );
				fclose( $h );
				return $presi;
			}
		);
	}

	/**
	 * FTP riprende da una posizione ma non si ferma da solo: si legge senza bloccare fino a un pezzo, poi si chiude il
	 * collegamento e si tiene solo quanto serviva. Restituisce i byte aggiunti.
	 */
	private static function scarica_ftp( $d, $nome, $destinazione, $da, $lungo ) {
		$f = self::ftp( $d );
		$h = fopen( $destinazione, 'c+b' );
		if ( ! $h ) {
			return 0;
		}
		try {
			fseek( $h, $da );
			$stato = self::esegui(
				function () use ( $f, $h, $nome, $da, $lungo ) {
					$stato = ftp_nb_fget( $f, $h, $nome, FTP_BINARY, $da );
					while ( $stato === FTP_MOREDATA && ftell( $h ) - $da < $lungo ) {
						$stato = ftp_nb_continue( $f );
					}
					return $stato === FTP_FAILED ? false : $stato;
				}
			);
			$presi = min( $lungo, ftell( $h ) - $da );
			ftruncate( $h, $da + $presi );
		} finally {
			fclose( $h );
			if ( ! isset( $stato ) || $stato === FTP_MOREDATA ) {
				$f = null;
				self::abbandona();   // trasferimento a meta': quella connessione non si riusa (e dire QUIT al server che sta ancora mandando non serve)
			}
		}
		return $presi;
	}
}
