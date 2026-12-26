<?php
/**
 * Trasloco - esportazione di un sito WordPress in un archivio, a passi (ogni passo dura al massimo $budget secondi e
 * lascia uno stato da cui riprendere). Legge il database con la connessione (Db) e i file da wp-content.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).
namespace Trasloco;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Esportatore {
	const SEGNAPOSTO = '{{TRASLOCO_PREFISSO}}';   // solo lavori iniziati prima del segnaposto casuale

	/**
	 * Il segnaposto del prefisso e' diverso in ogni archivio: in importazione si sostituisce anche dentro i dati, quindi
	 * un testo del sito non deve potergli somigliare.
	 */
	public static function segnaposto() {
		return '{{TR_' . bin2hex( random_bytes( 8 ) ) . '}}';
	}
	const RIGHE_PER_LETTURA = 500;
	const BYTE_PER_LETTURA = 4194304;   // byte circa di righe tenute in memoria a ogni lettura
	const MAX_INSERT = 524288;   // byte circa per istruzione INSERT

	/** Cartelle di wp-content mai esportate (backup e cartelle di lavoro dei plugin di migrazione). */
	const SEMPRE_ESCLUSE = array( 'ai1wm-backups', 'backmason', 'trasloco', 'upgrade', 'upgrade-temp-backup', 'updraft', 'backups-dup-lite', 'backups-dup-pro', 'duplicator-backups', 'wpvividbackups' );
	/** Cartelle di cache (escluse con senzaCache). */
	const CACHE = array( 'cache', 'et-cache', 'litespeed', 'endurance-page-cache', 'wp-rocket-cache', 'w3tc-cache', 'breeze-cache' );

	private $c;       // configurazione
	private $stato;
	private $db = null;
	private $scrittore = null;
	private $fine_passo;

	/**
	 * $config: archivio, lavoro (cartella per i file di stato), wp (cartella di WordPress), contenuto (wp-content),
	 * db = array(host, porta, utente, password, nome), prefisso, password (archivio, facoltativa), generatore,
	 * opzioni = array(senzaMedia, senzaCache, senzaRevisioni, senzaSpam, senzaTransient, escludi = [percorsi relativi]).
	 */
	public function __construct( $config, $stato = null ) {
		$this->c     = $config;
		$this->stato = $stato ? $stato : array( 'fase' => 'inizio' );
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,40}$/', (string) $config['prefisso'] ) ) {
			throw new Errore( __( 'Invalid table prefix.', 'backmason' ) );
		}
	}

	public function stato() {
		return $this->stato;
	}

	/** Un passo: restituisce true quando l'archivio e' finito. */
	public function passo( $budget = 20.0 ) {
		$this->fine_passo = microtime( true ) + $budget;
		try {
			while ( $this->stato['fase'] !== 'fine' && microtime( true ) < $this->fine_passo ) {
				switch ( $this->stato['fase'] ) {
					case 'inizio':
						$this->inizio();
						break;
					case 'elenco':
						$this->elenco();
						break;
					case 'database':
						$this->database();
						break;
					case 'file':
						$this->file();
						break;
					case 'chiudi':
						$this->scrittore()->chiudi();
						$this->scrittore = null;
						@unlink( $this->stato['elenco'] );
						$this->stato['fase'] = 'fine';
						break;
				}
			}
		} finally {
			if ( $this->scrittore ) {
				$this->stato['archivio'] = $this->scrittore->chiudiFile();
				$this->scrittore         = null;
			}
			if ( $this->db ) {
				$this->db->close();
				$this->db = null;
			}
		}
		return $this->stato['fase'] === 'fine';
	}

	private function tempo() {
		return microtime( true ) < $this->fine_passo;
	}

	private function scrittore() {
		if ( ! $this->scrittore ) {
			$this->scrittore = Scrittore::riprendi( $this->stato['archivio'], $this->c['password'] ?? null );
		}
		return $this->scrittore;
	}

	private function db() {
		if ( ! $this->db ) {
			$this->db = Db::connetti( $this->c['db'] );
		}
		return $this->db;
	}

	private function q( $sql ) {
		$r = $this->db()->query( $sql );
		if ( $r === false ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Database error: %s', 'backmason' ), $this->db()->error ) );
		}
		return $r;
	}

	private function opzione( $nome ) {
		$p = $this->c['prefisso'];
		$r = $this->q( $this->db()->prepara( "SELECT option_value FROM " . self::id( $p . 'options' ) . " WHERE option_name = %s LIMIT 1", $nome ) );
		$x = $r->fetch_row();
		return $x ? $x[0] : null;
	}

	/** Archivio nuovo e manifesto. */
	private function inizio() {
		$p      = $this->c['prefisso'];
		$attivi = @unserialize( (string) $this->opzione( 'active_plugins' ), array( 'allowed_classes' => false ) );
		$wpv    = '';
		$vf     = rtrim( $this->c['wp'], '/\\' ) . '/wp-includes/version.php';
		if ( is_file( $vf ) && preg_match( '/\$wp_version\s*=\s*[\'"]([^\'"]+)/', (string) file_get_contents( $vf ), $m ) ) {
			$wpv = $m[1];
		}
		$tabelle = array();
		$r       = $this->q( "SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'" );
		while ( $x = $r->fetch_row() ) {
			if ( strpos( $x[0], $p ) === 0 ) {
				$tabelle[] = $x[0];
			}
		}
		// le viste non si esportano (dipendono dall'utente e dal server): si dice quali sono, mai in silenzio
		$viste = array();
		$r     = $this->q( "SHOW FULL TABLES WHERE Table_type = 'VIEW'" );
		while ( $x = $r->fetch_row() ) {
			if ( strpos( $x[0], $p ) === 0 ) {
				$viste[] = $x[0];
			}
		}
		sort( $tabelle );
		// prima le tabelle di WordPress, poi le altre (ordine stabile)
		$opz = $this->c['opzioni'] + array( 'senzaMedia' => false, 'senzaCache' => true, 'senzaRevisioni' => false, 'senzaSpam' => true, 'senzaTransient' => true, 'escludi' => array() );
		$this->c['opzioni'] = $opz;
		$segnaposto = self::segnaposto();
		$manifesto  = array(
			'formato'    => Archivio::VERSIONE,
			'generatore' => $this->c['generatore'] ?? 'Trasloco',
			'creato'     => gmdate( 'Y-m-d\TH:i:s\Z' ),
			'sito'       => array( 'url' => $this->opzione( 'siteurl' ), 'home' => $this->opzione( 'home' ),
				'percorso' => str_replace( '\\', '/', rtrim( $this->c['wp'], '/\\' ) ), 'contenuto' => str_replace( '\\', '/', rtrim( $this->c['contenuto'], '/\\' ) ) ),
			'wordpress'  => array( 'versione' => $wpv ),
			'php'        => array( 'versione' => PHP_VERSION ),
			'database'   => array( 'versione' => $this->db()->server_info, 'prefisso' => $p, 'charset' => 'utf8mb4', 'segnaposto' => $segnaposto, 'tabelle' => array() ),
			'plugin'     => array_values( array_unique( is_array( $attivi ) ? array_values( array_filter( $attivi, 'is_string' ) ) : array() ) ),
			'tema'       => array( 'template' => $this->opzione( 'template' ), 'stylesheet' => $this->opzione( 'stylesheet' ) ),
			'opzioni'    => array_intersect_key( $opz, array_flip( array( 'senzaMedia', 'senzaCache', 'senzaRevisioni', 'senzaSpam', 'senzaTransient' ) ) ),
		);
		foreach ( $tabelle as $t ) {
			$righe = $this->q( 'SELECT COUNT(*) FROM ' . self::id( $t ) )->fetch_row();
			$manifesto['database']['tabelle'][] = array( 'nome' => $segnaposto . substr( $t, strlen( $p ) ), 'righe' => (int) $righe[0] );
		}
		$lavoro = rtrim( $this->c['lavoro'], '/\\' );
		$s      = Scrittore::crea( $this->c['archivio'], $lavoro . '/indice.ndjson', $this->c['password'] ?? null, $this->c['generatore'] ?? 'Trasloco' );
		$this->scrittore = $s;
		$s->apriVoce( Archivio::MANIFESTO, time() );
		$s->scrivi( json_encode( $manifesto, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE ) );
		$s->chiudiVoce();
		$this->stato = array( 'fase' => 'elenco', 'tabelle' => $tabelle, 't' => 0, 'ultimo' => null, 'offset' => 0, 'aperta' => false,
			'segnaposto' => $segnaposto, 'opzioni' => $opz, 'elenco' => $lavoro . '/elenco.txt', 'riga' => 0, 'posElenco' => 0, 'file' => null, 'byteFile' => 0,
			'conteggi' => array( 'file' => 0, 'byte' => 0, 'righe' => 0, 'saltati' => array(), 'viste' => $viste ) );
	}

	/** Elenco dei file di wp-content da esportare (una riga per file: percorso relativo). */
	private function elenco() {
		$base    = rtrim( str_replace( '\\', '/', $this->c['contenuto'] ), '/' );
		$opz     = $this->stato['opzioni'];
		$escluse = self::SEMPRE_ESCLUSE;
		if ( $opz['senzaCache'] ) {
			$escluse = array_merge( $escluse, self::CACHE );
		}
		if ( $opz['senzaMedia'] ) {
			$escluse[] = 'uploads';
		}
		$escludi = array_map( function ( $x ) { return trim( str_replace( '\\', '/', $x ), '/' ); }, (array) $opz['escludi'] );
		$out     = fopen( $this->stato['elenco'], 'wb' );
		$it      = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $base, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS ),
				function ( $f, $k, $it ) use ( $base, $escluse, $escludi ) {
					$rel = substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $base ) + 1 );
					if ( $f->isLink() ) {
						return false;   // collegamenti: mai seguiti
					}
					if ( strpos( $rel, '/' ) === false && $f->isDir() && in_array( strtolower( $rel ), $escluse, true ) ) {
						return false;
					}
					foreach ( $escludi as $e ) {
						if ( $e !== '' && ( $rel === $e || strpos( $rel, $e . '/' ) === 0 ) ) {
							return false;
						}
					}
					return true;
				}
			)
		);
		$quanti = 0;
		foreach ( $it as $f ) {
			if ( ! $f->isFile() ) {
				continue;
			}
			$rel = substr( str_replace( '\\', '/', $f->getPathname() ), strlen( $base ) + 1 );
			if ( Percorsi::sicuro( $rel ) === null || strpos( $rel, "\n" ) !== false ) {
				$this->stato['conteggi']['saltati'][] = $rel;
				continue;
			}
			Percorsi::scrivi( $out, $rel . "\n" );
			$quanti++;
		}
		fclose( $out );
		$this->stato['fase']   = 'database';
		$this->stato['totale'] = $quanti;
	}

	private static function like( $s ) {
		return addcslashes( $s, '\\_%' );
	}

	private function segno() {
		return $this->stato['segnaposto'] ?? self::SEGNAPOSTO;
	}

	/** Il database, una voce per tabella, a pezzi di righe. */
	private function database() {
		$tabelle = $this->stato['tabelle'];
		$p       = $this->c['prefisso'];
		$segn    = $this->segno();
		while ( $this->stato['t'] < count( $tabelle ) && $this->tempo() ) {
			$t    = $tabelle[ $this->stato['t'] ];
			$nome = $segn . substr( $t, strlen( $p ) );
			$s    = $this->scrittore();
			if ( ! $this->stato['aperta'] ) {
				$s->apriVoce( sprintf( '__trasloco/db/%04d-%s.sql', $this->stato['t'] + 1, preg_replace( '/[^A-Za-z0-9_${}\-]/', '_', $nome ) ), time() );
				$crea = $this->q( 'SHOW CREATE TABLE ' . self::id( $t ) )->fetch_row();
				// nomi di tabelle con il prefisso (anche nelle chiavi esterne) -> segnaposto
				$crea = preg_replace( '/`' . preg_quote( $p, '/' ) . '/', '`' . $segn, str_replace( "\n", ' ', $crea[1] ) );
				$s->scrivi( 'DROP TABLE IF EXISTS ' . self::id( $nome ) . ";\n$crea;\n" );
				$this->stato['aperta'] = true;
				$this->stato['ultimo'] = null;
				$this->stato['struttura'] = $this->struttura( $t );
			}
			$finita = $this->righe( $t, $nome );
			if ( $finita ) {
				$s->chiudiVoce();
				$this->stato['aperta'] = false;
				$this->stato['t']++;
			}
		}
		if ( $this->stato['t'] >= count( $tabelle ) ) {
			$this->stato['fase'] = 'file';
		}
	}

	/**
	 * Colonne da esportare (senza le colonne generate, che il database ricalcola) e chiave primaria.
	 * @return array( 'colonne' => [...], 'chiave' => [...] )
	 */
	private function struttura( $t ) {
		$r    = $this->q( $this->db()->prepara( 'SELECT COLUMN_NAME, EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s ORDER BY ORDINAL_POSITION', $this->c['db']['nome'], $t ) );
		$cols = array();
		while ( $x = $r->fetch_assoc() ) {
			if ( ! preg_match( '/GENERATED|VIRTUAL|PERSISTENT|STORED/i', (string) $x['EXTRA'] ) ) {
				$cols[] = $x['COLUMN_NAME'];
			}
		}
		$r   = $this->q( "SHOW KEYS FROM " . self::id( $t ) . " WHERE Key_name = 'PRIMARY'" );
		$pk  = array();
		while ( $x = $r->fetch_assoc() ) {
			$pk[ (int) $x['Seq_in_index'] ] = $x['Column_name'];
		}
		ksort( $pk );
		$pk = array_values( $pk );
		if ( array_diff( $pk, $cols ) ) {
			$pk = array();   // chiave su una colonna generata: lettura in un colpo solo
		}
		return array( 'colonne' => $cols, 'chiave' => $pk );
	}

	private static function id( $n ) {
		return '`' . str_replace( '`', '``', $n ) . '`';
	}

	/**
	 * Righe di una tabella fino alla fine del tempo; true se la tabella e' finita.
	 * Con chiave primaria (anche su piu' colonne, di qualsiasi tipo): si legge per intervalli ordinati sulla chiave,
	 * ripartendo dall'ultima riga scritta (confronto di riga (a,b) > (x,y) con i valori scritti come in SQL): stabile
	 * anche se la tabella cambia tra un passo e l'altro. Senza chiave primaria: tutta nello stesso passo; con una sola
	 * istruzione la tabella si copia in una tabella temporanea con una colonna numerata (una sola istruzione vede la tabella
	 * com'e' in un istante, con tutti i motori) e si legge a blocchi per quel numero: l'ordine e' unico anche per righe
	 * uguali, per maiuscole diverse o per testi che differiscono solo oltre max_sort_length. Serve spazio temporaneo
	 * pari alla tabella; se la copia non riesce, errore (mai una lettura incerta).
	 */
	private function righe( $t, $nome ) {
		$p      = $this->c['prefisso'];
		$opz    = $this->stato['opzioni'];
		$base   = substr( $t, strlen( $p ) );
		$str    = $this->stato['struttura'];
		$where  = array();
		$tipo   = $base;   // per i filtri sulle righe
		if ( $tipo === 'options' && $opz['senzaTransient'] ) {
			$where[] = "option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%'";
		}
		if ( $tipo === 'posts' && $opz['senzaRevisioni'] ) {
			$where[] = "post_type <> 'revision'";
		}
		if ( $tipo === 'comments' && $opz['senzaSpam'] ) {
			$where[] = "comment_approved <> 'spam'";
		}
		$colonne = implode( ',', array_map( array( __CLASS__, 'id' ), $str['colonne'] ) );
		$s       = $this->scrittore();
		$chiave  = $str['chiave'];
		// quante righe per lettura: meno se sono grosse, per non tenerne troppe in memoria
		$stato  = $this->q( $this->db()->prepara( 'SHOW TABLE STATUS LIKE %s', self::like( $t ) ) )->fetch_assoc();
		$blocco = max( 1, min( self::RIGHE_PER_LETTURA, (int) ( self::BYTE_PER_LETTURA / max( 1, (int) ( $stato['Avg_row_length'] ?? 0 ) ) ) ) );
		$blocco = min( 100, $blocco );   // la prima lettura e' piccola: poi si regola sui byte veri (Avg_row_length sottostima i testi lunghi)
		$tab    = self::id( $t );
		$temp   = null;
		$ncol   = '_bm_n';
		if ( ! $chiave ) {
			while ( in_array( strtolower( $ncol ), array_map( 'strtolower', $str['colonne'] ), true ) ) {   // MySQL non distingue le maiuscole nei nomi di colonna
				$ncol .= '_';
			}
			$temp  = self::id( 'bm_n_' . bin2hex( random_bytes( 6 ) ) );
			$ncol  = self::id( $ncol );
			$modo  = $this->q( 'SELECT @@SESSION.sql_mode' )->fetch_row();
			$this->q( "SET SESSION sql_mode = ''" );   // date a zero e simili si copiano com'erano
			try {
				$ok = $this->db()->query( "CREATE TEMPORARY TABLE $temp ($ncol BIGINT NOT NULL AUTO_INCREMENT, PRIMARY KEY ($ncol)) AS SELECT $colonne FROM $tab" . ( $where ? ' WHERE ' . implode( ' AND ', $where ) : '' ) );
				$er = $this->db()->error;
			} finally {
				$this->db()->query( $this->db()->prepara( 'SET SESSION sql_mode = %s', (string) $modo[0] ) );
			}
			if ( $ok === false && stripos( $er, 'denied' ) !== false ) {
				throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Table %1$s has no primary key: to copy it, the database user needs the CREATE TEMPORARY TABLES permission, which it does not have. Ask your hosting to grant it (the server answered: %2$s)', 'backmason' ), $t, $er ) );
			}
			if ( $ok === false ) {
				throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Could not copy table %1$s to read it consistently: %2$s', 'backmason' ), $t, $er ) );
			}
			$ultimo_n = 0;
		}
		try {
			while ( true ) {
				$w = $chiave ? $where : array( "$ncol > $ultimo_n" );
				if ( $chiave ) {
					if ( $this->stato['ultimo'] !== null ) {
						$w[] = '(' . implode( ',', array_map( array( __CLASS__, 'id' ), $chiave ) ) . ') > (' . implode( ',', $this->stato['ultimo'] ) . ')';
					}
					$ordine = implode( ',', array_map( array( __CLASS__, 'id' ), $chiave ) );
					$limite = "LIMIT $blocco";
				} else {
					$ordine = $ncol;
					$limite = "LIMIT $blocco";
				}
				$richiesto = $blocco;
				$r         = $this->q( ( $chiave ? "SELECT $colonne FROM $tab" : "SELECT $colonne, $ncol FROM $temp" ) . ( $w ? ' WHERE ' . implode( ' AND ', $w ) : '' ) . " ORDER BY $ordine $limite" );
				$campi     = $r->colonne();
				if ( ! $chiave ) {
					array_pop( $campi );   // l'ultima e' il numero della riga
				}
				$pos_k     = array_flip( array_keys( $campi ) );
				$quante    = 0;
				$letti     = 0;
				$valori    = array();
				$dim       = 0;
				$scrivi    = function () use ( &$valori, &$dim, $s, $nome, $colonne ) {
					if ( $valori ) {
						$s->scrivi( 'INSERT INTO ' . self::id( $nome ) . " ($colonne) VALUES " . implode( ',', $valori ) . ";\n" );
						$valori = array();
						$dim    = 0;
					}
				};
				$ultima = null;
				while ( $riga = $r->fetch_row() ) {
					$quante++;
					if ( ! $chiave ) {
						$ultimo_n = array_pop( $riga );
					}
					$lett = $this->riga( $base, $campi, $riga );
					$v    = '(' . implode( ',', $lett ) . ')';
					if ( strlen( $v ) > Sql::MAX_ISTRUZIONE - 1048576 ) {
						throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'A row of table %1$s is too large (%2$s MB) to be exported.', 'backmason' ), $t, ( strlen( $v ) >> 20 ) ) );
					}
					$valori[] = $v;
					$dim     += strlen( $v );
					$letti   += strlen( $v );
					if ( $dim >= self::MAX_INSERT ) {
						$scrivi();
					}
					$ultima = $riga;
					$ult_l  = $lett;
				}
				$scrivi();
				$r->free();
				$this->stato['conteggi']['righe'] += $quante;
				if ( $quante > 0 ) {
					$blocco = max( 1, min( self::RIGHE_PER_LETTURA, (int) ( self::BYTE_PER_LETTURA / max( 1, $letti / $quante ) ) ) );
				}
				if ( ! $chiave ) {
					if ( $quante < $richiesto ) {
						return true;
					}
					continue;
				}
				if ( $ultima !== null ) {
					// ultimo valore della chiave, come letterale SQL scritto dallo stesso codice dei dati (numeri controllati, testo
					// con Sql::proteggi, binari in esadecimale): cosi' si salva nello stato (JSON) anche una chiave binaria
					$this->stato['ultimo'] = array();
					foreach ( $chiave as $c ) {
						$this->stato['ultimo'][] = $ult_l[ $pos_k[ $c ] ];
					}
				}
				if ( $quante < $richiesto ) {
					return true;
				}
				if ( ! $this->tempo() ) {
					return false;
				}
			}
		} finally {
			if ( $temp !== null ) {
				$this->db()->query( "DROP TEMPORARY TABLE IF EXISTS $temp" );
			}
		}
	}

	/** Una riga in SQL (array di letterali): numeri come sono, binari in esadecimale, testo con gli escape; ritocchi per options/usermeta. */
	private function riga( $base, $campi, $riga ) {
		$p      = $this->c['prefisso'];
		$nomi   = array_flip( array_keys( $campi ) );
		$generi = array_values( $campi );
		if ( $base === 'options' && isset( $nomi['option_name'], $nomi['option_value'] ) ) {
			$on = $riga[ $nomi['option_name'] ];
			if ( $on === 'active_plugins' ) {
				$riga[ $nomi['option_value'] ] = 'a:0:{}';   // riattivati alla fine dell'importazione
			} elseif ( $on === 'template' || $on === 'stylesheet' ) {
				$riga[ $nomi['option_value'] ] = '';
			}
			// tra le opzioni dipende dal prefisso solo <prefisso>user_roles: rinominare tutte quelle che iniziano con il
			// prefisso fa scontrare resti di vecchie migrazioni (es. wpgn_calendar_block_has_published_posts accanto a
			// wp_calendar_block_has_published_posts) quando il prefisso di destinazione e' wp_
			if ( $on === $p . 'user_roles' ) {
				$riga[ $nomi['option_name'] ] = $this->segno() . 'user_roles';
			}
		}
		if ( $base === 'usermeta' && isset( $nomi['meta_key'] ) && strpos( (string) $riga[ $nomi['meta_key'] ], $p ) === 0 ) {
			$riga[ $nomi['meta_key'] ] = $this->segno() . substr( $riga[ $nomi['meta_key'] ], strlen( $p ) );
		}
		$out = array();
		foreach ( $generi as $i => $genere ) {
			$v = $riga[ $i ];
			if ( $v === null ) {
				$out[] = 'NULL';
			} elseif ( $genere === Connessione::NUMERO && preg_match( '/^-?[0-9.eE+\-]+$/', $v ) ) {
				$out[] = $v;
			} elseif ( $genere !== Connessione::TESTO ) {
				$out[] = $v === '' ? "''" : '0x' . bin2hex( $v );   // binari (BLOB, BINARY); i BIT arrivano in cifre e vanno sopra, come numeri
			} else {
				$out[] = "'" . Sql::proteggi( $v ) . "'";
			}
		}
		return $out;
	}

	/** I file, dall'elenco, a pezzi (anche un file grande si divide tra piu' passi). */
	private function file() {
		$base = rtrim( str_replace( '\\', '/', $this->c['contenuto'] ), '/' );
		$el   = fopen( $this->stato['elenco'], 'rb' );
		fseek( $el, $this->stato['posElenco'] );
		$s = $this->scrittore();
		while ( $this->tempo() ) {
			if ( $this->stato['file'] === null ) {
				$rel = fgets( $el );
				if ( $rel === false ) {
					$this->stato['fase'] = 'chiudi';
					break;
				}
				$this->stato['posElenco'] = ftell( $el );
				$rel                      = rtrim( $rel, "\n" );
				$pieno                    = $base . '/' . $rel;
				if ( ! is_file( $pieno ) || is_link( $pieno ) ) {
					$this->stato['conteggi']['saltati'][] = $rel;   // sparito nel frattempo
					continue;
				}
				$s->apriVoce( $rel, (int) @filemtime( $pieno ) );
				$this->stato['file']     = $rel;
				$this->stato['byteFile'] = 0;
			}
			$rel = $this->stato['file'];
			$pieno = $base . '/' . $rel;
			$h     = @fopen( $pieno, 'rb' );
			if ( ! $h ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot read %s', 'backmason' ), $rel ) );
			}
			fseek( $h, $this->stato['byteFile'] );
			$finito = false;
			while ( $this->tempo() ) {
				$d = fread( $h, Archivio::PEZZO );
				if ( $d === false || $d === '' ) {
					$finito = true;
					break;
				}
				$s->scrivi( $d );
				$this->stato['byteFile'] += strlen( $d );
			}
			fclose( $h );
			if ( $finito ) {
				$s->chiudiVoce();
				$this->stato['conteggi']['file']++;
				$this->stato['conteggi']['byte'] += $this->stato['byteFile'];
				$this->stato['file'] = null;
			}
		}
		fclose( $el );
	}
}
