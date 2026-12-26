<?php
/**
 * S3 e compatibili (percorso /bucket/chiave): firma AWS versione 4, caricamento a parti, scaricamento a pezzi.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_S3 {
	const PARTE = 8388608;   // 8 MB (il minimo di S3 e' 5)

	/**
	 * Le intestazioni da mandare (con Authorization). $query = array ordinabile nome => valore, $intestazioni in minuscolo.
	 */
	public static function firma( $metodo, $host, $percorso, $query, $intestazioni, $sha, $chiave, $segreto, $regione, $adesso ) {
		$data = gmdate( 'Ymd\THis\Z', $adesso );
		$h    = $intestazioni + array( 'host' => $host, 'x-amz-content-sha256' => $sha, 'x-amz-date' => $data );
		ksort( $h );
		$canon = '';
		foreach ( $h as $k => $v ) {
			$canon .= $k . ':' . trim( $v ) . "\n";
		}
		$firmate = implode( ';', array_keys( $h ) );
		$uri     = implode( '/', array_map( 'rawurlencode', explode( '/', $percorso ) ) );
		$richiesta = implode( "\n", array( $metodo, $uri, self::query( $query ), $canon, $firmate, $sha ) );
		$ambito    = substr( $data, 0, 8 ) . "/$regione/s3/aws4_request";
		$k         = 'AWS4' . $segreto;
		foreach ( array( substr( $data, 0, 8 ), $regione, 's3', 'aws4_request' ) as $p ) {
			$k = hash_hmac( 'sha256', $p, $k, true );
		}
		$f = hash_hmac( 'sha256', "AWS4-HMAC-SHA256\n$data\n$ambito\n" . hash( 'sha256', $richiesta ), $k );
		$h['authorization'] = "AWS4-HMAC-SHA256 Credential=$chiave/$ambito, SignedHeaders=$firmate, Signature=$f";
		return $h;
	}

	public static function query( $q ) {
		ksort( $q );
		$p = array();
		foreach ( $q as $k => $v ) {
			$p[] = rawurlencode( $k ) . '=' . rawurlencode( (string) $v );
		}
		return implode( '&', $p );
	}

	/** Una richiesta; restituisce array( codice, intestazioni, corpo ) o lancia un errore leggibile. */
	private static function chiedi( $d, $metodo, $nome, $query = array(), $corpo = '', $extra = array(), $ok = array( 200 ) ) {
		$u      = wp_parse_url( $d['endpoint'] );
		$host   = $u['host'] . ( isset( $u['port'] ) ? ':' . $u['port'] : '' );
		$perc   = rtrim( isset( $u['path'] ) ? $u['path'] : '', '/' ) . '/' . $d['bucket'] . ( $nome === null ? '' : '/' . $nome );
		$h      = self::firma( $metodo, $host, $perc, $query, $extra, hash( 'sha256', $corpo ), $d['chiave'], $d['segreto'], $d['regione'], time() );
		$url    = $u['scheme'] . '://' . $host . implode( '/', array_map( 'rawurlencode', explode( '/', $perc ) ) );
		$url   .= $query ? '?' . self::query( $query ) : '';
		$righe  = array( 'Content-Type: application/octet-stream' );
		foreach ( $h as $k => $v ) {
			$righe[] = "$k: $v";
		}
		list( $codice, $testate, $r ) = Trasloco_Oauth::http( $metodo, $url, $righe, $metodo === 'PUT' || $metodo === 'POST' ? $corpo : null );
		if ( ! in_array( $codice, $ok, true ) ) {
			$m = preg_match( '~<Message>([^<]{1,300})</Message>~', (string) $r, $x ) ? $x[1] : '';
			throw new Trasloco\Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'The cloud answered %1$s. %2$s', 'backmason' ), $codice, $m ) );
		}
		return array( $codice, $testate, (string) $r );
	}

	/** Un pezzo di caricamento. $s = stato (si conserva tra i passi). Vero quando il file e' tutto su. */
	public static function carica( $d, $file, $nome, &$s ) {
		$tot = filesize( $file );
		if ( $tot <= self::PARTE ) {
			self::chiedi( $d, 'PUT', $nome, array(), (string) file_get_contents( $file ) );
			return true;
		}
		if ( empty( $s['upload'] ) ) {
			list( , , $r ) = self::chiedi( $d, 'POST', $nome, array( 'uploads' => '' ) );
			if ( ! preg_match( '~<UploadId>([^<]+)</UploadId>~', $r, $x ) ) {
				throw new Trasloco\Errore( __( 'The cloud did not open the upload.', 'backmason' ) );
			}
			$s = array( 'upload' => html_entity_decode( $x[1] ), 'fatti' => 0, 'parti' => array() );
			return false;
		}
		if ( $s['fatti'] < $tot ) {
			// S3 accetta al massimo 10000 parti: per file enormi le parti crescono
			$parte = max( self::PARTE, (int) ceil( $tot / 9000 ) );
			$dati  = (string) file_get_contents( $file, false, null, $s['fatti'], $parte );
			$n     = count( $s['parti'] ) + 1;
			list( , $t ) = self::chiedi( $d, 'PUT', $nome, array( 'partNumber' => $n, 'uploadId' => $s['upload'] ), $dati );
			if ( empty( $t['etag'] ) ) {
				throw new Trasloco\Errore( __( 'The cloud did not confirm a part.', 'backmason' ) );
			}
			$s['parti'][ $n ] = $t['etag'];
			$s['fatti']      += strlen( $dati );
			return false;
		}
		$xml = '<CompleteMultipartUpload>';
		foreach ( $s['parti'] as $n => $e ) {
			$xml .= "<Part><PartNumber>$n</PartNumber><ETag>" . htmlspecialchars( $e ) . '</ETag></Part>';
		}
		list( , , $r ) = self::chiedi( $d, 'POST', $nome, array( 'uploadId' => $s['upload'] ), $xml . '</CompleteMultipartUpload>' );
		if ( strpos( $r, '<Error>' ) !== false ) {   // S3 puo' rispondere 200 con dentro un errore
			throw new Trasloco\Errore( __( 'The cloud did not close the upload.', 'backmason' ) );
		}
		return true;
	}

	public static function abbandona( $d, $nome, $s ) {
		if ( ! empty( $s['upload'] ) ) {
			self::chiedi( $d, 'DELETE', $nome, array( 'uploadId' => $s['upload'] ), '', array(), array( 200, 204, 404 ) );
		}
	}

	/** Nomi e dimensioni sotto il prefisso: array nome => byte. */
	public static function elenco( $d, $prefisso ) {
		$r_tutti = array();
		$q       = array( 'list-type' => '2', 'prefix' => $prefisso );
		do {
			list( , , $r ) = self::chiedi( $d, 'GET', null, $q );
			preg_match_all( '~<Contents>(.*?)</Contents>~s', $r, $voci );
			foreach ( $voci[1] as $v ) {
				if ( preg_match( '~<Key>([^<]+)</Key>~', $v, $k ) && preg_match( '~<Size>(\d+)</Size>~', $v, $s ) ) {
					$r_tutti[ html_entity_decode( $k[1], ENT_QUOTES | ENT_XML1 ) ] = (int) $s[1];
				}
			}
			$q['continuation-token'] = preg_match( '~<NextContinuationToken>([^<]+)</NextContinuationToken>~', $r, $n ) ? html_entity_decode( $n[1] ) : '';
		} while ( $q['continuation-token'] !== '' );
		return $r_tutti;
	}

	public static function elimina( $d, $nome ) {
		self::chiedi( $d, 'DELETE', $nome, array(), '', array(), array( 200, 204 ) );
	}

	/** Scarica un pezzo in coda a $destinazione. Vero quando e' tutto. */
	public static function scarica( $d, $nome, $destinazione, $totale ) {
		clearstatcache();
		$da = is_file( $destinazione ) ? filesize( $destinazione ) : 0;
		if ( $da < $totale ) {
			$a = min( $totale, $da + self::PARTE ) - 1;
			list( , , $r ) = self::chiedi( $d, 'GET', $nome, array(), '', array( 'range' => "bytes=$da-$a" ), array( 206, 200 ) );
			if ( strlen( $r ) !== $a - $da + 1 || file_put_contents( $destinazione, $r, FILE_APPEND ) !== strlen( $r ) ) {
				throw new Trasloco\Errore( __( 'Incomplete download.', 'backmason' ) );
			}
			$da += strlen( $r );
		}
		return $da >= $totale;
	}
}
