<?php
/**
 * Trasloco - importazione di un archivio (formato nostro o .wpress) in un WordPress: file in wp-content (mu-plugins e
 * drop-in tenuti da parte), database una istruzione alla volta (solo istruzioni ammesse, controllate tutte
 * PRIMA di toccare il database), indirizzi/percorsi/prefisso cambiati. A passi, con stato da cui riprendere.
 * Plugin e tema si riattivano dopo (se ne occupa chi chiama il motore).
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).
namespace Trasloco;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Il formato nostro visto come "origine" dell'importazione. */
class OrigineTrasloco {
	public $l;
	public $indice;

	public function __construct( $file, $password = null ) {
		$this->l      = new Lettore( $file, $password );
		$this->indice = $this->l->indice;
	}

	public function formato() {
		return 'trasloco';
	}

	public function cifrato() {
		return $this->l->cifrato();
	}

	public function tipo( $k ) {
		$p = $this->indice[ $k ]['p'];
		if ( $p === Archivio::MANIFESTO ) {
			return 'meta';
		}
		return strpos( $p, '__trasloco/db/' ) === 0 ? 'db' : 'file';
	}

	public function manifesto() {
		$k = $this->l->trova( Archivio::MANIFESTO );
		if ( $k === null ) {
			throw new Errore( __( 'The manifest is missing: this is not a site export.', 'backmason' ) );
		}
		$m = json_decode( $this->l->leggiTutta( $k ), true );
		if ( ! is_array( $m ) || ( $m['formato'] ?? null ) !== Archivio::VERSIONE ) {
			throw new Errore( __( 'Invalid manifest.', 'backmason' ) );
		}
		$m['formato'] = 'trasloco';
		return $m;
	}

	public function pezzi( $k, $da = null ) {
		return $this->l->pezzi( $k, $da );
	}

	public function verifica() {
		return $this->l->verifica();
	}

	public function verificaPasso( &$v, $budget ) {
		return $this->l->verificaPasso( $v, $budget );
	}

	public function chiudi() {
		$this->l->chiudi();
	}
}

/** Apre un file riconoscendo il formato dalla firma. */
class Origini {
	public static function apri( $file, $password = null ) {
		$f = fopen( $file, 'rb' );
		if ( ! $f ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot open %s', 'backmason' ), $file ) );
		}
		$t = (string) fread( $f, 8 );
		fclose( $f );
		if ( $t === Archivio::FIRMA ) {
			return new OrigineTrasloco( $file, $password );
		}
		return new OrigineWpress( new LettoreWpress( $file, $password ) );
	}
}

/** Il .wpress visto come origine. */
class OrigineWpress {
	public $w;
	public $indice;

	public function __construct( LettoreWpress $w ) {
		$this->w      = $w;
		$this->indice = $w->indice;
	}

	public function formato() {
		return 'wpress';
	}

	public function cifrato() {
		return $this->w->cifrato();
	}

	public function compresso() {
		return ! empty( $this->w->compressione );
	}

	public function tipo( $k ) {
		return $this->w->tipo( $k );
	}

	public function manifesto() {
		return $this->w->manifesto();
	}

	public function pezzi( $k, $da = null ) {
		return $this->w->pezzi( $k, $da );
	}

	public function verifica() {
		return $this->w->verifica();
	}

	public function chiudi() {
		$this->w->chiudi();
	}
}

class Importatore {
	/** Estensioni di codice eseguibile: dentro uploads\ non si scrivono (si segnalano). */
	const CODICE = array( 'php', 'phtml', 'php3', 'php4', 'php5', 'php7', 'php8', 'phar', 'phps', 'pht', 'shtml' );
	/** Prefisso delle tabelle temporanee (tt + 6 esadecimali + _); quelle vecchie dopo lo scambio: to + stessi 6 + _. */
	const RE_TMP = '/^tt[0-9a-f]{6}_$/';

	/** Il nome vero di un file tenuto da parte con un nome che il server non esegue (x~php.trattenuto -> x.php). */
	public static function nomeVero( $nome ) {
		return preg_replace( '/~([a-z0-9]+)\.trattenuto$/i', '.$1', $nome );
	}

	private $o;
	private $m;
	private $c;
	private $stato;
	private $db = null;
	private $fine_passo;
	private $sost = null;
	private $collazioni = null;
	private $segnaposto = null;
	private $giornali = array();   // file di lavoro gia' controllati in questo passo
	private $posati = null;        // giornale della posa (tmp => array(finale, esisteva))

	/**
	 * $config: contenuto (wp-content di destinazione), trattieni (cartella per mu-plugins e drop-in),
	 * lavoro (cartella per i file di stato), url (nuovo indirizzo), percorso (nuova cartella di WordPress), prefisso (della
	 * destinazione), db = array(host, porta, utente, password, nome).
	 * $ripresa_dopo_crash: il passo prima si e' interrotto (vedi Lavoro): il database riparte dall'inizio della voce,
	 * perche' le istruzioni gia' confermate prima dell'interruzione non sono nello stato (ogni voce del database inizia con
	 * DROP TABLE + CREATE TABLE, quindi ripeterla e' sicuro).
	 */
	const PARTI = array( 'database', 'plugins', 'themes', 'uploads', 'altro' );

	/** In quale parte di un ripristino sta un file (percorso relativo a wp-content). */
	public static function parte( $p ) {
		$primo = strtolower( strtok( str_replace( '\\', '/', ltrim( (string) $p, '/' ) ), '/' ) );
		return in_array( $primo, array( 'plugins', 'themes', 'uploads' ), true ) ? $primo : 'altro';
	}

