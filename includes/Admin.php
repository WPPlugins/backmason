<?php
/**
 * Trasloco - pagina in bacheca (Strumenti > Backmason): Esporta, Importa, Backup. Le richieste AJAX preparano i lavori;
 * i passi li fa Passo.php (admin-ajax). Permesso richiesto: manage_options. Ogni richiesta ha il suo nonce.
 */
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages are data, escaped where they are shown (esc_html in PHP; esc() or textContent in JS).
// phpcs:disable WordPress.WP.AlternativeFunctions -- multi-gigabyte files are streamed, resumed and renamed in place (WP_Filesystem cannot).

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Admin {
	const TENTATIVI = 5;     // password sbagliate prima della pausa
	const PAUSA     = 900;   // secondi

	public static function avvia() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'risorse' ) );
		foreach ( array( 'esporta', 'info', 'importa', 'carica', 'elenco', 'nota', 'programma', 'registro', 'prova', 'cloud_salva', 'cloud_collega', 'cloud_collega_passo', 'cloud_elenco', 'cloud_accoda', 'cloud_passo' ) as $a ) {
			add_action( 'wp_ajax_trasloco_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
		add_action( 'admin_post_trasloco_scarica', array( __CLASS__, 'scarica' ) );
		add_action( 'admin_post_trasloco_elimina', array( __CLASS__, 'elimina' ) );
	}

	/** Chi puo' usare Backmason. */
	public static function puo() {
		return current_user_can( 'manage_options' );
	}

	public static function menu() {
		if ( ! self::puo() ) {
			return;
		}
		add_management_page( TRASLOCO_NOME, TRASLOCO_NOME, 'manage_options', 'backmason', array( __CLASS__, 'pagina' ) );
	}

	public static function risorse( $hook ) {
		if ( strpos( (string) $hook, '_page_backmason' ) === false ) {   // tools_page_backmason
			return;
		}
		wp_enqueue_style( 'backmason', plugins_url( 'assets/backmason.css', TRASLOCO_FILE ), array(), TRASLOCO_VERSIONE );
		wp_enqueue_script( 'backmason', plugins_url( 'assets/backmason.js', TRASLOCO_FILE ), array(), TRASLOCO_VERSIONE, true );
		$max = (int) wp_max_upload_size();
		wp_localize_script( 'backmason', 'Trasloco', array(
			'ajax'   => admin_url( 'admin-ajax.php' ),
			'passo'  => Trasloco_Passo::url(),
			'nonce'  => wp_create_nonce( 'trasloco' ),
			'pezzo'  => max( 262144, min( 8388608, $max > 0 ? (int) ( $max * 0.8 ) : 2097152 ) ),
			'login'  => wp_login_url(),
			'lingua' => str_replace( '_', '-', get_user_locale() ),
			'testi'  => Trasloco_Testi::js(),
			'scarica' => wp_nonce_url( admin_url( 'admin-post.php?action=trasloco_scarica' ), 'trasloco' ),
			'elimina' => wp_nonce_url( admin_url( 'admin-post.php?action=trasloco_elimina' ), 'trasloco' ),
		) );
	}

	private static function controlla() {
		if ( ! self::puo() ) {
			wp_send_json( array( 'errore' => __( 'Permission denied.', 'backmason' ) ), 403 );
		}
		if ( ! check_ajax_referer( 'trasloco', 'nonce', false ) ) {
			wp_send_json( array( 'errore' => __( 'The page has expired: reload it.', 'backmason' ) ), 403 );
		}
	}

	/** Limite ai tentativi di password (Argon2id costa memoria: niente prove a raffica). */
	private static function tentativi_ok() {
		$k = 'trasloco_tentativi_' . get_current_user_id();
		return (int) get_transient( $k ) < self::TENTATIVI;
	}

	private static function tentativo_sbagliato() {
		$k = 'trasloco_tentativi_' . get_current_user_id();
		set_transient( $k, (int) get_transient( $k ) + 1, self::PAUSA );
	}

	/** Apre un archivio controllando la password (con il limite ai tentativi). */
	private static function apri( $file, $password ) {
		if ( $password !== '' && ! self::tentativi_ok() ) {
			throw new Trasloco\Errore( __( 'Too many wrong passwords: try again in 15 minutes.', 'backmason' ) );
		}
		try {
			return Trasloco\Origini::apri( $file, $password === '' ? null : $password );
		} catch ( Trasloco\Errore $e ) {
			if ( $e->getMessage() === __( 'Wrong password.', 'backmason' ) ) {
				self::tentativo_sbagliato();
			}
			throw $e;
		}
	}

	private static function password_post() {
		return isset( $_POST['password'] ) ? (string) wp_unslash( $_POST['password'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- capability and nonce already checked by self::controlla(); a password is used as typed
	}

	public static function ajax_elenco() {
		self::controlla();
		wp_send_json( array( 'backup' => Trasloco_Cartelle::backup() ) );
	}

	public static function ajax_cloud_salva() {
		self::controlla();
		$d       = array();
		$segreti = array( 'segreto', 'password' );
		foreach ( array_keys( Trasloco_Cloud::CAMPI ) as $k ) {
			// segreti: cosi' come sono scritti (sanitize_text_field li storpierebbe)
			$v        = isset( $_POST[ $k ] ) ? (string) wp_unslash( $_POST[ $k ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- capability and nonce already checked by self::controlla(); secrets are kept as typed, the other fields go through sanitize_text_field()
			$d[ $k ] = in_array( $k, $segreti, true ) ? $v : sanitize_text_field( $v );
		}
		try {
			$n = Trasloco_Cloud::salva( $d );
			$r = array( 'fatto' => true, 'messaggio' => $n['tipo'] === '' ? __( 'Cloud off.', 'backmason' ) : __( 'Saved.', 'backmason' ) );
			if ( $n['tipo'] === 'gdrive' && ! Trasloco_Oauth::collegato( $n ) ) {
				$r['messaggio'] = __( 'Saved. Now press "Connect account".', 'backmason' );
			} elseif ( $n['tipo'] !== '' && $n['tipo'] !== 'email' ) {
				$r['messaggio'] = sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Saved and connected: %s copies in the cloud.', 'backmason' ), count( Trasloco_Cloud::elenco() ) );
			}
			$r['impronta'] = $n['impronta'];
			wp_send_json( $r );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
	}

	private static function account() {
		$d = Trasloco_Cloud::impostazioni();
		if ( $d['tipo'] !== 'gdrive' ) {
			throw new Trasloco\Errore( __( 'First choose the destination and save.', 'backmason' ) );
		}
		return $d;
	}

	public static function ajax_cloud_collega() {
		self::controlla();
		try {
			wp_send_json( Trasloco_Oauth::inizia( self::account() ) );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
	}

	public static function ajax_cloud_collega_passo() {
		self::controlla();
		try {
			wp_send_json( Trasloco_Oauth::controlla( self::account() ) );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
	}

	public static function ajax_cloud_elenco() {
		self::controlla();
		try {
			$v = array();
			foreach ( Trasloco_Cloud::elenco() as $n => $b ) {
				$v[] = array( 'nome' => $n, 'byte' => $b, 'peso' => size_format( $b, 1 ) );
			}
			wp_send_json( array( 'file' => $v ) );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
	}

	public static function ajax_cloud_accoda() {
		self::controlla();
		$azione = ( isset( $_POST['azione'] ) ? sanitize_key( wp_unslash( $_POST['azione'] ) ) : '' ) === 'giu' ? 'giu' : 'su'; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		$nome   = isset( $_POST['nome'] ) ? sanitize_file_name( wp_unslash( $_POST['nome'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		try {
			$tot = 0;
			if ( $azione === 'giu' ) {
				$el = Trasloco_Cloud::elenco();
				if ( ! isset( $el[ $nome ] ) ) {
					throw new Trasloco\Errore( __( 'It is no longer in the cloud.', 'backmason' ) );
				}
				$tot = $el[ $nome ];
			} elseif ( ! Trasloco_Cartelle::file_backup( $nome ) ) {
				throw new Trasloco\Errore( __( 'File not found.', 'backmason' ) );
			}
			Trasloco_Cloud::accoda( $azione, $nome, $tot );
			wp_send_json( array( 'fatto' => true ) );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
	}

	public static function ajax_cloud_passo() {
		self::controlla();
		wp_send_json( array( 'coda' => array_map( function ( $x ) {
			return array( 'azione' => $x['azione'], 'nome' => $x['nome'], 'percento' => (int) $x['percento'], 'messaggio' => $x['messaggio'] ?? '' );
		}, Trasloco_Cloud::avanti( 10 ) ) ) );
	}

	/** Un passo della prova di ripristino. */
	public static function ajax_prova() {
		self::controlla();
		$id = isset( $_POST['id'] ) ? sanitize_key( wp_unslash( $_POST['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		$pw = self::password_post();
		if ( $pw !== '' && ! self::tentativi_ok() ) {
			wp_send_json( array( 'finito' => true, 'riuscita' => false, 'errore' => __( 'Too many wrong passwords: try again in 15 minutes.', 'backmason' ) ) );
		}
		$r = Trasloco_Prova::passo( isset( $_POST['nome'] ) ? sanitize_file_name( wp_unslash( $_POST['nome'] ) ) : '', $pw, $id, 15 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		if ( ( $r['errore'] ?? '' ) === __( 'Wrong password.', 'backmason' ) ) {
			self::tentativo_sbagliato();
		}
		wp_send_json( $r );
	}

	/** Impostazioni delle copie programmate. */
	public static function ajax_programma() {
		self::controlla();
		$d = array();
		foreach ( array( 'frequenza', 'ora', 'tieni', 'email', 'sempre', 'senzaMedia' ) as $k ) {
			$d[ $k ] = isset( $_POST[ $k ] ) ? sanitize_text_field( wp_unslash( $_POST[ $k ] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		}
		Trasloco_Programma::salva( $d );
		$p = wp_next_scheduled( Trasloco_Programma::INIZIO );
		wp_send_json( array( 'fatto' => true, 'prossima' => $p ? wp_date( __( 'Y-m-d H:i', 'backmason' ), $p ) : '' ) );
	}

	public static function ajax_registro() {
		self::controlla();
		wp_send_json( array( 'righe' => array_map( function ( $r ) {
			return array( 'quando' => wp_date( __( 'Y-m-d H:i', 'backmason' ), (int) $r['quando'] ), 'testo' => $r['testo'], 'errore' => ! empty( $r['errore'] ) );
		}, Trasloco_Registro::righe() ) ) );
	}

	/** Nota e blocco di un backup. */
	public static function ajax_nota() {
		self::controlla();
		$f = Trasloco_Cartelle::file_backup( isset( $_POST['nome'] ) ? sanitize_file_name( wp_unslash( $_POST['nome'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		if ( ! $f ) {
			wp_send_json( array( 'errore' => __( 'File not found.', 'backmason' ) ) );
		}
		$nota = isset( $_POST['nota'] ) ? sanitize_text_field( wp_unslash( $_POST['nota'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		try {
			Trasloco_Cartelle::annota( $f, mb_substr( $nota, 0, 200 ), ! empty( $_POST['bloccato'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
		wp_send_json( array( 'fatto' => true ) );
	}

	public static function ajax_esporta() {
		self::controlla();
		try {
			$cart = Trasloco_Cartelle::prepara();
			$host = preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
			$nome = trim( $host, '-' ) . '-' . gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) ) . '.trasloco';
			$base = Trasloco_Lavori::impostazioni_wp();
			$c    = $base + array(
				'tipo'     => 'esporta',
				'archivio' => $cart['backup'] . '/' . $nome,
				'password' => self::password_post() !== '' ? self::password_post() : null,
				'opzioni'  => array(
					'senzaMedia'     => ! empty( $_POST['senzaMedia'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
					'escludi'        => array_merge( ! empty( $_POST['senzaPlugin'] ) ? array( 'plugins' ) : array(), ! empty( $_POST['senzaTemi'] ) ? array( 'themes' ) : array() ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
					'senzaRevisioni' => ! empty( $_POST['senzaRevisioni'] ), // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
					'senzaSpam'      => true,
					'senzaTransient' => true,
					'senzaCache'     => true,
				),
			);
			list( $id, $token ) = Trasloco_Lavori::crea( $c );
			wp_send_json( array( 'id' => $id, 'token' => $token, 'file' => $nome ) );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
	}

	/** Anteprima di un backup: da che sito viene, versioni, dimensioni. */
	public static function ajax_info() {
		self::controlla();
		$f = Trasloco_Cartelle::file_backup( isset( $_POST['nome'] ) ? sanitize_text_field( wp_unslash( $_POST['nome'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		if ( ! $f ) {
			wp_send_json( array( 'errore' => __( 'File not found.', 'backmason' ) ) );
		}
		try {
			$o    = self::apri( $f, self::password_post() );
			$m    = $o->manifesto();
			$file = 0;
			$byte = 0;
			$tutto = 0;
			foreach ( $o->indice as $k => $v ) {
				$tutto += (int) ( $v['s'] ?? 0 );
				if ( $o->tipo( $k ) === 'file' ) {
					$file++;
					$byte += $v['s'];
				}
			}
			$o->chiudi();
			$dati = array(
				'formato' => $o->formato(), 'cifrato' => $o->cifrato(), 'sito' => (string) ( $m['sito']['url'] ?? '' ),
				'wordpress' => (string) ( $m['wordpress']['versione'] ?? '' ), 'php' => (string) ( $m['php']['versione'] ?? '' ),
				'plugin' => count( (array) ( $m['plugin'] ?? array() ) ), 'tema' => (string) ( $m['tema']['stylesheet'] ?? '' ),
				'file' => $file, 'byteFile' => $byte, 'byte' => filesize( $f ),
				'controlli' => Trasloco_Controlli::hosting( $m, $tutto ),
			);
			wp_send_json( $dati );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage(), 'serve_password' => $e->getMessage() === __( 'The file is encrypted: a password is required.', 'backmason' ) ) );
		}
	}

	public static function parti_post() {
		$p = isset( $_POST['solo'] ) ? explode( ',', sanitize_text_field( wp_unslash( $_POST['solo'] ) ) ) : array(); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		$p = array_values( array_intersect( Trasloco\Importatore::PARTI, $p ) );
		if ( isset( $_POST['solo'] ) && ! $p ) {   // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla() (una scelta vuota o sbagliata non deve diventare "tutto")
			wp_send_json( array( 'errore' => __( 'Choose what to restore.', 'backmason' ) ) );
		}
		return count( $p ) === count( Trasloco\Importatore::PARTI ) ? array() : $p;   // tutte = importazione completa
	}

	public static function ajax_importa() {
		self::controlla();
		if ( empty( $_POST['conferma'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
			wp_send_json( array( 'errore' => __( 'Confirmation needed: the import replaces the whole site.', 'backmason' ) ) );
		}
		$f = Trasloco_Cartelle::file_backup( isset( $_POST['nome'] ) ? sanitize_text_field( wp_unslash( $_POST['nome'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		if ( ! $f ) {
			wp_send_json( array( 'errore' => __( 'File not found.', 'backmason' ) ) );
		}
		try {
			$pw = self::password_post();
			$o  = self::apri( $f, $pw );   // password e formato controllati prima di creare il lavoro
			$o->chiudi();
			$base = Trasloco_Lavori::impostazioni_wp();
			$c = $base + array( 'tipo' => 'importa', 'archivio' => $f, 'password' => $pw !== '' ? $pw : null, 'solo' => self::parti_post() );
			list( $id, $token ) = Trasloco_Lavori::crea( $c );
			wp_send_json( array( 'id' => $id, 'token' => $token ) );
		} catch ( Throwable $e ) {
			wp_send_json( array( 'errore' => $e->getMessage() ) );
		}
	}

	/**
	 * Caricamento a pezzi: nome, offset, pezzo (file), fine. Il file si scrive come <nome>.parte e prende il suo nome
	 * solo alla fine. Un pezzo deve iniziare esattamente dove finisce il file (niente buchi).
	 */
	public static function ajax_carica() {
		self::controlla();
		$nome = isset( $_POST['nome'] ) ? sanitize_file_name( wp_unslash( $_POST['nome'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		$uid  = isset( $_POST['carica'] ) ? sanitize_key( wp_unslash( $_POST['carica'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		$off  = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : -1; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- capability and nonce already checked by self::controlla()
		wp_send_json( Trasloco_Cartelle::ricevi( $nome, $uid, $off, $_FILES['pezzo'] ?? array(), ! empty( $_POST['fine'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- capability and nonce already checked by self::controlla(); the upload is checked by Trasloco_Cartelle::ricevi()
	}

	public static function scarica() {
		if ( ! self::puo() || ! check_admin_referer( 'trasloco' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'backmason' ) );
		}
		$f = Trasloco_Cartelle::file_backup( isset( $_GET['nome'] ) ? sanitize_text_field( wp_unslash( $_GET['nome'] ) ) : '' );
		if ( ! $f ) {
			wp_die( esc_html__( 'File not found.', 'backmason' ) );
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . basename( $f ) . '"' );
		header( 'Content-Length: ' . filesize( $f ) );
		header( 'X-Content-Type-Options: nosniff' );
		$h = fopen( $f, 'rb' );
		while ( ! feof( $h ) ) {
			echo fread( $h, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary download of the backup file
			flush();
		}
		fclose( $h );
		exit;
	}

	public static function elimina() {
		if ( ! self::puo() || ! check_admin_referer( 'trasloco' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'backmason' ) );
		}
		$f = Trasloco_Cartelle::file_backup( isset( $_GET['nome'] ) ? sanitize_text_field( wp_unslash( $_GET['nome'] ) ) : '' );
		if ( $f && ! Trasloco_Cartelle::elimina_backup( $f ) ) {
			wp_die( esc_html__( 'This backup is locked: unlock it before deleting it.', 'backmason' ) );
		}
		wp_safe_redirect( admin_url( 'tools.php?page=backmason&scheda=backup' ) );
		exit;
	}

	public static function pagina() {
		if ( ! self::puo() ) {
			return;
		}
		?>
		<div class="wrap trasloco">
			<h1><?php echo esc_html( TRASLOCO_NOME ); ?></h1>
			<nav class="nav-tab-wrapper">
				<a href="#esporta" class="nav-tab" data-scheda="esporta"><?php esc_html_e( 'Export', 'backmason' ); ?></a>
				<a href="#importa" class="nav-tab" data-scheda="importa"><?php esc_html_e( 'Import', 'backmason' ); ?></a>
				<a href="#backup" class="nav-tab" data-scheda="backup"><?php esc_html_e( 'Backups', 'backmason' ); ?></a>
				<a href="#programma" class="nav-tab" data-scheda="programma"><?php esc_html_e( 'Schedule', 'backmason' ); ?></a>
				<a href="#cloud" class="nav-tab" data-scheda="cloud"><?php esc_html_e( 'Cloud', 'backmason' ); ?></a>
				<a href="#registro" class="nav-tab" data-scheda="registro"><?php esc_html_e( 'Log', 'backmason' ); ?></a>
			</nav>

			<section class="trasloco-scheda" id="trasloco-esporta">
				<p><?php echo wp_kses_post( __( 'Creates a single file with the whole site: <code>wp-content</code> files and database. Caches, spam, temporary data and other plugins\' backups are left out.', 'backmason' ) ); ?></p>
				<p><label><input type="checkbox" id="tr-senza-media"> <?php echo wp_kses_post( __( 'Without the media library (<code>uploads</code>)', 'backmason' ) ); ?></label><br>
				<label><input type="checkbox" id="tr-senza-revisioni"> <?php esc_html_e( 'Without post revisions', 'backmason' ); ?></label><br>
				<label><input type="checkbox" id="tr-senza-plugin"> <?php esc_html_e( 'Without plugins', 'backmason' ); ?></label><br>
				<label><input type="checkbox" id="tr-senza-temi"> <?php esc_html_e( 'Without themes', 'backmason' ); ?></label></p>
				<p><label><?php esc_html_e( 'Password (optional, to encrypt the file)', 'backmason' ); ?> <input type="password" id="tr-password-esp" autocomplete="new-password"></label></p>
				<p><button class="button button-primary" id="tr-esporta"><?php esc_html_e( 'Export the site', 'backmason' ); ?></button></p>
			</section>

			<section class="trasloco-scheda" id="trasloco-importa">
				<p><?php echo wp_kses_post( __( '<strong>Importing replaces this whole site</strong> (<code>wp-content</code> files and database) with the one in the file. A <code>.trasloco</code> file or an All-in-One WP Migration <code>.wpress</code> file both work.', 'backmason' ) ); ?></p>
				<p><label><?php esc_html_e( 'Upload a file', 'backmason' ); ?> <input type="file" id="tr-file" accept=".trasloco,.wpress"></label> <button class="button" id="tr-carica"><?php esc_html_e( 'Upload', 'backmason' ); ?></button></p>
				<p><?php echo wp_kses_post( __( 'or pick one in the <a href="#backup" data-scheda="backup" class="tr-vai">Backups</a> tab.', 'backmason' ) ); ?></p>
				<div id="tr-scelto" hidden>
					<h2><?php esc_html_e( 'Selected file:', 'backmason' ); ?> <span id="tr-scelto-nome"></span></h2>
					<div id="tr-anteprima"></div>
					<p id="tr-riga-password" hidden><label><?php esc_html_e( 'File password', 'backmason' ); ?> <input type="password" id="tr-password-imp" autocomplete="off"></label> <button class="button" id="tr-prova-password"><?php esc_html_e( 'Open', 'backmason' ); ?></button></p>
					<p><label><input type="checkbox" id="tr-backup-prima" checked> <?php esc_html_e( 'Back up this site first (recommended)', 'backmason' ); ?></label><br>
					<label><input type="checkbox" id="tr-conferma"> <?php esc_html_e( 'I understand: the current site will be replaced', 'backmason' ); ?></label></p>
					<p id="tr-parti"><?php esc_html_e( 'Restore:', 'backmason' ); ?>
						<?php foreach ( array( 'database' => __( 'Database', 'backmason' ), 'plugins' => __( 'Plugins', 'backmason' ), 'themes' => __( 'Themes', 'backmason' ), 'uploads' => __( 'Media', 'backmason' ), 'altro' => __( 'Other files', 'backmason' ) ) as $v => $t ) : ?>
							<label class="tr-parte"><input type="checkbox" value="<?php echo esc_attr( $v ); ?>" checked> <?php echo esc_html( $t ); ?></label>
						<?php endforeach; ?>
					</p>
					<p><button class="button button-primary" id="tr-importa" disabled><?php esc_html_e( 'Import', 'backmason' ); ?></button></p>
					<p><button class="button" id="tr-prova"><?php esc_html_e( 'Restore test', 'backmason' ); ?></button></p>
					<p class="description"><?php esc_html_e( 'The test checks every file and loads the database into temporary tables, then removes them. Your site does not change.', 'backmason' ); ?></p>
				</div>
			</section>

			<section class="trasloco-scheda" id="trasloco-backup">
				<table class="widefat striped"><thead><tr><th><?php esc_html_e( 'File', 'backmason' ); ?></th><th><?php esc_html_e( 'Size', 'backmason' ); ?></th><th><?php esc_html_e( 'Date', 'backmason' ); ?></th><th></th></tr></thead><tbody id="tr-elenco"></tbody></table>
			</section>

			<section class="trasloco-scheda" id="trasloco-programma">
				<?php $pr = Trasloco_Programma::impostazioni(); $prossima = wp_next_scheduled( Trasloco_Programma::INIZIO ); ?>
				<p><label><?php esc_html_e( 'Automatic backups', 'backmason' ); ?> <select id="tr-pr-frequenza">
					<?php foreach ( array( '' => __( 'Never', 'backmason' ), 'daily' => __( 'Every day', 'backmason' ), 'weekly' => __( 'Every week', 'backmason' ), 'trasloco_mensile' => __( 'Every month', 'backmason' ) ) as $v => $t ) : ?>
						<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $pr['frequenza'], $v ); ?>><?php echo esc_html( $t ); ?></option>
					<?php endforeach; ?>
				</select></label> <label><?php esc_html_e( 'at hour', 'backmason' ); ?> <input type="number" id="tr-pr-ora" min="0" max="23" value="<?php echo esc_attr( $pr['ora'] ); ?>" class="small-text"></label></p>
				<p><label><?php esc_html_e( 'Keep the last', 'backmason' ); ?> <input type="number" id="tr-pr-tieni" min="1" value="<?php echo esc_attr( $pr['tieni'] ); ?>" class="small-text"> <?php esc_html_e( 'automatic backups', 'backmason' ); ?></label> <?php esc_html_e( '(locked and manual backups are kept)', 'backmason' ); ?></p>
				<p><label><input type="checkbox" id="tr-pr-senza-media" <?php checked( $pr['senzaMedia'] ); ?>> <?php esc_html_e( 'Without the media library', 'backmason' ); ?></label></p>
				<p><label><?php esc_html_e( 'Email this address if a backup fails', 'backmason' ); ?> <input type="email" id="tr-pr-email" class="regular-text" value="<?php echo esc_attr( $pr['email'] ); ?>"></label><br>
				<label><input type="checkbox" id="tr-pr-sempre" <?php checked( $pr['sempre'] ); ?>> <?php esc_html_e( 'Also email when it succeeds', 'backmason' ); ?></label></p>
				<p><button class="button button-primary" id="tr-pr-salva"><?php esc_html_e( 'Save', 'backmason' ); ?></button> <span id="tr-pr-prossima"><?php echo $prossima ? esc_html( sprintf( /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Next backup: %s', 'backmason' ), wp_date( __( 'Y-m-d H:i', 'backmason' ), $prossima ) ) ) : ''; ?></span></p>
				<p class="description"><?php esc_html_e( 'Backups start when the site receives visits (WP-Cron).', 'backmason' ); ?></p>
			</section>

			<section class="trasloco-scheda" id="trasloco-cloud">
				<?php $cl = Trasloco_Cloud::impostazioni(); ?>
				<p><label><?php esc_html_e( 'Destination', 'backmason' ); ?> <select id="tr-cl-tipo">
					<?php foreach ( array( '' => __( 'Nothing', 'backmason' ), 'gdrive' => 'Google Drive', 's3' => __( 'Amazon S3 or compatible', 'backmason' ), 'ftp' => 'FTP', 'ftps' => __( 'Encrypted FTP (FTPS)', 'backmason' ), 'sftp' => 'SFTP', 'email' => __( 'Email', 'backmason' ) ) as $v => $t ) : ?>
						<option value="<?php echo esc_attr( $v ); ?>" <?php selected( $cl['tipo'], $v ); ?>><?php echo esc_html( $t ); ?></option>
					<?php endforeach; ?>
				</select></label></p>
				<table class="form-table">
					<?php
					$righe = array(
						's3'              => array( 'endpoint' => __( 'Address (empty = Amazon)', 'backmason' ), 'regione' => __( 'Region', 'backmason' ), 'bucket' => __( 'Bucket', 'backmason' ), 'chiave' => __( 'Access key', 'backmason' ), 'segreto' => __( 'Secret key', 'backmason' ) ),
						'ftp ftps sftp'   => array( 'host' => __( 'Server', 'backmason' ), 'porta' => __( 'Port', 'backmason' ), 'utente' => __( 'User', 'backmason' ), 'password' => __( 'Password', 'backmason' ) ),
						'sftp'            => array( 'impronta' => __( 'Server key (MD5)', 'backmason' ) ),
						'gdrive s3 ftp ftps sftp' => array( 'cartella' => __( 'Folder', 'backmason' ), 'tieni' => __( 'Automatic backups to keep', 'backmason' ) ),
						'email'           => array( 'email' => __( 'Address', 'backmason' ), 'limite' => __( 'Maximum size (MB)', 'backmason' ) ),
					);
					foreach ( $righe as $per => $campi ) :
						foreach ( $campi as $k => $t ) :
							$segreto = in_array( $k, array( 'segreto', 'password' ), true );
							?>
							<tr data-per="<?php echo esc_attr( $per ); ?>"><th><label for="tr-cl-<?php echo esc_attr( $k ); ?>"><?php echo esc_html( $t ); ?></label></th>
								<td><input id="tr-cl-<?php echo esc_attr( $k ); ?>" class="regular-text" type="<?php echo $segreto ? 'password' : 'text'; ?>" autocomplete="new-password"
									value="<?php echo $segreto ? '' : esc_attr( $cl[ $k ] ); ?>" placeholder="<?php echo $segreto && $cl[ $k ] !== '' ? esc_attr__( 'saved', 'backmason' ) : ''; ?>"></td></tr>
							<?php
						endforeach;
					endforeach;
					?>
				</table>
				<p data-per="gdrive"><button class="button" id="tr-cl-collega"><?php esc_html_e( 'Connect account', 'backmason' ); ?></button>
					<span id="tr-cl-codice"><?php echo $cl['tipo'] === 'gdrive' && Trasloco_Oauth::collegato( $cl ) ? esc_html__( 'Account connected.', 'backmason' ) : ''; ?></span></p>
				<p class="description" data-per="ftp"><?php esc_html_e( 'Plain FTP sends your password and your files without encryption. Use FTPS or SFTP when your host offers them.', 'backmason' ); ?></p>
				<p class="description" data-per="ftps"><?php esc_html_e( 'FTPS: the server certificate is checked, and the folder starts at the root of the server.', 'backmason' ); ?></p>
				<p data-per="ftps"><label><input type="checkbox" id="tr-cl-autofirmato" <?php checked( ! empty( $cl['autofirmato'] ) ); ?>> <?php esc_html_e( 'Accept a self-signed or invalid certificate (less safe: the identity of the server is not checked)', 'backmason' ); ?></label></p>
				<p class="description" data-per="sftp"><?php esc_html_e( 'SFTP: leave the key empty and it is read and remembered when you save. Compare it with the one your host gives you.', 'backmason' ); ?></p>
				<p><label><input type="checkbox" id="tr-cl-automatico" <?php checked( $cl['automatico'] ); ?>> <?php esc_html_e( 'Send scheduled backups here', 'backmason' ); ?></label></p>
				<p><button class="button button-primary" id="tr-cl-salva"><?php esc_html_e( 'Save and test', 'backmason' ); ?></button> <span id="tr-cl-esito"></span></p>
				<p id="tr-cl-coda"></p>
				<div id="tr-cl-remoti"><p><button class="button" id="tr-cl-vedi"><?php esc_html_e( 'Show the backups in the cloud', 'backmason' ); ?></button></p><ul id="tr-cl-elenco"></ul></div>
			</section>

			<section class="trasloco-scheda" id="trasloco-registro">
				<table class="widefat striped"><thead><tr><th class="tr-quando"><?php esc_html_e( 'When', 'backmason' ); ?></th><th><?php esc_html_e( 'What', 'backmason' ); ?></th></tr></thead><tbody id="tr-registro"></tbody></table>
			</section>

			<div id="tr-lavoro" hidden>
				<p id="tr-messaggio"></p>
				<div class="tr-barra"><div id="tr-riempimento"></div></div>
			</div>
			<div id="tr-esito" hidden></div>
		</div>
		<?php
	}
}
