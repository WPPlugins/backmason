<?php
/**
 * Copie fuori dal sito: Google Drive, S3 (e compatibili), FTP, FTPS, SFTP, email. Le credenziali stanno in un file nella cartella dei
 * backup (mai nel database: finirebbero dentro i backup). Invii e scaricamenti vanno in coda, un pezzo alla volta.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).
// phpcs:disable PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- API address of the storage chosen by the user, not remote content of the plugin.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Cloud {
	const EVENTO = 'trasloco_cloud';
	const CAMPI  = array(
		'tipo' => '', 'endpoint' => '', 'regione' => 'us-east-1', 'bucket' => '', 'chiave' => '', 'segreto' => '',
		'host' => '', 'porta' => '', 'utente' => '', 'password' => '', 'cartella' => '', 'impronta' => '', 'autofirmato' => false,
		'email' => '', 'limite' => 20, 'automatico' => true, 'tieni' => 5,
	);

	public static function avvia() {
		add_action( self::EVENTO, array( __CLASS__, 'giro' ) );
		add_action( 'backmason_copia_fatta', array( __CLASS__, 'dopo_copia' ) );
	}

	private static function file( $n ) {
		return Trasloco_Cartelle::prepara()['backup'] . "/.$n.php";
	}

	public static function impostazioni() {
		return (array) Trasloco_Cartelle::leggi( self::file( 'cloud' ) ) + self::CAMPI;
	}

	/** Salva (gia' controllato il permesso). I segreti lasciati vuoti restano quelli di prima. */
	public static function salva( $d ) {
		$prima = self::impostazioni();
		$n     = array();
		foreach ( self::CAMPI as $k => $def ) {
			$n[ $k ] = isset( $d[ $k ] ) ? trim( (string) $d[ $k ] ) : '';
		}
		$segreti = array( 'segreto', 'password' );
		foreach ( $segreti as $k ) {
			// il segreto di prima vale solo verso lo stesso posto: cambiando server va riscritto
			if ( $n[ $k ] === '' && $n['tipo'] === $prima['tipo'] && $n['host'] === $prima['host'] && $n['endpoint'] === $prima['endpoint'] ) {
				$n[ $k ] = $prima[ $k ];
			}
		}
		$n['tipo']       = in_array( $n['tipo'], array( '', 'gdrive', 's3', 'ftp', 'ftps', 'sftp', 'email' ), true ) ? $n['tipo'] : '';
		$n['regione']    = preg_replace( '/[^a-z0-9-]/i', '', $n['regione'] ) ?: 'us-east-1';
		$n['automatico'] = ! empty( $d['automatico'] );
		$n['autofirmato'] = $n['tipo'] === 'ftps' && ! empty( $d['autofirmato'] );   // FTPS: di norma il certificato del server si controlla
		$n['tieni']      = max( 1, (int) $n['tieni'] ?: 5 );
		$n['limite']     = max( 1, (int) $n['limite'] ?: 20 );   // quanto accetta la casella di posta di chi la riceve
		$n['porta']      = (int) $n['porta'] ?: ( $n['tipo'] === 'sftp' ? 22 : 21 );
		$n['email']      = sanitize_email( $n['email'] );
		$n['cartella']   = str_replace( array( '"', "\r", "\n", '..' ), '', $n['cartella'] );
		// la chiave ricordata vale per quel server: su un altro si rilegge
		$stesso        = $n['tipo'] === $prima['tipo'] && $n['host'] === $prima['host'] && $n['porta'] === (int) $prima['porta'];
		$n['impronta'] = strtolower( preg_replace( '/[^0-9a-f]/i', '', isset( $d['impronta'] ) ? $n['impronta'] : ( $stesso ? $prima['impronta'] : '' ) ) );
		if ( $n['tipo'] !== 'sftp' || strlen( $n['impronta'] ) !== 32 || ( ! $stesso && $n['impronta'] === $prima['impronta'] ) ) {
			$n['impronta'] = '';
		}
		if ( $n['tipo'] === 's3' ) {
			if ( $n['endpoint'] === '' ) {
				$n['endpoint'] = 'https://s3.' . $n['regione'] . '.amazonaws.com';
			}
			$u = wp_parse_url( $n['endpoint'] );
			if ( empty( $u['host'] ) || ( $u['scheme'] ?? '' ) !== 'https' ) {
				throw new Trasloco\Errore( __( 'The S3 address must start with https://.', 'backmason' ) );
			}
			$n['endpoint'] = rtrim( $n['endpoint'], '/' );
			if ( ! preg_match( '/^[A-Za-z0-9._-]{3,63}$/', $n['bucket'] ) || $n['chiave'] === '' || $n['segreto'] === '' ) {
				throw new Trasloco\Errore( __( 'Bucket, access key and secret key are required.', 'backmason' ) );
			}
		} elseif ( in_array( $n['tipo'], array( 'ftp', 'ftps', 'sftp' ), true ) ) {
			$no = Trasloco_Ftp::impedimento( $n );
			if ( $no !== null ) {
				throw new Trasloco\Errore( $no );
			}
			if ( ! preg_match( '/^[A-Za-z0-9.-]+$/', $n['host'] ) || $n['utente'] === '' ) {
				throw new Trasloco\Errore( __( 'The server name (without ftp://) and the user are required.', 'backmason' ) );
			}
			if ( $n['tipo'] === 'sftp' && $n['impronta'] === '' ) {
				$n['impronta'] = Trasloco_Ftp::impronta( $n );
			}
		} elseif ( $n['tipo'] === 'email' && $n['email'] === '' ) {
			throw new Trasloco\Errore( __( 'An email address is required.', 'backmason' ) );
		}
		Trasloco_Cartelle::scrivi( self::file( 'cloud' ), $n );
		if ( $prima['tipo'] !== $n['tipo'] ) {
			Trasloco_Oauth::scollega();   // il permesso sull'account non resta quando non serve piu'
		}
		return $n;
	}

	private static function classe( $d ) {
		$classi = array( 'gdrive' => 'Trasloco_Drive', 's3' => 'Trasloco_S3' );
		return $classi[ $d['tipo'] ] ?? 'Trasloco_Ftp';
	}

	/** Il nome del file nel cloud (per S3 con la cartella davanti). */
	private static function remoto( $d, $nome ) {
		$p = $d['tipo'] === 's3' ? trim( $d['cartella'], '/' ) : '';
		return $p === '' ? $nome : "$p/$nome";
	}

	/** I backup che stanno nel cloud: array nome => byte. */
	public static function elenco( $d = null ) {
		$d = $d ?: self::impostazioni();
		if ( $d['tipo'] === '' || $d['tipo'] === 'email' ) {
			return array();
		}
		$p   = self::remoto( $d, '' );
		$out = array();
		foreach ( call_user_func( array( self::classe( $d ), 'elenco' ), $d, $p ) as $n => $byte ) {
			$n = substr( $n, strlen( $p ) );
			if ( preg_match( '/^[^\/\\\\]+\.(trasloco|wpress)$/i', $n ) && sanitize_file_name( $n ) === $n ) {
				$out[ $n ] = $byte;
			}
		}
		return $out;
	}

	public static function coda() {
		return array_values( (array) Trasloco_Cartelle::leggi( self::file( 'cloud-coda' ) ) );
	}

	/** Legge, cambia e riscrive la coda sotto il suo lucchetto (breve: non e' quello di chi trasferisce). */
	private static function cambia_coda( $f ) {
		$h = fopen( Trasloco_Cartelle::prepara()['backup'] . '/.coda.lock', 'c' );
		if ( ! $h || ! flock( $h, LOCK_EX ) ) {
			throw new Trasloco\Errore( __( 'Cannot write the queue.', 'backmason' ) );
		}
		try {
			Trasloco_Cartelle::scrivi( self::file( 'cloud-coda' ), array_values( $f( self::coda() ) ) );
		} finally {
			flock( $h, LOCK_UN );
			fclose( $h );
		}
	}

	/** Dove punta la destinazione: se cambia, i lavori in coda non la seguono. */
	private static function dove( $d ) {
		return hash( 'sha256', implode( '|', array( $d['tipo'], $d['endpoint'], $d['bucket'], $d['host'], $d['porta'], $d['utente'], $d['chiave'], $d['cartella'], $d['email'],
			$d['tipo'] === 'gdrive' ? (string) ( Trasloco_Oauth::stato( $d )['collegamento'] ?? '' ) : '' ) ) );
	}

	/** Mette in coda un invio ('su') o uno scaricamento ('giu'). */
	public static function accoda( $azione, $nome, $totale = 0 ) {
		$d = self::impostazioni();
		if ( $d['tipo'] === '' ) {
			throw new Trasloco\Errore( __( 'First choose where to send the copies.', 'backmason' ) );
		}
		$dove = self::dove( $d );
		self::cambia_coda( function ( $c ) use ( $azione, $nome, $totale, $dove ) {
			foreach ( $c as $x ) {
				if ( $x['azione'] === $azione && $x['nome'] === $nome && $x['dove'] === $dove ) {
					return $c;
				}
			}
			$c[] = array( 'id' => bin2hex( random_bytes( 8 ) ), 'dove' => $dove, 'azione' => $azione, 'nome' => $nome, 'totale' => (int) $totale, 'stato' => array(), 'errori' => 0, 'percento' => 0 );
			return $c;
		} );
		if ( ! wp_next_scheduled( self::EVENTO ) ) {
			wp_schedule_single_event( time() + 30, self::EVENTO );
		}
	}

	public static function dopo_copia( $nome ) {
		$d = self::impostazioni();
		if ( $d['tipo'] !== '' && $d['automatico'] ) {
			self::accoda( 'su', $nome );
		}
	}

	/** Lavora sulla coda per $budget secondi. Restituisce la coda rimasta. */
	public static function avanti( $budget = 15.0 ) {
		$h = @fopen( Trasloco_Cartelle::prepara()['backup'] . '/.cloud.lock', 'c' );
		if ( ! $h || ! flock( $h, LOCK_EX | LOCK_NB ) ) {
			return self::coda();
		}
		try {
			$fine = microtime( true ) + $budget;
			do {
				$c = self::coda();
				if ( ! $c ) {
					break;
				}
				$x = $c[0];
				try {
					$fatto = self::passo( $x );
					$x['errori'] = 0;
				} catch ( Throwable $e ) {
					$x['errori']++;
					$x['messaggio'] = $e->getMessage();
					$fatto          = false;
					if ( $x['errori'] >= 3 ) {
						self::fallito( $x, $e->getMessage() );
						$fatto = null;
					}
				}
				self::cambia_coda( function ( $c ) use ( $x, $fatto ) {
					foreach ( $c as $k => $v ) {
						if ( $v['id'] === $x['id'] ) {
							if ( $fatto === false ) {
								$c[ $k ] = $x;
							} else {
								unset( $c[ $k ] );
							}
						}
					}
					return $c;
				} );
			} while ( microtime( true ) < $fine && empty( $x['errori'] ) );
		} finally {
			flock( $h, LOCK_UN );
			fclose( $h );
		}
		return self::coda();
	}

	public static function giro() {
		if ( ! wp_next_scheduled( self::EVENTO ) ) {   // prima di lavorare: se la richiesta viene uccisa, si riparte
			wp_schedule_single_event( time() + 120, self::EVENTO );
		}
		if ( ! self::avanti( 20 ) ) {
			wp_clear_scheduled_hook( self::EVENTO );
		}
	}

	/** Un pezzo del primo lavoro in coda; vero quando e' finito. */
	private static function passo( &$x ) {
		$d    = self::impostazioni();
		$cart = Trasloco_Cartelle::prepara();
		if ( $x['dove'] !== self::dove( $d ) ) {
			$x['errori'] = 2;   // inutile riprovare
			@unlink( $cart['backup'] . '/.scarico-' . md5( $x['nome'] ) );
			$x['stato'] = array();
			throw new Trasloco\Errore( __( 'The destination has changed: queue it again.', 'backmason' ) );
		}
		if ( $x['azione'] === 'su' ) {
			$file = Trasloco_Cartelle::file_backup( $x['nome'] );
			if ( ! $file ) {
				throw new Trasloco\Errore( __( 'The file is no longer there.', 'backmason' ) );
			}
			if ( $d['tipo'] === 'email' ) {
				self::per_email( $d, $file );
				Trasloco_Registro::scrivi( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Copy sent by email: %s', 'backmason' ), $x['nome'] ) );
				return true;
			}
			$fatto         = call_user_func_array( array( self::classe( $d ), 'carica' ), array( $d, $file, self::remoto( $d, $x['nome'] ), &$x['stato'] ) );
			$x['percento'] = $fatto ? 100 : (int) ( 100 * ( $x['stato']['fatti'] ?? 0 ) / max( 1, filesize( $file ) ) );
			if ( $fatto ) {
				Trasloco_Registro::scrivi( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Copy sent to the cloud: %s', 'backmason' ), $x['nome'] ) );
				self::sfoltisci( $d );
			}
			return $fatto;
		}
		$tmp           = $cart['backup'] . '/.scarico-' . md5( $x['nome'] );
		$fatto         = call_user_func( array( self::classe( $d ), 'scarica' ), $d, self::remoto( $d, $x['nome'] ), $tmp, $x['totale'] );
		clearstatcache();
		$x['percento'] = (int) ( 100 * filesize( $tmp ) / max( 1, $x['totale'] ) );
		if ( $fatto ) {
			$nome = $x['nome'];
			try {   // prima di metterlo fra i backup: e' un archivio intero? (testata, indice e fine)
				Trasloco\Origini::apri( $tmp, null )->chiudi();
			} catch ( Trasloco\Errore $e ) {
				// un archivio cifrato qui non si apre (la password non c'e'): e' l'unico errore che non lo fa scartare
				if ( $e->getMessage() !== __( 'The file is encrypted: a password is required.', 'backmason' ) ) {
					@unlink( $tmp );
					throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The downloaded file is not a complete backup: %s', 'backmason' ), $e->getMessage() ) );
				}
			}
			if ( is_file( $cart['backup'] . '/' . $nome ) ) {
				$nome = 'cloud-' . gmdate( 'Ymd-His' ) . "-$nome";
			}
			if ( ! rename( $tmp, $cart['backup'] . '/' . $nome ) ) {
				throw new Trasloco\Errore( __( 'Could not save the downloaded file.', 'backmason' ) );
			}
			Trasloco_Registro::scrivi( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Downloaded from the cloud: %s', 'backmason' ), $nome ) );
		}
		return $fatto;
	}

	private static function fallito( $x, $motivo ) {
		$cosa = $x['azione'] === 'su' ? __( 'Upload to the cloud', 'backmason' ) : __( 'Download from the cloud', 'backmason' );
		Trasloco_Registro::scrivi( sprintf( /* translators: %1$s, %2$s, %3$s: names, numbers or messages filled in at run time. */ __( '%1$s failed: %2$s. %3$s', 'backmason' ), $cosa, $x['nome'], $motivo ), true );
		$d = self::impostazioni();
		if ( $x['azione'] === 'su' && $d['tipo'] === 's3' && ! empty( $x['stato']['upload'] ) ) {
			try {
				Trasloco_S3::abbandona( $d, self::remoto( $d, $x['nome'] ), $x['stato'] );
			} catch ( Throwable $e ) {
				unset( $e );   // il caricamento a meta' resta nel bucket
			}
		}
		if ( $x['azione'] === 'giu' ) {
			@unlink( Trasloco_Cartelle::prepara()['backup'] . '/.scarico-' . md5( $x['nome'] ) );
		}
		$a = Trasloco_Programma::impostazioni()['email'];
		if ( $a !== '' ) {
			wp_mail( $a, sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( '[Backmason] %1$s FAILED - %2$s', 'backmason' ), $cosa, wp_parse_url( home_url(), PHP_URL_HOST ) ), "{$x['nome']}: $motivo" );
		}
	}

	private static function per_email( $d, $file ) {
		if ( filesize( $file ) > $d['limite'] * 1048576 ) {
			throw new Trasloco\Errore( sprintf( /* translators: %d: names, numbers or messages filled in at run time. */ __( 'The file is larger than %d MB: it cannot be sent by email.', 'backmason' ), $d['limite'] ) );
		}
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! wp_mail( $d['email'], sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '[Backmason] Copy of %s', 'backmason' ), $host ), sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The copy of %s is attached.', 'backmason' ), home_url() ), '', array( $file ) ) ) {
			throw new Trasloco\Errore( __( 'The email was not sent.', 'backmason' ) );
		}
	}

	/** Nel cloud tiene le ultime N copie automatiche di questo sito. */
	private static function sfoltisci( $d ) {
		$mie = array_filter( array_keys( self::elenco( $d ) ), array( 'Trasloco_Programma', 'mia' ) );
		rsort( $mie );   // il nome contiene data e ora
		foreach ( array_slice( $mie, $d['tieni'] ) as $n ) {
			call_user_func( array( self::classe( $d ), 'elimina' ), $d, self::remoto( $d, $n ) );
		}
	}
}
