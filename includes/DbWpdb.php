<?php
/**
 * La connessione del motore dentro WordPress: un'istanza di wpdb tutta sua (mai il $wpdb del sito, che un'importazione sta
 * sostituendo), con i comportamenti che a un ripristino servono diversi:
 * - connessione fallita o persa = errore, mai la pagina di errore di WordPress e mai una riconnessione silenziosa (la nuova
 *   connessione non avrebbe la transazione ne' le impostazioni di sessione);
 * - nessun errore stampato (romperebbe il JSON dei passi) e nessun elenco delle query con SAVEQUERIES;
 * - nessun controllo del set di caratteri: le istruzioni di un backup vanno eseguite byte per byte.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Wpdb extends wpdb {
	/** utf8mb4, qualunque cosa dica DB_CHARSET: e' quello che il backup dichiara. */
	public function init_charset() {
		$this->charset = 'utf8mb4';
		$this->collate = '';
	}

	public function db_connect( $allow_bail = true ) {
		return parent::db_connect( false );
	}

	public function check_connection( $allow_bail = true ) {
		return false;
	}

	public function bail( $message, $error_code = '500' ) {
		return false;
	}

	public function print_error( $str = '' ) {
		return false;
	}

	public function log_query( $query, $query_time, $query_callstack, $query_start, $query_data ) {
	}

	public function pronta() {
		return (bool) $this->ready;
	}

	/**
	 * Esegue l'istruzione cosi' com'e'. Per le letture restituisce anche colonne e righe, liberando subito la memoria di wpdb.
	 * @return array( 'esito' => false|true, 'colonne' => null|array( campo... ), 'righe' => array )
	 */
	public function esegui_intera( $sql ) {
		$this->check_current_query = false;
		// i filtri 'query' di altri plugin non devono toccare le istruzioni del ripristino: si sospendono per la durata della query
		global $wp_filter;
		$filtri = $wp_filter['query'] ?? null;
		unset( $wp_filter['query'] );
		try {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table and column names come from the site's own database and are quoted; values are prepared or escaped by Sql::proteggi (the statements of a backup being restored are checked one by one by Trasloco\Sql before they get here).
			$esito = $this->query( $sql );
		} finally {
			if ( $filtri !== null ) {
				$wp_filter['query'] = $filtri;
			}
		}
		if ( $esito === false ) {
			return array( 'esito' => false, 'colonne' => null, 'righe' => array() );
		}
		$colonne = null;
		$righe   = array();
		if ( is_object( $this->result ) ) {
			$this->load_col_info();
			$colonne = (array) $this->col_info;
			foreach ( $this->last_result as $k => $o ) {
				$righe[] = array_values( get_object_vars( $o ) );
				unset( $this->last_result[ $k ] );
			}
			$this->flush();   // niente copia dei risultati in memoria
		}
		return array( 'esito' => true, 'colonne' => $colonne, 'righe' => $righe );
	}
}

class Trasloco_Connessione extends Trasloco\Connessione {
	private $w;

	public function __construct( $d ) {
		$host = (string) $d['host'];
		if ( substr_count( $host, ':' ) > 1 && $host[0] !== '[' ) {
			$host = "[$host]";   // IPv6
		}
		if ( isset( $d['porta'] ) && (string) $d['porta'] !== '' ) {
			$host .= ':' . (int) $d['porta'];
		}
		if ( ! empty( $d['socket'] ) ) {
			$host .= ':' . $d['socket'];
		}
		ob_start();   // con WP_DEBUG un avviso di connessione finirebbe in testa alla risposta del passo
		try {
			$this->w = new Trasloco_Wpdb( (string) $d['utente'], (string) $d['password'], (string) $d['nome'], $host );
		} finally {
			ob_end_clean();
		}
		if ( ! $this->w->pronta() ) {
			throw new Trasloco\Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Database connection failed: %s', 'backmason' ), $host ) );
		}
		$this->server_info = (string) $this->w->db_server_info();
	}

	public function query( $sql ) {
		$r                   = $this->w->esegui_intera( $sql );
		$this->error         = (string) $this->w->last_error;
		$this->affected_rows = (int) $this->w->rows_affected;
		$this->insert_id     = (int) $this->w->insert_id;
		if ( ! $r['esito'] ) {
			if ( $this->error === '' ) {
				$this->error = __( 'the connection to the database was lost', 'backmason' );
			}
			return false;
		}
		return $r['colonne'] === null ? true : new Trasloco_Righe( $r['colonne'], $r['righe'] );
	}

	public function prepara( $sql, ...$valori ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- this is the call to prepare(): the engine passes a fixed statement with placeholders.
		$q = $this->w->remove_placeholder_escape( $this->w->prepare( $sql, $valori ) );
		remove_filter( 'query', array( $this->w, 'remove_placeholder_escape' ), 0 );   // prepare() lo aggiunge ai filtri globali: qui non serve piu'
		return $q;
	}

	public function close() {
		$this->w->close();
	}
}

class Trasloco_Righe implements Trasloco\Righe {
	public $num_rows;
	private $campi;
	private $righe;
	private $i = 0;

	public function __construct( $campi, $righe ) {
		$this->campi    = $campi;
		$this->righe    = $righe;
		$this->num_rows = count( $righe );
	}

	public function fetch_row() {
		if ( $this->i >= $this->num_rows ) {
			return null;
		}
		$r = $this->righe[ $this->i ];
		unset( $this->righe[ $this->i ] );
		$this->i++;
		return $r;
	}

	public function fetch_assoc() {
		$r = $this->fetch_row();
		return $r === null ? null : array_combine( array_keys( $this->colonne() ), $r );
	}

	public function colonne() {
		$out = array();
		foreach ( $this->campi as $f ) {
			$out[ $f->name ] = Trasloco\Connessione::genere( $f->type, $f->charsetnr );
		}
		return $out;
	}

	public function free() {
		$this->righe = array();
	}
}

Trasloco\Db::usa(
	function ( $d ) {
		return new Trasloco_Connessione( $d );
	}
);