	public function __construct( $origine, $config, $stato = null, $ripresa_dopo_crash = false ) {
		$this->o = $origine;
		$this->c = $config;
		$this->m = $origine->manifesto();   // letto una volta sola, prima di scorrere le voci
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,40}$/', (string) $config['prefisso'] ) ) {
			throw new Errore( __( 'Invalid table prefix.', 'backmason' ) );
		}
		$segn = (string) ( $this->m['database']['segnaposto'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_{}]{4,40}$/', $segn ) ) {
			throw new Errore( __( 'The prefix placeholder is missing or invalid in the manifest.', 'backmason' ) );
		}
		$this->segnaposto = $segn;
		$this->controllaTipo();
		if ( $stato ) {
			if ( ! isset( $stato['tmp'] ) || ! preg_match( self::RE_TMP, $stato['tmp'] ) ) {
				throw new Errore( __( 'Job started by an older version of the plugin: start the import again.', 'backmason' ) );
			}
			$this->stato = $stato;
			if ( $ripresa_dopo_crash && $this->stato['fase'] === 'db' ) {
				$this->stato['da']   = null;
				$this->stato['inTx'] = false;
				$this->riporto( '' );
			}
		} else {
			$file = array();
			$db   = array();
			$saltati = array();
			foreach ( $origine->indice as $k => $v ) {
				$t = $origine->tipo( $k );
				if ( $t === 'file' ) {
					// una voce per percorso (senza badare a maiuscole: su Windows A.txt e a.txt sono lo stesso file); vince
					// l'ultima, come se si scrivessero in fila. Due voci sullo stesso file farebbero scontrare temporanei e
					// copie "di prima" nella posa. Nomi che sembrano i nostri temporanei: saltati.
					$rel = Percorsi::sicuro( $v['p'] );
					$chi = $rel === null ? 'x:' . $k : strtolower( $rel );
					if ( $rel !== null && preg_match( '/\.trasloco-(tmp|old-[0-9a-f]{6})$/i', $rel ) ) {
						$saltati[] = $v['p'];
						continue;
					}
					unset( $file[ $chi ] );
					$file[ $chi ] = $k;
				} elseif ( $t === 'db' ) {
					$db[ $v['p'] ] = $k;
				}
			}
			$file = array_values( $file );
			ksort( $db, SORT_STRING );
			// ripristino di una parte: solo = elenco fra database, plugins, themes, uploads, altro (il resto di wp-content)
			$solo = array_intersect( (array) ( $config['solo'] ?? array() ), self::PARTI );
			if ( $solo ) {
				$file = array_values( array_filter( $file, function ( $k ) use ( $origine, $solo ) {
					return in_array( self::parte( $origine->indice[ $k ]['p'] ), $solo, true );
				} ) );
				if ( ! in_array( 'database', $solo, true ) ) {
					$db = array();
				}
				if ( ! $file && ! $db ) {
					throw new Errore( __( 'The archive contains nothing of what you selected.', 'backmason' ) );
				}
			}
			@unlink( rtrim( (string) $config['lavoro'], '/\\' ) . '/posa.txt' );   // di un'importazione precedente
			@unlink( rtrim( (string) $config['lavoro'], '/\\' ) . '/corrente.txt' );
			@unlink( rtrim( (string) $config['lavoro'], '/\\' ) . '/posati.txt' );
			if ( ! $db && ( ! $solo || in_array( 'database', $solo, true ) ) ) {
				throw new Errore( __( 'The archive has no database.', 'backmason' ) );
			}
			$this->controllaSpazio( $origine, $file, $db, $config );
			// tabelle temporanee: tt<4 esadecimali>_; al posto di quelle vere solo alla fine, tutte insieme (fase scambio)
			$this->stato = array( 'fase' => 'controllo', 'file' => $file, 'db' => array_values( $db ), 'i' => 0, 'da' => null, 'scritti' => 0,
				// prefisso legato al lavoro, non casuale: se il primo passo cade prima di salvare lo stato, la ripartenza
				// riusa le stesse tabelle temporanee (DROP + CREATE) invece di lasciarne in giro di vecchie
				'inTx' => false, 'tmp' => 'tt' . substr( hash( 'sha256', (string) $config['lavoro'] . '|' . $config['prefisso'] ), 0, 6 ) . '_', 'conteggi' => array( 'file' => 0, 'trattenuti' => 0, 'sospetti' => array(), 'byte' => 0, 'istruzioni' => 0,
				'cambiati' => 0, 'illeggibili' => 0, 'saltati' => $saltati ) );
		}
	}

	public function stato() {
		return $this->stato;
	}

	/** Cosa dice la copia sul tipo di sito. */
	private function controllaTipo() {
		$multi = ! empty( $this->m['multisito'] );
		foreach ( $this->o->indice as $voce ) {
			$multi = $multi || ( $voce['p'] ?? '' ) === 'multisite.json';   // lo scrive il .wpress di una rete
		}
		if ( $multi ) {
			throw new Errore( __( 'Backmason does not work on multisite networks.', 'backmason' ) );
		}
	}

	private static function dbLocale( $c ) {
		return in_array( strtolower( (string) ( $c['db']['host'] ?? '' ) ), array( '', 'localhost', '127.0.0.1', '::1' ), true );
	}

	/** Spazio che deve restare mentre si scrive: sotto questo ci si ferma (il sito e' ancora com'era). */
	const RISERVA_MIN = 33554432;

	private static function mb( $byte ) {
		return number_format( $byte / 1048576, 0, '.', '' ) . ' MB';
	}

	/** Spazio libero dove il lavoro scrive, o null se il server non lo dice (allora non si puo' controllare). */
	private static function libero( $dir ) {
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}
		$d = rtrim( str_replace( '\\', '/', (string) $dir ), '/' );
		for ( $i = 0; $d !== '' && ! is_dir( $d ) && $i < 12; $i++ ) {
			$d = dirname( $d );
		}
		$l = $d === '' ? false : @disk_free_space( $d );
		return $l === false ? null : (float) $l;
	}

	/**
	 * Prima di cominciare: quanto spazio serve per quello che l'archivio dichiara (file e, se il database sta sullo
	 * stesso server, anche le sue tabelle temporanee) piu' una riserva. Un archivio molto compresso o piu' grande del
	 * disco si ferma qui, con un messaggio, invece di riempire il disco a meta'.
	 */
	private function controllaSpazio( $origine, $file, $db, $config ) {
		$previsti = 0;
		foreach ( $file as $k ) {
			$previsti += (int) ( $origine->indice[ $k ]['s'] ?? 0 );
		}
		if ( self::dbLocale( $config ) ) {
			foreach ( $db as $k ) {
				$previsti += (int) ( $origine->indice[ $k ]['s'] ?? 0 );
			}
		}
		$libero  = self::libero( $config['lavoro'] );
		$riserva = (int) ( $config['riserva'] ?? max( self::RISERVA_MIN * 2, (int) ( $previsti * 0.05 ) ) );
		if ( $libero !== null && $libero < $previsti + $riserva ) {
			throw new Errore( sprintf( /* translators: %1$s, %2$s, %3$s: names, numbers or messages filled in at run time. */ __( 'Not enough free disk space: this restore needs about %1$s plus a safety margin of %2$s, and only %3$s is free. Free some space or restore only part of the site. Nothing has been changed.', 'backmason' ), self::mb( $previsti ), self::mb( $riserva ), self::mb( $libero ) ) );
		}
	}

	/** Durante la scrittura: il disco non deve scendere sotto la riserva minima. */
	private function spazioOk( $dir ) {
		$l = self::libero( $dir );
		if ( $l !== null && $l < self::RISERVA_MIN ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The disk is almost full (%s free): stopping before it runs out. The site has not been changed.', 'backmason' ), self::mb( $l ) ) );
		}
	}

	private function tempo() {
		return microtime( true ) < $this->fine_passo;
	}

	private function sostituzioni() {
		if ( ! $this->sost ) {
			$m      = $this->m;
			$vecchi = array_merge( array( $m['sito']['url'] ?? '', $m['sito']['home'] ?? '' ), (array) ( $m['sito']['altri'] ?? array() ) );
			$this->sost = new Sostituzioni( $vecchi, $this->c['url'], (string) ( $m['sito']['percorso'] ?? '' ), $this->c['percorso'],
				array( $this->segnaposto => $this->c['prefisso'] ), array( $this->segnaposto => $this->stato['tmp'] ) );
		}
		return $this->sost;
	}

	private function db() {
		if ( ! $this->db ) {
			$this->db = Db::connetti( $this->c['db'] );
			$this->db->query( 'SET FOREIGN_KEY_CHECKS=0' );
			// dump di siti vecchi: date 0000-00-00 e simili; una riga con id 0 deve restare 0, come fa mysqldump
			$this->db->query( "SET SESSION sql_mode='NO_AUTO_VALUE_ON_ZERO'" );
			if ( $this->stato['inTx'] ) {
				$this->db->query( 'START TRANSACTION' );
			}
		}
		return $this->db;
	}

	/** Un passo; true quando l'importazione (file e database) e' finita. */
	public function passo( $budget = 20.0 ) {
		$this->fine_passo = microtime( true ) + $budget;
		$ok = false;
		try {
			while ( $this->stato['fase'] !== 'fine' && $this->tempo() ) {
				switch ( $this->stato['fase'] ) {
					case 'controllo':   // tutte le istruzioni del database controllate prima di toccare qualsiasi cosa
						if ( $this->sql( false ) ) {
							$this->prefissoLibero();
							// da qui le tabelle tt..._ sono di questo lavoro: solo ora abbandona() puo' toglierle (un
							// lavoro respinto perche' il prefisso era occupato non tocca quelle di un altro)
							$this->stato['tmpPreso'] = true;
							$this->avanti( 'db' );
							break 2;    // fine del passo: lo stato "db" va salvato prima di creare tabelle temporanee
						}
						break;
					case 'db':          // in tabelle temporanee: il sito resta com'era
						if ( $this->sql( true ) ) {
							$this->legamiEsterni();
							// prova di ripristino: il database si e' caricato, qui ci si ferma (poi abbandona() toglie tutto)
							$this->avanti( empty( $this->c['soloProva'] ) ? 'file' : 'fine' );
						}
						break;
					case 'file':        // in file temporanei accanto a quelli veri: il sito resta com'era
						if ( $this->file() ) {
							$this->avanti( 'posa' );
							break 2;    // fine del passo: chi ci chiama puo' prepararsi prima che i file veri cambino
						}
						break;
					case 'posa':        // i file temporanei prendono il posto di quelli veri (solo rename)
						if ( $this->posa() ) {
							$this->avanti( 'scambio' );
							break 2;    // fine del passo: lo scambio si fa in un passo suo, con lo stato salvato prima
						}
						break;
					case 'scambio':     // tabelle temporanee al posto di quelle vere, in un colpo solo
						if ( $this->stato['inTx'] ) {
							$this->db()->query( 'COMMIT' );
							$this->stato['inTx'] = false;
						}
						// l'archivio arriva senza plugin attivi: chi sta importando deve restarlo anche nel database nuovo,
						// altrimenti dopo lo scambio nessuno risponde piu' ai passi
						if ( ! empty( $this->c['proprio'] )
							&& self::tabelle( $this->db(), $this->stato['tmp'] . 'options' ) ) {
							Finitura::scriviAttivi( $this->db(), $this->stato['tmp'], serialize( array( $this->c['proprio'] ) ) );
						}
						if ( $this->stato['db'] ) {   // vuoto: ripristino dei soli file
								self::scambia( $this->db(), $this->stato['tmp'], $this->c['prefisso'] );
						}
						$this->avanti( 'fine' );
						break;
				}
			}
			$ok = true;
		} finally {
			if ( $this->sost ) {
				$this->stato['conteggi']['cambiati']    += $this->sost->cambiati;
				$this->stato['conteggi']['illeggibili'] += $this->sost->illeggibili;
				$this->sost->cambiati    = 0;
				$this->sost->illeggibili = 0;
			}
			if ( $this->db ) {
				if ( $this->stato['inTx'] ) {
					// fine normale del passo: si conferma e si riapre al passo dopo; errore: si annulla
					$this->db->query( $ok ? 'COMMIT' : 'ROLLBACK' );
				}
				$this->db->close();
				$this->db = null;
			}
		}
		return $this->stato['fase'] === 'fine';
	}

	private function avanti( $fase ) {
		$this->stato['fase']    = $fase;
		$this->stato['i']       = 0;
		$this->stato['da']      = null;
		$this->stato['scritti'] = 0;
		$this->riporto( '' );
	}

	/**
	 * Dove va un file: wp-content, oppure da parte (trattieni) se e' codice che WordPress carica da solo (mu-plugins,
	 * drop-in e index.php nella radice di wp-content). Il codice eseguibile dentro uploads e' 'sospetto': non si scrive.
	 * Confronti senza maiuscole/minuscole: su Windows MU-PLUGINS e mu-plugins sono la stessa cartella.
	 * @return array( cartella base, 'wp'|'tenuto'|'sospetto' )
	 */
	private function destinazione( $p ) {
		$b   = strtolower( $p );
		$ext = strtolower( pathinfo( $b, PATHINFO_EXTENSION ) );
		if ( strpos( $b, 'uploads/' ) === 0 && in_array( $ext, self::CODICE, true ) ) {
			$via = rtrim( $this->c['trattieni'], '/\\' );
			return array( $via, 'sospetto' );
		}
		if ( strpos( $b, 'mu-plugins/' ) === 0 || ( strpos( $b, '/' ) === false && in_array( $ext, self::CODICE, true ) ) ) {
			return array( $this->c['trattieni'], 'tenuto' );
		}
		return array( $this->c['contenuto'], 'wp' );
	}

	/**
	 * I file: ognuno si scrive in un file temporaneo accanto (anche tra un passo e l'altro) e solo quando la voce e'
	 * finita e controllata (impronte/crc) prende il posto di quello vero. Un archivio danneggiato non rovina un file
	 * buono, e un collegamento fisso (hard link) esistente non viene scritto attraverso.
	 */
	private function file() {
		$viste = array();
		while ( $this->stato['i'] < count( $this->stato['file'] ) && $this->tempo() ) {
			$k   = $this->stato['file'][ $this->stato['i'] ];
			$v   = $this->o->indice[ $k ];
			$rel = Percorsi::sicuro( $v['p'] );
			if ( $rel === null || strpos( strtolower( $rel ), '__trasloco/' ) === 0 ) {
				$this->stato['conteggi']['saltati'][] = $v['p'];
				$this->stato['i']++;
				$this->stato['da'] = null;
				continue;
			}
			// voci da lasciare stare (es. il plugin Trasloco che sta lavorando e la sua cartella dei backup)
			$salta = (array) ( $this->c['salta'] ?? array() );
			foreach ( $salta as $s ) {
				if ( $s !== '' && strpos( strtolower( $rel ), strtolower( $s ) ) === 0 ) {
					$this->stato['i']++;
					$this->stato['da'] = null;
					continue 2;
				}
			}
			list( $base, $tipo ) = $this->destinazione( $rel );
			$base = rtrim( str_replace( '\\', '/', $base ), '/' );
			$cart = strpos( $rel, '/' ) === false ? '' : substr( $rel, 0, strrpos( $rel, '/' ) );
			$crea = $tipo !== 'sospetto';   // di un file che non si scrive non si creano nemmeno le cartelle
			if ( $crea ) {
				if ( ! is_dir( $base ) && ! @mkdir( $base, 0777, true ) ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot create %s', 'backmason' ), $base ) );
				}
				if ( is_link( $base ) ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Unsafe destination path: %s', 'backmason' ), $base ) );
				}
				Percorsi::cartella( $base, $cart, $viste );
			}
			$finale = $base . '/' . $rel;
			// un mu-plugin o drop-in aspetta con un nome che il server non esegue: il suo torna quando va al suo posto
			if ( $tipo === 'tenuto' && ! empty( $this->c['inerte'] ) && in_array( strtolower( pathinfo( $rel, PATHINFO_EXTENSION ) ), self::CODICE, true ) ) {
				$finale = preg_replace( '/\.([a-z0-9]+)$/i', '~$1.trattenuto', $finale );
			}
			// il temporaneo sta nella cartella del lavoro (protetta), non accanto al file vero: in wp-content un
			// visitatore potrebbe scaricare il sorgente di plugin e temi finche' non e' posato
			$app = self::appoggio( $this->c['lavoro'] );
			if ( ! is_dir( $app ) && ! @mkdir( $app, 0700, true ) && ! is_dir( $app ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot create %s', 'backmason' ), $app ) );
			}
			$tmp = $app . '/' . sprintf( '%07d', $this->stato['i'] ) . '.trasloco-tmp';
			if ( is_link( $finale ) || is_dir( $finale ) || is_link( $tmp ) || is_dir( $tmp ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Unsafe destination path: %s', 'backmason' ), $finale ) );
			}
			// lavoro iniziato con la 0.2.2 e ripreso a meta' di questo file: il suo temporaneo parziale e' accanto al file
			// vero (leggibile dal web) e non e' nel giornale; il file riparte da capo qui sotto, quello si toglie subito
			if ( $this->stato['da'] !== null && ! is_file( $tmp ) ) {
				$vecchio_tmp = $finale . '.trasloco-tmp';
				clearstatcache( true, $vecchio_tmp );
				if ( is_file( $vecchio_tmp ) && ! is_link( $vecchio_tmp ) ) {
					@unlink( $vecchio_tmp );
				}
			}
			// ripresa: il temporaneo deve esserci ed essere lungo almeno quanto dice lo stato; altrimenti (il passo
			// interrotto l'aveva gia' completato e rinominato, o il disco ha perso dati) il file riparte da capo
			if ( $this->stato['da'] !== null ) {
				clearstatcache( true, $tmp );
				if ( ! is_file( $tmp ) || filesize( $tmp ) < $this->stato['scritti'] ) {
					$this->stato['da']      = null;
					$this->stato['scritti'] = 0;
				}
			}
			// il temporaneo si annota su disco PRIMA di crearlo: se il processo muore mentre lo scrive, chi abbandona
			// l'importazione lo trova lo stesso
			$this->segnaCorrente( $tmp );
			if ( $this->stato['da'] === null ) {
				@unlink( $tmp );   // un temporaneo vecchio (anche un collegamento) non si riusa mai
				$h = @fopen( $tmp, 'xb' );
				$this->stato['scritti'] = 0;
			} else {
				$h = @fopen( $tmp, 'r+b' );
				if ( $h ) {
					if ( ! ftruncate( $h, $this->stato['scritti'] ) || fseek( $h, $this->stato['scritti'] ) !== 0 ) {
						throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Could not resume %s.', 'backmason' ), $finale ) );
					}
				}
			}
			if ( ! $h ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot write %s', 'backmason' ), $tmp ) );
			}
			$this->stato['corrente'] = $tmp;   // da togliere se l'importazione si ferma qui
			$finito = true;
			try {
				$this->spazioOk( $app );
				$n_pezzi = 0;
				foreach ( $this->o->pezzi( $k, $this->stato['da'] ) as $pz ) {
					// una voce non puo' superare quanto dichiara; in un .wpress compresso la misura dichiarata e' quella
					// COMPRESSA, i dati decompressi possono essere di piu' (ogni pezzo ha comunque il suo tetto, e lo spazio si controlla)
					if ( ! ( method_exists( $this->o, 'compresso' ) && $this->o->compresso() ) && $this->stato['scritti'] + strlen( $pz['dati'] ) > $v['s'] ) {
						throw new Errore( __( 'An entry of the archive is larger than it declares: stopping. The site has not been changed.', 'backmason' ) );
					}
					if ( ++$n_pezzi % 32 === 0 ) {
						$this->spazioOk( $app );
					}
					Percorsi::scrivi( $h, $pz['dati'] );
					$this->stato['scritti'] += strlen( $pz['dati'] );
					$this->stato['da']       = $pz;
					unset( $this->stato['da']['dati'] );
					if ( ! $this->tempo() ) {
						$finito = false;
						break;
					}
				}
			} catch ( Errore $e ) {
				fclose( $h );
				@unlink( $tmp );
				throw $e;
			}
			if ( ! fclose( $h ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Writing %s failed.', 'backmason' ), $finale ) );
			}
			if ( ! $finito ) {
				return false;   // si riprende dallo stesso punto al passo dopo
			}
			if ( $this->stato['da'] === null && $v['s'] === 0 ) {
				// voce vuota: il generatore ha comunque controllato l'impronta
			}
			if ( $tipo === 'sospetto' && $this->innocuo( $tmp ) ) {
				// index.php vuoto o "Silence is golden" (servono solo a nascondere l'elenco della cartella): al suo posto
				list( $base, $tipo ) = array( rtrim( str_replace( '\\', '/', $this->c['contenuto'] ), '/' ), 'wp' );
				Percorsi::cartella( $base, $cart, $viste );
				$finale = $base . '/' . $rel;
				if ( is_link( $finale ) || is_dir( $finale ) ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Unsafe destination path: %s', 'backmason' ), $finale ) );
				}
			}
			// il file pronto resta temporaneo: prende il posto di quello vero solo nella fase "posa", quando tutti i file
			// sono scritti (disco pieno o archivio rotto a meta' = sito com'era)
			if ( ! empty( $v['t'] ) ) {
				@touch( $tmp, (int) $v['t'] );
			}
			if ( $tipo === 'sospetto' ) {
				@unlink( $tmp );   // PHP dentro uploads: non si scrive da nessuna parte, resta solo nell'archivio
			} else {
				$this->aggiungiRiga( 'posa.txt', array( $tmp, $finale ) );
			}
			$this->stato['corrente'] = null;
			if ( $tipo === 'sospetto' ) {
				$this->stato['conteggi']['sospetti'][] = $rel;
			} else {
				$this->stato['conteggi'][ $tipo === 'tenuto' ? 'trattenuti' : 'file' ]++;
			}
			$this->stato['conteggi']['byte'] += $this->stato['scritti'];
			$this->stato['i']++;
			$this->stato['da']      = null;
			$this->stato['scritti'] = 0;
		}
		return $this->stato['i'] >= count( $this->stato['file'] );
	}

	private function posaFile() {
		return rtrim( $this->c['lavoro'], '/\\' ) . '/posa.txt';
	}

	/** Il temporaneo che si sta per scrivere, su disco (corrente.txt nella cartella del lavoro). */
	private function segnaCorrente( $tmp ) {
		$f = rtrim( $this->c['lavoro'], '/\\' ) . '/corrente.txt';
		if ( @file_get_contents( $f ) === $tmp ) {
			return;
		}
		if ( file_put_contents( $f, $tmp, LOCK_EX ) !== strlen( $tmp ) ) {
			throw new Errore( __( 'Could not write the work file (disk full?).', 'backmason' ) );
		}
	}

	/**
	 * Una riga JSON in un file di lavoro. Se un'interruzione aveva lasciato una riga a meta' in fondo, prima si taglia:
	 * una riga rotta non deve mai incollarsi alla successiva.
	 */
	private function aggiungiRiga( $nome, $dati ) {
		$f    = rtrim( $this->c['lavoro'], '/\\' ) . '/' . $nome;
		$riga = json_encode( $dati, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		if ( $riga === false ) {
			throw new Errore( __( 'Invalid file name (not UTF-8): import stopped.', 'backmason' ) );
		}
		$riga .= "\n";
		if ( empty( $this->giornali[ $nome ] ) ) {
			clearstatcache( true, $f );
			if ( is_file( $f ) && filesize( $f ) > 0 ) {
				$h = fopen( $f, 'r+b' );
				if ( ! $h ) {
					throw new Errore( __( 'Could not read the work file.', 'backmason' ) );
				}
				$n = filesize( $f );
				fseek( $h, $n - 1 );
				if ( fread( $h, 1 ) !== "\n" ) {
					$taglio = 0;
					for ( $p = $n - 2; $p >= 0; $p-- ) {   // fino all'ultimo a capo
						fseek( $h, $p );
						if ( fread( $h, 1 ) === "\n" ) {
							$taglio = $p + 1;
							break;
						}
					}
					ftruncate( $h, $taglio );
				}
				fclose( $h );
			}
			$this->giornali[ $nome ] = true;
		}
		if ( file_put_contents( $f, $riga, FILE_APPEND | LOCK_EX ) !== strlen( $riga ) ) {
			throw new Errore( __( 'Could not write the work file (disk full?).', 'backmason' ) );
		}
	}

	/** Giornale della posa: tmp => array( finale, c'era gia' un file? ). Vale la prima riga di ogni tmp. */
	private static function righePosati( $lavoro ) {
		$f   = rtrim( (string) $lavoro, '/\\' ) . '/posati.txt';
		$out = array();
		foreach ( is_file( $f ) ? (array) file( $f, FILE_IGNORE_NEW_LINES ) : array() as $riga ) {
			$x = json_decode( $riga, true );
			if ( is_array( $x ) && count( $x ) === 3 && is_string( $x[0] ) && is_string( $x[1] ) && is_bool( $x[2] ) && ! isset( $out[ $x[0] ] ) ) {
				$out[ $x[0] ] = array( $x[1], $x[2] );
			}
		}
		return $out;
	}

	/** Cartella di appoggio dei file in arrivo e di quelli di prima: dentro la cartella del lavoro. */
	private static function appoggio( $lavoro ) {
		return rtrim( str_replace( '\\', '/', (string) $lavoro ), '/' ) . '/posa';
	}

	/**
	 * Nome del file vero tenuto da parte durante la posa (per rimetterlo se l'importazione si ferma): accanto al suo
	 * temporaneo nella cartella di appoggio; per i lavori iniziati con la 0.2.2 (temporaneo accanto al file) com'era.
	 */
	private static function vecchioFile( $tmp, $finale, $tmp_prefisso ) {
		if ( $tmp !== $finale . '.trasloco-tmp' ) {
			return substr( $tmp, 0, -13 ) . '.trasloco-old';
		}
		return $finale . '.trasloco-old-' . substr( $tmp_prefisso, 2, 6 );
	}

	/** $p sta dentro $base (confronto sui nomi, senza . e ..; su Windows senza badare alle maiuscole)? */
	private static function dentro( $p, $base ) {
		$p    = str_replace( '\\', '/', (string) $p );
		$base = rtrim( str_replace( '\\', '/', (string) $base ), '/' );
		$l    = strlen( $base ) + 1;
		if ( $base === '' || strlen( $p ) <= $l || preg_match( '#(^|/)\.\.?(/|$)#', $p ) ) {
			return false;
		}
		return DIRECTORY_SEPARATOR === '\\' ? strncasecmp( $p, $base . '/', $l ) === 0 : strncmp( $p, $base . '/', $l ) === 0;
	}

	/**
	 * Una riga dei giornali della posa e' credibile? Il temporaneo nella cartella di appoggio (o accanto al file, lavori
	 * della 0.2.2) e il file finale dentro una delle cartelle dell'importazione, anche seguendo i collegamenti. Chi
	 * potesse scrivere in posa.txt non deve poter far spostare o togliere file altrove.
	 * $basi null = chiamante che non le conosce: si controlla solo il temporaneo.
	 */
	private static function rigaSicura( $tmp, $finale, $lavoro, $basi ) {
		$t   = str_replace( '\\', '/', (string) $tmp );
		$f   = str_replace( '\\', '/', (string) $finale );
		$app = self::appoggio( $lavoro );
		$ok  = ( self::dentro( $t, $app ) && preg_match( '/^\d{1,9}\.trasloco-tmp$/', substr( $t, strlen( $app ) + 1 ) ) )
			|| ( $t === $f . '.trasloco-tmp' && strpos( $f, "\0" ) === false );
		if ( ! $ok || $basi === null ) {
			return $ok;
		}
		foreach ( (array) $basi as $b ) {
			if ( self::dentro( $f, $b ) ) {
				$vb = realpath( (string) $b );
				$vd = realpath( dirname( $f ) );
				return $vb === false || $vd === false || $vd === $vb || self::dentro( $vd, $vb );
			}
		}
		return false;
	}

	/** Le cartelle in cui l'importazione mette i file (per rigaSicura). */
	private function basi() {
		return array( $this->c['contenuto'], $this->c['trattieni'] );
	}

	/** Le righe di posa.txt (tmp => finale, senza doppioni); errore se una riga e' rotta. */
	private static function righePosa( $lavoro ) {
		$f   = rtrim( (string) $lavoro, '/\\' ) . '/posa.txt';
		$out = array();
		if ( ! is_file( $f ) ) {
			return $out;
		}
		foreach ( (array) file( $f, FILE_IGNORE_NEW_LINES ) as $riga ) {
			if ( trim( $riga ) === '' ) {
				continue;
			}
			$x = json_decode( $riga, true );
			if ( is_array( $x ) && count( $x ) === 2 && is_string( $x[0] ) && is_string( $x[1] ) && substr( $x[0], -13 ) === '.trasloco-tmp' ) {
				$out[ $x[0] ] = $x[1];
			}
		}
		return $out;
	}

	/**
	 * Fase "posa": ogni file temporaneo pronto (elenco in posa.txt) prende il posto di quello vero. Solo rename, veloce.
	 * Il file vero di prima non si perde: diventa <file>.trasloco-old-<lavoro>, da rimettere se l'importazione si ferma
	 * prima dello scambio del database (abbandona) o da togliere quando tutto e' finito (togliFileVecchi).
	 * Ripetibile: una riga il cui temporaneo non c'e' piu' era gia' stata posata. 'da' = punto in posa.txt.
	 */
	private function posa() {
		$f = $this->posaFile();
		if ( ! is_file( $f ) ) {
			return true;
		}
		$h = fopen( $f, 'rb' );
		if ( ! $h || fseek( $h, (int) $this->stato['da'] ) !== 0 ) {
			throw new Errore( __( 'Could not read the work file.', 'backmason' ) );
		}
		$finito = false;
		try {
			while ( $this->tempo() ) {
				$riga = fgets( $h );
				if ( $riga === false ) {
					$finito = true;
					break;
				}
				if ( trim( $riga ) === '' ) {
					$this->stato['da'] = ftell( $h );
					continue;
				}
				$x = json_decode( trim( $riga ), true );
				if ( ! ( is_array( $x ) && count( $x ) === 2 && is_string( $x[0] ) && is_string( $x[1] ) && substr( $x[0], -13 ) === '.trasloco-tmp' ) ) {
					// mai saltare una riga: un file non posato vorrebbe dire sito a meta'
					throw new Errore( __( 'The work file posa.txt is damaged: import stopped before changing the site.', 'backmason' ) );
				}
				list( $tmp, $finale ) = $x;
				if ( ! self::rigaSicura( $tmp, $finale, $this->c['lavoro'], $this->basi() ) ) {
					throw new Errore( __( 'The work file posa.txt contains a misplaced path: import stopped before changing the site.', 'backmason' ) );
				}
				clearstatcache();
				if ( is_file( $tmp ) && ! is_link( $tmp ) ) {
					if ( is_link( $finale ) || is_dir( $finale ) ) {
						throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Unsafe destination path: %s', 'backmason' ), $finale ) );
					}
					$vecchio = self::vecchioFile( $tmp, $finale, $this->stato['tmp'] );
					// nel giornale PRIMA di toccare il file: per tornare indietro non si deve mai indovinare se c'era
					if ( $this->posati === null ) {
						$this->posati = self::righePosati( $this->c['lavoro'] );
					}
					if ( ! isset( $this->posati[ $tmp ] ) ) {
						if ( file_exists( $vecchio ) ) {
							throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s already exists: import stopped so the previous file is not lost.', 'backmason' ), $vecchio ) );
						}
						$c_era = file_exists( $finale );
						$this->aggiungiRiga( 'posati.txt', array( $tmp, $finale, $c_era ) );
						$this->posati[ $tmp ] = array( $finale, $c_era );
					}
					if ( file_exists( $finale ) ) {
						if ( ! $this->posati[ $tmp ][1] || file_exists( $vecchio ) ) {
							throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s changed during the import: stopped so it is not lost.', 'backmason' ), $finale ) );
						}
						if ( ! @rename( $finale, $vecchio ) ) {
							throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot set aside %s', 'backmason' ), $finale ) );
						}
					}
					if ( ! @rename( $tmp, $finale ) ) {
						throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot move %s into place', 'backmason' ), $finale ) );
					}
				}
				$this->stato['da'] = ftell( $h );
			}
		} finally {
			fclose( $h );
		}
		return $finito;
	}

	/**
	 * Una tabella del sito che NON e' nell'archivio ma ha una chiave esterna verso una che verra' sostituita resterebbe
	 * legata alla vecchia (poi tolta): meglio fermarsi prima di toccare il sito.
	 */
	private function legamiEsterni() {
		$tmp  = $this->stato['tmp'];
		$sost = array();
		foreach ( self::tabelle( $this->db(), $tmp ) as $t ) {
			$sost[ strtolower( $this->c['prefisso'] . substr( $t, strlen( $tmp ) ) ) ] = true;
		}
		$r = $this->db()->query( 'SELECT DISTINCT TABLE_NAME, REFERENCED_TABLE_NAME FROM information_schema.KEY_COLUMN_USAGE
			WHERE REFERENCED_TABLE_SCHEMA = DATABASE() AND REFERENCED_TABLE_NAME IS NOT NULL' );
		if ( ! $r ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Could not check the linked tables: %s', 'backmason' ), $this->db()->error ) );
		}
		while ( $x = $r->fetch_row() ) {
			if ( isset( $sost[ strtolower( $x[1] ) ] ) && ! isset( $sost[ strtolower( $x[0] ) ] ) ) {
				throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Table %1$s, which is not in the archive, is linked to %2$s, which would be replaced: import stopped before changing the site.', 'backmason' ), $x[0], $x[1] ) );
			}
		}
	}

	/** Prima di creare tabelle: nessuna tabella con il prefisso temporaneo (o delle vecchie) deve esserci gia'. */
	private function prefissoLibero() {
		$tmp = $this->stato['tmp'];
		$gia = array_merge( self::tabelle( $this->db(), $tmp ), self::tabelle( $this->db(), 'to' . substr( $tmp, 2 ) ) );
		if ( $gia ) {
			throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'The database already has %1$s* or to%2$s* tables (another import is running or was left unfinished?): import stopped before touching the site.', 'backmason' ), $tmp, substr( $tmp, 2 ) ) );
		}
	}

	/** Un PHP in uploads innocuo: vuoto oppure solo "<?php // Silence is golden" (con o senza ?>). */
	private function innocuo( $file ) {
		clearstatcache( true, $file );
		if ( filesize( $file ) > 200 ) {
			return false;
		}
		$t = trim( (string) file_get_contents( $file ) );
		return $t === '' || (bool) preg_match( '/^<\?php\s*(?:\/\/\s*Silence is golden\.?\s*)?(?:\?>)?$/i', $t );
	}

	/** Riporto: l'istruzione non ancora finita alla fine di un passo (su file, puo' essere grande). */
	private function riporto( $testo = null ) {
		$f = rtrim( $this->c['lavoro'], '/\\' ) . '/riporto.sql';
		if ( $testo === null ) {
			return is_file( $f ) ? (string) file_get_contents( $f ) : '';
		}
		if ( $testo === '' ) {
			@unlink( $f );
			return '';
		}
		if ( file_put_contents( $f, $testo ) !== strlen( $testo ) ) {
			throw new Errore( __( 'Could not write the work file (disk full?).', 'backmason' ) );
		}
		return $testo;
	}

	/** Istruzioni del database: $esegui false = solo controllo; true = esecuzione con le sostituzioni. */
	private function sql( $esegui ) {
		while ( $this->stato['i'] < count( $this->stato['db'] ) && $this->tempo() ) {
			$k      = $this->stato['db'][ $this->stato['i'] ];
			$istr   = $this->stato['da'] === null ? '' : $this->riporto();
			$resto  = '';
			$finito = true;
			if ( $esegui && self::dbLocale( $this->c ) ) {   // a ogni passo, anche corto: lo stato non porta un contatore
				$this->spazioOk( $this->c['lavoro'] );
			}
			foreach ( $this->o->pezzi( $k, $this->stato['da'] ) as $pz ) {
				// database sullo stesso server: anche le tabelle riempiono il disco (ogni pezzo, circa 1 MB)
				if ( $esegui && self::dbLocale( $this->c ) ) {
					$this->spazioOk( $this->c['lavoro'] );
				}
				$righe = explode( "\n", $resto . $pz['dati'] );
				$resto = array_pop( $righe );
				// limite anche mentre si accumula una riga lunghissima senza a capo
				if ( strlen( $resto ) + strlen( $istr ) > Sql::MAX_ISTRUZIONE ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Database statement too long (over %s MB).', 'backmason' ), ( Sql::MAX_ISTRUZIONE >> 20 ) ) );
				}
				foreach ( $righe as $riga ) {
					$istr .= $riga . "\n";
					if ( strlen( $istr ) > Sql::MAX_ISTRUZIONE ) {
						throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Database statement too long (over %s MB).', 'backmason' ), ( Sql::MAX_ISTRUZIONE >> 20 ) ) );
					}
					if ( Sql::completa( $istr ) ) {
						$this->istruzione( $istr, $esegui );
						$istr = '';
					}
				}
				$this->stato['da'] = $pz;
				unset( $this->stato['da']['dati'] );
				if ( ! $this->tempo() ) {
					$finito = false;
					break;
				}
			}
			if ( ! $finito ) {
				$this->riporto( $istr . $resto );
				return false;
			}
			$istr .= $resto;
			if ( trim( $istr ) !== '' ) {
				$this->istruzione( $istr, $esegui );
			}
			$this->riporto( '' );
			$this->stato['i']++;
			$this->stato['da'] = null;
		}
		return $this->stato['i'] >= count( $this->stato['db'] );
	}

	private function istruzione( $sql, $esegui ) {
		if ( Sql::soloCommenti( $sql ) ) {
			return;
		}
		$ok = Sql::ammessa( $sql, $this->segnaposto );
		if ( $ok !== true ) {
			throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'The database in the archive contains a statement that is not allowed (%1$s): import stopped%2$s', 'backmason' ), $ok, ( $esegui ? '.' : __( ' before touching the database.', 'backmason' ) ) ) );
		}
		if ( ! $esegui ) {
			// nomi delle tabelle: con il prefisso temporaneo, quello delle vecchie e quello finale devono stare nei 64
			// caratteri di MySQL, altrimenti lo scambio fallirebbe a meta' strada
			// come Sql::ammessa: i commenti a riga intera in testa non contano
			$righe = explode( "\n", $sql );
			while ( $righe ) {
				$t = ltrim( $righe[0], " \t\r" );
				if ( $t === '' || strncmp( $t, '--', 2 ) === 0 || $t[0] === '#' ) {
					array_shift( $righe );
					continue;
				}
				break;
			}
			if ( preg_match( '/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?' . preg_quote( $this->segnaposto, '/' ) . '([^`\s(]*)/i', implode( "\n", $righe ), $m ) ) {
				$lun = strlen( $m[1] ) + max( strlen( $this->stato['tmp'] ), strlen( $this->c['prefisso'] ) );
				if ( $lun > 64 ) {
					throw new Errore( sprintf( /* translators: %1$s, %2$s, %3$s: names, numbers or messages filled in at run time. */ __( 'Table name too long for this site (%1$s%2$s, %3$s characters with the temporary prefix; the maximum is 64): import stopped before touching the database.', 'backmason' ), $this->c['prefisso'], $m[1], $lun ) );
				}
			}
			return;
		}
		$sql = $this->opzioniWpress( $sql );
		$sql = $this->sostituzioni()->istruzione( $sql );
		if ( preg_match( '/^\s*CREATE TABLE/i', $sql ) ) {
			$sql = $this->collazioni( $sql );
		}
		$t = strtoupper( trim( $sql ) );
		if ( $t === 'START TRANSACTION;' || $t === 'BEGIN;' ) {
			$this->stato['inTx'] = true;
		} elseif ( $t === 'COMMIT;' ) {
			$this->stato['inTx'] = false;
		}
		if ( ! $this->db()->query( $sql ) ) {
			throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Database error: %1$s in: %2$s', 'backmason' ), $this->db()->error, substr( preg_replace( '/\s+/', ' ', $sql ), 0, 150 ) ) );
		}
		$this->stato['conteggi']['istruzioni']++;
	}

	/** Tabelle del database il cui nome inizia con $prefisso (senza badare a maiuscole: MariaDB su Windows le abbassa). */
	private static function tabelle( $db, $prefisso ) {
		$out = array();
		$r   = $db->query( 'SHOW TABLES' );
		if ( ! $r ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Could not list the tables: %s', 'backmason' ), $db->error ) );
		}
		while ( $t = $r->fetch_row() ) {
			if ( strncasecmp( $t[0], $prefisso, strlen( $prefisso ) ) === 0 ) {
				$out[] = $t[0];
			}
		}
		return $out;
	}

	/**
	 * Le tabelle temporanee (tt1234_x) prendono il posto di quelle vere (wp_x) con UN solo RENAME TABLE (atomico: o tutte
	 * o nessuna); le vecchie passano a to1234_x e restano finche' chi importa non chiama togliVecchie() dopo la
	 * finitura riuscita (se qualcosa va storto dopo lo scambio, il database di prima c'e' ancora). Ripetibile dopo
	 * un'interruzione: se il RENAME e' gia' avvenuto non ci sono piu' temporanee e non fa niente. Le tabelle del sito
	 * che l'archivio non ha restano dove sono.
	 */
	public static function scambia( $db, $tmp, $prefisso ) {
		$vecchio = 'to' . substr( $tmp, 2 );
		$nuove   = self::tabelle( $db, $tmp );
		if ( $nuove ) {
			$tutte = array();
			foreach ( self::tabelle( $db, '' ) as $t ) {
				$tutte[ strtolower( $t ) ] = $t;
			}
			$coppie = array();
			foreach ( $nuove as $t ) {
				$resto  = substr( $t, strlen( $tmp ) );
				$finale = $prefisso . $resto;
				if ( isset( $tutte[ strtolower( $finale ) ] ) ) {
					$coppie[] = '`' . $tutte[ strtolower( $finale ) ] . '` TO `' . $vecchio . $resto . '`';
				}
				$coppie[] = "`$t` TO `$finale`";
			}
			if ( ! $db->query( 'RENAME TABLE ' . implode( ', ', $coppie ) ) ) {
				throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Swapping the tables failed: %s', 'backmason' ), $db->error ) );
			}
		}
	}

	/** Dopo la finitura riuscita: via le tabelle del sito di prima (to1234_x). */
	public static function togliVecchie( $config_db, $stato ) {
		if ( ! is_array( $stato ) || empty( $stato['tmp'] ) || ! preg_match( self::RE_TMP, $stato['tmp'] ) ) {
			return;
		}
		$db = Db::connetti( $config_db );
		try {
			$via = self::tabelle( $db, 'to' . substr( $stato['tmp'], 2 ) );
			if ( $via ) {
				$db->query( 'SET FOREIGN_KEY_CHECKS=0' );
				if ( ! $db->query( 'DROP TABLE `' . implode( '`, `', $via ) . '`' ) ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Old tables not removed: %s', 'backmason' ), $db->error ) );
				}
			}
		} finally {
			$db->close();
		}
	}

	/**
	 * Importazione abbandonata (errore o scadenza). Tocca solo cio' che e' di questo lavoro (stato['tmpPreso']).
	 * - Database NON ancora scambiato: i file posati tornano quelli di prima, quelli nuovi si tolgono, via i temporanei:
	 *   il sito torna com'era.
	 * - Scambio gia' avvenuto: database e file sono quelli nuovi; le tabelle vecchie (to..._) non si toccano.
	 * RIPETIBILE: se si interrompe o un'operazione non riesce (eccezione), si richiama e riprende; i giornali si tolgono
	 * solo quando tutto e' riuscito. Prima i file e poi le tabelle temporanee: finche' ci sono, lo scambio non e'
	 * avvenuto. Restituisce quante tabelle vecchie ci sono.
	 */
	public static function abbandona( $config_db, $stato, $lavoro = null, $basi = null ) {
		if ( ! is_array( $stato ) || empty( $stato['tmp'] ) || ! preg_match( self::RE_TMP, $stato['tmp'] ) || empty( $stato['tmpPreso'] ) ) {
			return 0;
		}
		$db = Db::connetti( $config_db );
		try {
			$nuove   = self::tabelle( $db, $stato['tmp'] );
			$vecchie = self::tabelle( $db, 'to' . substr( $stato['tmp'], 2 ) );
			// senza tabelle vecchie (il sito non aveva nessuna di quelle tabelle) conta la fase raggiunta
			$scambiato = ! $nuove && ( $vecchie || in_array( $stato['fase'] ?? '', array( 'scambio', 'fine' ), true ) );
			if ( $lavoro !== null ) {
				self::annullaFile( rtrim( (string) $lavoro, '/\\' ), $stato['tmp'], $scambiato, $basi );
			}
			if ( $nuove ) {
				$db->query( 'SET FOREIGN_KEY_CHECKS=0' );
				if ( ! $db->query( 'DROP TABLE IF EXISTS `' . implode( '`, `', $nuove ) . '`' ) ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Temporary tables not removed: %s', 'backmason' ), $db->error ) );
				}
			}
		} finally {
			$db->close();
		}
		return $scambiato ? count( $vecchie ) : 0;
	}

	/** Il database e' gia' quello nuovo? */
	public static function scambiato( $config_db, $stato ) {
		if ( ! is_array( $stato ) || empty( $stato['tmp'] ) || ! preg_match( self::RE_TMP, $stato['tmp'] ) || empty( $stato['tmpPreso'] ) ) {
			return false;
		}
		$db = Db::connetti( $config_db );
		try {
			return ! self::tabelle( $db, $stato['tmp'] ) &&
				( self::tabelle( $db, 'to' . substr( $stato['tmp'], 2 ) ) || in_array( $stato['fase'] ?? '', array( 'scambio', 'fine' ), true ) );
		} finally {
			$db->close();
		}
	}

	private static function annullaFile( $dir, $prefisso_tmp, $scambiato, $basi = null ) {
		$righe  = self::righePosa( $dir );
		$posati = self::righePosati( $dir );
		$errori = array();
		$togli  = function ( $f ) use ( &$errori ) {
			clearstatcache();
			if ( is_file( $f ) && ! is_link( $f ) && ! @unlink( $f ) ) {
				$errori[] = sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'cannot remove %s', 'backmason' ), $f );
			}
		};
		// il file che si stava scrivendo, se non era ancora nell'elenco
		$cor = @file_get_contents( "$dir/corrente.txt" );
		if ( is_string( $cor ) && ! isset( $righe[ $cor ] ) && substr( $cor, -13 ) === '.trasloco-tmp' ) {
			$togli( $cor );
		}
		foreach ( array_reverse( $righe, true ) as $tmp => $finale ) {
			if ( ! self::rigaSicura( $tmp, $finale, $dir, $basi ) ) {
				continue;   // riga fuori posto (giornale manomesso): non si tocca niente
			}
			if ( ! $scambiato && isset( $posati[ $tmp ] ) ) {
				$vecchio = self::vecchioFile( $tmp, $finale, $prefisso_tmp );
				clearstatcache();
				if ( $posati[ $tmp ][1] ) {          // prima c'era un file: se e' da parte, torna; se no e' gia' al suo posto
					if ( is_file( $vecchio ) && ! @rename( $vecchio, $finale ) ) {
						$errori[] = sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'cannot put back %1$s (it is in %2$s)', 'backmason' ), $finale, $vecchio );
					}
				} elseif ( ! is_file( $tmp ) ) {     // prima non c'era e il nuovo e' stato posato: si toglie
					$togli( $finale );
				}
			}
			$togli( $tmp );
		}
		if ( $errori ) {
			throw new Errore( sprintf( /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Rollback not completed (you can repeat it): %1$s%2$s', 'backmason' ), implode( '; ', array_slice( $errori, 0, 3 ) ), ( count( $errori ) > 3 ? sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( ' and %s more', 'backmason' ), ( count( $errori ) - 3 ) ) : '' ) ) );
		}
		if ( ! $scambiato ) {   // dopo lo scambio il giornale serve ancora, per togliere i file di prima
			foreach ( array( 'posa.txt', 'posati.txt', 'corrente.txt' ) as $n ) {
				if ( is_file( "$dir/$n" ) && ! @unlink( "$dir/$n" ) ) {
					throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Rolled back, but %s cannot be removed (you can repeat it).', 'backmason' ), $n ) );
				}
			}
			@rmdir( self::appoggio( $dir ) );   // solo se vuota
		}
	}

	/**
	 * Finito tutto: via i file di prima tenuti da parte durante la posa, e i file di lavoro. $basi: le cartelle
	 * dell'importazione (contenuto, trattieni), come per abbandona(): una riga del giornale fuori posto non fa togliere
	 * niente.
	 */
	public static function togliFileVecchi( $lavoro, $stato, $basi = null ) {
		if ( ! is_array( $stato ) || empty( $stato['tmp'] ) || ! preg_match( self::RE_TMP, $stato['tmp'] ) ) {
			return;
		}
		$dir    = rtrim( (string) $lavoro, '/\\' );
		$errori = 0;
		foreach ( self::righePosati( $dir ) as $tmp => $x ) {
			if ( ! self::rigaSicura( $tmp, $x[0], $dir, $basi ) ) {
				continue;
			}
			$vecchio = self::vecchioFile( $tmp, $x[0], $stato['tmp'] );
			if ( $x[1] && is_file( $vecchio ) && ! is_link( $vecchio ) && ! @unlink( $vecchio ) ) {
				$errori++;
			}
		}
		if ( $errori ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s previous files (.trasloco-old*) not removed.', 'backmason' ), $errori ) );
		}
		@unlink( "$dir/posa.txt" );
		@unlink( "$dir/posati.txt" );
		@unlink( "$dir/corrente.txt" );
		@rmdir( self::appoggio( $dir ) );   // solo se vuota
	}

	/**
	 * .wpress: ServMask mette il segnaposto al posto del prefisso in TUTTI i nomi delle opzioni che iniziano con il
	 * prefisso (es. wpgn_calendar_...), e su un sito con prefisso nuovo wp_ si scontrerebbero con opzioni gia' presenti
	 * (wp_calendar_... vero). Come nel formato nostro, si traduce solo <prefisso>user_roles; gli altri nomi tornano con
	 * il prefisso d'origine, cioe' esattamente come erano nel sito esportato.
	 */
	private function opzioniWpress( $sql ) {
		if ( $this->m['formato'] !== 'wpress' ) {
			return $sql;
		}
		$orig = (string) ( $this->m['database']['prefisso'] ?? '' );
		$s    = preg_quote( $this->segnaposto, '/' );
		if ( ! preg_match( '/^[A-Za-z0-9_]{1,40}$/', $orig ) || ! preg_match( '/^\s*INSERT\s+INTO\s+`?' . $s . 'options`?\s+VALUES\s*\(/i', $sql ) ) {
			return $sql;
		}
		// solo la colonna option_name: la stringa subito dopo "(<numero>," di ogni riga
		$pezzi = Sql::pezzi( $sql );
		if ( $pezzi === null ) {
			return $sql;
		}
		$out   = '';
		$prima = '';
		$segn  = $this->segnaposto;
		foreach ( $pezzi as $p ) {
			if ( $p[0] === 'fuori' ) {
				$out  .= $p[1];
				$prima = $p[1];
				continue;
			}
			$v = $p[1];
			if ( preg_match( '/\(\s*\d+\s*,\s*$/', $prima ) && strncmp( $v, $segn, strlen( $segn ) ) === 0 && $v !== $segn . 'user_roles' ) {
				$v = $orig . substr( $v, strlen( $segn ) );
			}
			$out  .= "'" . $v . "'";
			$prima = '';
		}
		return $out;
	}

	/** Collazioni di MySQL 8 che MariaDB (o MySQL vecchi) non conosce: sostituite con equivalenti. */
	private function collazioni( $sql ) {
		if ( $this->collazioni === null ) {
			$r = $this->db()->query( "SHOW COLLATION LIKE 'utf8mb4_0900_ai_ci'" );
			$this->collazioni = $r && $r->num_rows > 0;
		}
		if ( $this->collazioni ) {
			return $sql;
		}
		return preg_replace( array( '/utf8mb4_0900_[a-z_]+/i', '/utf8_0900_[a-z_]+/i' ), array( 'utf8mb4_unicode_520_ci', 'utf8_unicode_520_ci' ), $sql );
	}
}

