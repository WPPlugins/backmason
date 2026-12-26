<?php
/**
 * Collegamento a Google Drive senza server nostri: il "codice dispositivo". Il sito chiede un codice, chi
 * amministra lo scrive nella pagina di Google, il sito ritira i permessi. Stanno in .token.php nella
 * cartella dei backup (mai nel database).
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Oauth {
	// l'app registrata per Backmason: le chiavi le mette la build
	const APP = array(
		'gdrive'   => array( 'id' => '346792345544-3fc3q26obetu1k74ntmk8jcq027r3hhu.apps.googleusercontent.com', 'segreto' => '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' ), // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- OAuth client ID, not a remote file.
	);

	/** Indirizzi del servizio. */
	public static function indirizzo( $tipo, $quale ) {
		$veri = array(
			'gdrive'   => array(
				'codice' => 'https://oauth2.googleapis.com/device/code',
				'token'  => 'https://oauth2.googleapis.com/token',
				'api'    => 'https://www.googleapis.com',
				'ambito' => 'https://www.googleapis.com/auth/drive.file',
			),
		);
		return $veri[ $tipo ][ $quale ];
	}

	/** L'app del servizio. */
	public static function app( $d ) {
		return self::APP[ $d['tipo'] ];
	}

	private static function file() {
		return Trasloco_Cartelle::prepara()['backup'] . '/.token.php';
	}

	/** Quello che sappiamo del collegamento, solo se e' di questo servizio e di questa app. */
	public static function stato( $d ) {
		$t = (array) Trasloco_Cartelle::leggi( self::file() );
		return isset( $t['tipo'], $t['app'] ) && $t['tipo'] === $d['tipo'] && $t['app'] === self::app( $d )['id'] ? $t : array();
	}

	public static function collegato( $d ) {
		return ! empty( self::stato( $d )['refresh'] );
	}

	/** Legge, cambia e riscrive il file del collegamento sotto il suo lucchetto. */
	public static function con_stato( $d, $f ) {
		$h = fopen( Trasloco_Cartelle::prepara()['backup'] . '/.token.lock', 'c' );
		if ( ! $h || ! flock( $h, LOCK_EX ) ) {
			throw new Trasloco\Errore( __( 'Cannot write the account connection.', 'backmason' ) );
		}
		try {
			$t = self::stato( $d ) + array( 'tipo' => $d['tipo'], 'app' => self::app( $d )['id'] );
			$r = $f( $t );
			Trasloco_Cartelle::scrivi( self::file(), $t );
			return $r;
		} finally {
			flock( $h, LOCK_UN );
			fclose( $h );
		}
	}

	public static function scollega() {
		@unlink( self::file() );
	}

	/** Una richiesta HTTP con le funzioni di WordPress. $testate = righe "Nome: valore". Restituisce array( codice, testate, corpo ). */
	public static function http( $metodo, $url, $testate = array(), $corpo = null, $segui = false ) {
		$h = array();
		foreach ( $testate as $riga ) {
			$p = explode( ':', $riga, 2 );
			$h[ trim( $p[0] ) ] = isset( $p[1] ) ? trim( $p[1] ) : '';
		}
		// senza corpo WordPress non manda la lunghezza, e Google risponde 411
		if ( ( $metodo === 'PUT' || $metodo === 'POST' ) && (string) $corpo === '' ) {
			$h['Content-Length'] = '0';
		}
		$r = wp_remote_request( $url, array(
			'method'      => $metodo,
			'headers'     => $h,
			'body'        => $corpo,
			'timeout'     => 300,
			'redirection' => $segui ? 5 : 0,   // il 308 di Google ("continua a caricare") deve arrivare cosi' com'e'
			'httpversion' => '1.1',
		) );
		if ( is_wp_error( $r ) ) {
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot talk to the cloud: %s', 'backmason' ), $r->get_error_message() ) );
		}
		$lette = array();
		foreach ( wp_remote_retrieve_headers( $r ) as $k => $v ) {
			$lette[ strtolower( $k ) ] = is_array( $v ) ? end( $v ) : $v;
		}
		return array( (int) wp_remote_retrieve_response_code( $r ), $lette, (string) wp_remote_retrieve_body( $r ) );
	}

	public static function errore_http( $codice, $corpo ) {
		$j = json_decode( $corpo, true );
		$m = '';
		if ( is_array( $j ) ) {
			$m = $j['error_description'] ?? ( $j['error']['message'] ?? ( $j['error'] ?? '' ) );
		}
		return new Trasloco\Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'The cloud answered %1$s. %2$s', 'backmason' ), $codice, is_string( $m ) ? substr( $m, 0, 200 ) : '' ) );
	}

	private static function modulo( $url, $campi ) {
		list( $codice, , $r ) = self::http( 'POST', $url, array( 'Content-Type: application/x-www-form-urlencoded' ), http_build_query( $campi, '', '&' ) );
		return array( $codice, (array) json_decode( $r, true ), $r );
	}

	/** Campi che identificano l'app nelle richieste del gettone. */
	private static function chi( $d ) {
		$app = self::app( $d );
		return array( 'client_id' => $app['id'], 'client_secret' => $app['segreto'] );
	}

	/** Chiede il codice da scrivere nella pagina di Google. */
	public static function inizia( $d ) {
		list( $codice, $j, $r ) = self::modulo( self::indirizzo( $d['tipo'], 'codice' ), array( 'client_id' => self::app( $d )['id'], 'scope' => self::indirizzo( $d['tipo'], 'ambito' ) ) );
		$dove = (string) ( $j['verification_url'] ?? ( $j['verification_uri'] ?? '' ) );
		if ( $codice !== 200 || empty( $j['device_code'] ) || empty( $j['user_code'] ) || $dove === '' ) {
			throw self::errore_http( $codice, $r );
		}
		$passo = max( 1, (int) ( $j['interval'] ?? 5 ) );
		self::con_stato( $d, function ( &$t ) use ( $j, $passo ) {
			$t['attesa'] = array( 'codice' => $j['device_code'], 'passo' => $passo, 'dopo' => time() + $passo, 'scade' => time() + (int) ( $j['expires_in'] ?? 900 ) );
		} );
		return array( 'codice' => (string) $j['user_code'], 'dove' => $dove, 'passo' => $passo );
	}

	/** Una domanda sola: l'ha gia' scritto? */
	public static function controlla( $d ) {
		$esito = self::con_stato( $d, function ( &$t ) use ( $d ) {
			$a = $t['attesa'] ?? null;
			if ( ! $a || $a['scade'] < time() ) {
				unset( $t['attesa'] );
				return __( 'The code has expired: connect again.', 'backmason' );
			}
			if ( time() < $a['dopo'] ) {
				return array( 'fatto' => false, 'passo' => $a['passo'] );
			}
			list( $codice, $j, $r ) = self::modulo( self::indirizzo( $d['tipo'], 'token' ), self::chi( $d ) + array( 'device_code' => $a['codice'], 'grant_type' => 'urn:ietf:params:oauth:grant-type:device_code' ) );
			$e = (string) ( $j['error'] ?? '' );
			if ( $e === 'authorization_pending' || $e === 'slow_down' ) {
				$t['attesa']['passo'] += $e === 'slow_down' ? 5 : 0;
				$t['attesa']['dopo']   = time() + $t['attesa']['passo'];
				return array( 'fatto' => false, 'passo' => $t['attesa']['passo'] );
			}
			unset( $t['attesa'] );
			if ( $codice !== 200 || empty( $j['refresh_token'] ) || empty( $j['access_token'] ) ) {
				return self::errore_http( $codice, $r )->getMessage();
			}
			unset( $t['cartella'] );
			$t['refresh']      = $j['refresh_token'];
			$t['access']       = $j['access_token'];
			$t['scade']        = time() + (int) ( $j['expires_in'] ?? 3600 );
			$t['collegamento'] = bin2hex( random_bytes( 8 ) );   // cambia solo ricollegando: i lavori in coda lo seguono
			return array( 'fatto' => true );
		} );
		if ( is_string( $esito ) ) {   // dopo aver salvato il file: il codice consumato non resta
			throw new Trasloco\Errore( $esito );
		}
		return $esito;
	}

	/** Il gettone per le richieste; si rinnova quando sta per scadere o quando il servizio lo rifiuta. */
	public static function gettone( $d, $rinnova = false ) {
		$t = self::stato( $d );
		if ( empty( $t['refresh'] ) ) {
			throw new Trasloco\Errore( __( 'Connect the account first (Cloud tab).', 'backmason' ) );
		}
		if ( ! $rinnova && ! empty( $t['access'] ) && $t['scade'] > time() + 60 ) {
			return $t['access'];
		}
		$esito = self::con_stato( $d, function ( &$t ) use ( $d ) {
			list( $codice, $j, $r ) = self::modulo( self::indirizzo( $d['tipo'], 'token' ), self::chi( $d ) + array( 'refresh_token' => $t['refresh'], 'grant_type' => 'refresh_token' ) );
			if ( ( $j['error'] ?? '' ) === 'invalid_grant' ) {
				unset( $t['refresh'], $t['access'] );
				return false;
			}
			if ( $codice !== 200 || empty( $j['access_token'] ) ) {
				throw self::errore_http( $codice, $r );
			}
			$t['access'] = $j['access_token'];
			$t['scade']  = time() + (int) ( $j['expires_in'] ?? 3600 );
			if ( ! empty( $j['refresh_token'] ) ) {   // se il servizio ne da' uno nuovo
				$t['refresh'] = $j['refresh_token'];
			}
			return $t['access'];
		} );
		if ( $esito === false ) {
			throw new Trasloco\Errore( __( 'The account connection is no longer valid: connect it again (Cloud tab).', 'backmason' ) );
		}
		return $esito;
	}

	/** Richiesta con il gettone; se e' rifiutato si rinnova una volta. $ok = risposte buone. */
	public static function chiedi( $d, $metodo, $url, $testate = array(), $corpo = null, $ok = array( 200 ) ) {
		for ( $giro = 0; ; $giro++ ) {
			list( $codice, $h, $r ) = self::http( $metodo, $url, array_merge( $testate, array( 'Authorization: Bearer ' . self::gettone( $d, $giro > 0 ) ) ), $corpo );
			if ( $codice !== 401 || $giro > 0 ) {
				break;
			}
		}
		if ( ! in_array( $codice, $ok, true ) ) {
			throw self::errore_http( $codice, $r );
		}
		return array( $codice, $h, $r );
	}

	/** Il pezzo di file da mandare. */
	public static function pezzo( $file, $da, $quanti ) {
		$f = fopen( $file, 'rb' );
		fseek( $f, $da );
		$dati = (string) fread( $f, $quanti );
		fclose( $f );
		return $dati;
	}

	/** Aggiunge allo scaricamento il pezzo che comincia dove si e' arrivati. Vero quando e' tutto. */
	public static function scarica_pezzo( $url, $testate, $destinazione, $totale, $parte ) {
		clearstatcache();
		$da = is_file( $destinazione ) ? filesize( $destinazione ) : 0;
		if ( $da < $totale ) {
			$a = min( $totale, $da + $parte ) - 1;
			$pezzo = "Range: bytes=$da-$a";
			$marca = $destinazione . '.etag';
			// il file sul servizio deve restare lo stesso per tutto lo scaricamento: If-Range con la marca del primo pezzo
			$fisso  = ( $da > 0 && is_file( $marca ) ) ? trim( (string) file_get_contents( $marca ) ) : '';
			$extra  = array( $pezzo ) + ( $fisso === '' ? array() : array( 1 => 'If-Range: ' . $fisso ) );
			list( $codice, $h, $r ) = self::http( 'GET', $url, array_merge( $testate, $extra ) );
			if ( $codice >= 300 && $codice < 400 && ! empty( $h['location'] ) ) {
				// il gettone non segue il rimando: all'altro indirizzo si va senza
				list( $codice, $h, $r ) = self::http( 'GET', $h['location'], $extra, null, true );
			}
			$giusto = ( $codice === 206 || ( $codice === 200 && $da === 0 ) ) && strlen( $r ) === $a - $da + 1;
			// se il server dice quale tratto e di quale totale, deve essere proprio questo
			if ( $giusto && $codice === 206 && ! empty( $h['content-range'] ) ) {
				$giusto = (bool) preg_match( '#^bytes\s+' . $da . '-' . $a . '/(\d+|\*)$#i', trim( $h['content-range'] ), $cr )
					&& ( $cr[1] === '*' || (int) $cr[1] === (int) $totale );
			}
			if ( ! $giusto || file_put_contents( $destinazione, $r, FILE_APPEND ) !== strlen( $r ) ) {
				if ( $fisso !== '' && $codice === 200 ) {   // il file e' cambiato: quanto scaricato finora non vale piu'
					unlink( $destinazione );
					unlink( $marca );
				}
				throw new Trasloco\Errore( __( 'Incomplete download.', 'backmason' ) );
			}
			if ( $da === 0 && ! empty( $h['etag'] ) && strpos( $h['etag'], 'W/' ) !== 0 ) {
				file_put_contents( $marca, $h['etag'] );
			}
			$da += strlen( $r );
		}
		if ( $da >= $totale && is_file( $destinazione . '.etag' ) ) {
			unlink( $destinazione . '.etag' );
		}
		return $da >= $totale;
	}
}
