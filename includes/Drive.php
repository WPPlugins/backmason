<?php
/**
 * Google Drive con il permesso drive.file: l'app vede solo i file che ha creato lei, in una sua cartella.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Drive {
	const PARTE    = 8388608;   // multiplo di 256 KB, come vuole Google
	const CARTELLA = 'application/vnd.google-apps.folder';

	private static function api( $percorso, $query = array() ) {
		return Trasloco_Oauth::indirizzo( 'gdrive', 'api' ) . $percorso . ( $query ? '?' . http_build_query( $query, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	private static function testo( $s ) {
		return "'" . str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $s ) . "'";
	}

	/** Tutti i file che rispondono alla ricerca, il piu' vecchio per primo. */
	private static function cerca( $d, $q ) {
		$out = array();
		$pag = '';
		do {
			$query = array( 'q' => $q, 'fields' => 'nextPageToken,files(id,name,size)', 'orderBy' => 'createdTime', 'pageSize' => 1000 ) + ( $pag === '' ? array() : array( 'pageToken' => $pag ) );
			list( , , $r ) = Trasloco_Oauth::chiedi( $d, 'GET', self::api( '/drive/v3/files', $query ) );
			$j   = (array) json_decode( $r, true );
			$out = array_merge( $out, (array) ( $j['files'] ?? array() ) );
			$pag = (string) ( $j['nextPageToken'] ?? '' );
		} while ( $pag !== '' );
		return $out;
	}

	/** L'id della nostra cartella: la prima volta si cerca, se non c'e' si crea. */
	private static function cartella( $d ) {
		$nome = trim( $d['cartella'], '/' ) ?: 'Backmason';
		$t    = Trasloco_Oauth::stato( $d );
		if ( ( $t['cartella']['nome'] ?? null ) === $nome ) {
			// cestinata o cancellata nel frattempo? allora non ci si scrive dentro
			list( $codice, , $r ) = Trasloco_Oauth::chiedi( $d, 'GET', self::api( '/drive/v3/files/' . rawurlencode( $t['cartella']['id'] ), array( 'fields' => 'trashed' ) ), array(), null, array( 200, 404 ) );
			if ( $codice === 200 && empty( json_decode( $r, true )['trashed'] ) ) {
				return $t['cartella']['id'];
			}
		}
		$f = self::cerca( $d, 'name = ' . self::testo( $nome ) . " and mimeType = '" . self::CARTELLA . "' and trashed = false" );
		if ( $f ) {
			$id = $f[0]['id'];
		} else {
			list( , , $r ) = Trasloco_Oauth::chiedi( $d, 'POST', self::api( '/drive/v3/files', array( 'fields' => 'id' ) ), array( 'Content-Type: application/json' ),
				wp_json_encode( array( 'name' => $nome, 'mimeType' => self::CARTELLA ) ) );
			$id = (string) ( json_decode( $r, true )['id'] ?? '' );
		}
		if ( $id === '' ) {
			throw new Trasloco\Errore( __( 'Could not create the folder in the cloud.', 'backmason' ) );
		}
		Trasloco_Oauth::con_stato( $d, function ( &$t ) use ( $nome, $id ) {
			$t['cartella'] = array( 'nome' => $nome, 'id' => $id );
		} );
		return $id;
	}

	private static function nella_cartella( $d, $nome = null ) {
		// solo file: mai una cartella, anche se ha lo stesso nome
		return self::cerca( $d, ( $nome === null ? '' : 'name = ' . self::testo( $nome ) . ' and ' ) . self::testo( self::cartella( $d ) ) . " in parents and trashed = false and mimeType != '" . self::CARTELLA . "'" );
	}

	public static function elenco( $d, $prefisso ) {
		$out = array();
		foreach ( self::nella_cartella( $d ) as $f ) {
			$out[ $f['name'] ] = (int) ( $f['size'] ?? 0 );   // con due omonimi vale l'ultimo creato
		}
		return $out;
	}

	public static function carica( $d, $file, $nome, &$s ) {
		$tot = filesize( $file );
		if ( empty( $s['sessione'] ) ) {
			list( , $h ) = Trasloco_Oauth::chiedi( $d, 'POST', self::api( '/upload/drive/v3/files', array( 'uploadType' => 'resumable' ) ),
				array( 'Content-Type: application/json; charset=UTF-8', "X-Upload-Content-Length: $tot" ),
				wp_json_encode( array( 'name' => $nome, 'parents' => array( self::cartella( $d ) ) ) ) );
			if ( empty( $h['location'] ) ) {
				throw new Trasloco\Errore( __( 'The cloud did not open the upload.', 'backmason' ) );
			}
			$s = array( 'sessione' => $h['location'], 'fatti' => 0 );
		}
		// quanto ha gia' il server lo dice il server, mai il nostro conto
		list( $codice, $h, $r ) = Trasloco_Oauth::http( 'PUT', $s['sessione'], array( "Content-Range: bytes */$tot" ), '' );
		if ( $codice === 308 ) {
			$da   = self::arrivati( $h );
			$dati = Trasloco_Oauth::pezzo( $file, $da, self::PARTE );
			$a    = $da + strlen( $dati ) - 1;
			list( $codice, $h, $r ) = Trasloco_Oauth::http( 'PUT', $s['sessione'], array( "Content-Range: bytes $da-$a/$tot", 'Content-Type: application/octet-stream' ), $dati );
		}
		if ( $codice === 308 ) {
			$s['fatti'] = self::arrivati( $h );
			return false;
		}
		if ( $codice !== 200 && $codice !== 201 ) {
			if ( $codice >= 400 && $codice < 500 ) {
				$s = array();   // Google: con un 4xx si ricomincia
			}
			throw Trasloco_Oauth::errore_http( $codice, $r );
		}
		$nuovo = (string) ( json_decode( $r, true )['id'] ?? '' );
		foreach ( $nuovo === '' ? array() : self::nella_cartella( $d, $nome ) as $f ) {   // Drive ammette due file con lo stesso nome
			if ( $f['id'] !== $nuovo ) {
				self::togli( $d, $f['id'] );
			}
		}
		return true;
	}

	private static function arrivati( $testate ) {
		return preg_match( '/-(\d+)$/', $testate['range'] ?? '', $m ) ? (int) $m[1] + 1 : 0;
	}

	private static function togli( $d, $id ) {
		Trasloco_Oauth::chiedi( $d, 'DELETE', self::api( '/drive/v3/files/' . rawurlencode( $id ) ), array(), null, array( 200, 204, 404 ) );
	}

	public static function elimina( $d, $nome ) {
		foreach ( self::nella_cartella( $d, $nome ) as $f ) {
			self::togli( $d, $f['id'] );
		}
	}

	public static function scarica( $d, $nome, $destinazione, $totale ) {
		$f = self::nella_cartella( $d, $nome );
		if ( ! $f ) {
			throw new Trasloco\Errore( __( 'It is no longer in the cloud.', 'backmason' ) );
		}
		$url = self::api( '/drive/v3/files/' . rawurlencode( end( $f )['id'] ), array( 'alt' => 'media' ) );
		return Trasloco_Oauth::scarica_pezzo( $url, array( 'Authorization: Bearer ' . Trasloco_Oauth::gettone( $d ) ), $destinazione, $totale, self::PARTE );
	}
}