/**
 * Esecuzione a passi con stato su file e segnale "passo in corso": se un passo si interrompe (crash, timeout del
 * server) il segnale resta, e il passo dopo lo sa (le istruzioni gia' confermate non vanno ripetute
 * a meta'). Lo stato si salva in modo atomico (file temporaneo + rinomina).
 */
class Lavoro {
	private $dir;

	public function __construct( $dir ) {
		$this->dir = rtrim( $dir, '/\\' );
		// solo per chi esegue PHP: dentro ci sono stato, giornali e file in arrivo
		if ( ! is_dir( $this->dir ) && ! @mkdir( $this->dir, 0700, true ) ) {
			throw new Errore( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Cannot create %s', 'backmason' ), $this->dir ) );
		}
		// il segno per l'annullamento si prepara subito: poi bastera' rinominarlo (riesce anche a disco pieno)
		if ( ! is_file( $this->dir . '/segno' ) && ! is_file( $this->dir . '/da-annullare' ) && file_put_contents( $this->dir . '/segno', '1' ) !== 1 ) {
			throw new Errore( __( 'Could not write the work file.', 'backmason' ) );
		}
	}

	/** Da qui si torna solo indietro. Si scrive PRIMA di annullare: un lavoro annullato a meta' non riparte in avanti. */
	public function annullare() {
		if ( ! $this->daAnnullare() && ! @rename( $this->dir . '/segno', $this->dir . '/da-annullare' ) ) {
			throw new Errore( __( 'Cannot mark the job for cancellation.', 'backmason' ) );
		}
	}

	public function daAnnullare() {
		clearstatcache();
		return is_file( $this->dir . '/da-annullare' );
	}

	public function stato() {
		$f = $this->dir . '/stato.json';
		return is_file( $f ) ? json_decode( (string) file_get_contents( $f ), true ) : null;
	}

	/** Il passo prima si era interrotto? */
	public function interrotto() {
		return is_file( $this->dir . '/passo-in-corso' );
	}

	public function inizia() {
		if ( file_put_contents( $this->dir . '/passo-in-corso', (string) time() ) === false ) {
			throw new Errore( __( 'Could not write the work file.', 'backmason' ) );
		}
	}

	public function salva( $stato ) {
		$f   = $this->dir . '/stato.json';
		$tmp = $f . '.tmp';
		$j   = json_encode( $stato, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );
		if ( $j === false || file_put_contents( $tmp, $j ) !== strlen( $j ) || ! @rename( $tmp, $f ) ) {
			throw new Errore( __( 'Could not write the job state.', 'backmason' ) );
		}
		@unlink( $this->dir . '/passo-in-corso' );
	}

	public function finisci() {
		@unlink( $this->dir . '/stato.json' );
		@unlink( $this->dir . '/passo-in-corso' );
		@unlink( $this->dir . '/segno' );
		@unlink( $this->dir . '/da-annullare' );
	}
}
