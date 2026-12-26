<?php
/**
 * Trasloco - motore di esportazione e importazione dei siti WordPress (formato nostro e lettura dei .wpress).
 * Carica tutte le classi. PHP 7.4+, estensioni zlib e sodium (solo per la cifratura); il database lo apre chi lo usa (Db::$apri).
 */
namespace Trasloco;

// niente accesso diretto al file
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const VERSIONE = '0.4.1';

require_once __DIR__ . '/Sql.php';
require_once __DIR__ . '/Db.php';
require_once __DIR__ . '/Sostituzioni.php';
require_once __DIR__ . '/Archivio.php';
require_once __DIR__ . '/Wpress.php';
require_once __DIR__ . '/Esportatore.php';
require_once __DIR__ . '/Importatore.php';
