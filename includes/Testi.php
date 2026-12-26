<?php
/** I testi degli script: la chiave e' la frase inglese, il valore la traduzione. */
// phpcs:disable WordPress.WP.I18n.NoHtmlWrappedStrings -- the string is a list item used by the script.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Trasloco_Testi {
	public static function js() {
		return array(
			'Invalid answer from the server (%s).' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Invalid answer from the server (%s).', 'backmason' ),
			'retrying...' => __( 'retrying...', 'backmason' ),
			'Account connected.' => __( 'Account connected.', 'backmason' ),
			'Asking for a code...' => __( 'Asking for a code...', 'backmason' ),
			'Open %s and enter this code:' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Open %s and enter this code:', 'backmason' ),
			'Exporting' => __( 'Exporting', 'backmason' ),
			'locked' => __( 'locked', 'backmason' ),
			'Download' => __( 'Download', 'backmason' ),
			'Import this one' => __( 'Import this one', 'backmason' ),
			'To the cloud' => __( 'To the cloud', 'backmason' ),
			'Note' => __( 'Note', 'backmason' ),
			'Unlock' => __( 'Unlock', 'backmason' ),
			'Lock' => __( 'Lock', 'backmason' ),
			'Delete' => __( 'Delete', 'backmason' ),
			'No backups.' => __( 'No backups.', 'backmason' ),
			'Nothing yet.' => __( 'Nothing yet.', 'backmason' ),
			'Uploading %s' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Uploading %s', 'backmason' ),
			'Downloading %s' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Downloading %s', 'backmason' ),
			'queued: %s' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'queued: %s', 'backmason' ),
			'Upload to the cloud started: %s (Cloud tab).' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Upload to the cloud started: %s (Cloud tab).', 'backmason' ),
			'Download started: %s (Cloud tab).' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Download started: %s (Cloud tab).', 'backmason' ),
			'Reading...' => __( 'Reading...', 'backmason' ),
			'Source site' => __( 'Source site', 'backmason' ),
			'Format' => __( 'Format', 'backmason' ),
			'encrypted' => __( 'encrypted', 'backmason' ),
			'Contents' => __( 'Contents', 'backmason' ),
			'%1$s files (%2$s), %3$s active plugins, theme %4$s' => /* translators: %1$s, %2$s, %3$s, %4$s: names, numbers or messages filled in at run time. */ __( '%1$s files (%2$s), %3$s active plugins, theme %4$s', 'backmason' ),
			'Only .trasloco or .wpress files can be uploaded.' => __( 'Only .trasloco or .wpress files can be uploaded.', 'backmason' ),
			'Uploading: %1$s of %2$s' => /* translators: %1$s, %2$s: names, numbers or messages filled in at run time. */ __( 'Uploading: %1$s of %2$s', 'backmason' ),
			'Uploaded.' => __( 'Uploaded.', 'backmason' ),
			'Choose what to restore.' => __( 'Choose what to restore.', 'backmason' ),
			'Importing' => __( 'Importing', 'backmason' ),
			'Import finished.' => __( 'Import finished.', 'backmason' ),
			'%s PHP files found in uploads were NOT restored (they are still inside the backup file you imported)' => /* translators: %s: names, numbers or messages filled in at run time. */ __( '%s PHP files found in uploads were NOT restored (they are still inside the backup file you imported)', 'backmason' ),
			'Site imported.' => __( 'Site imported.', 'backmason' ),
			'The backup of the previous site is %s.' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'The backup of the previous site is %s.', 'backmason' ),
			'Users are now those of the imported site:' => __( 'Users are now those of the imported site:', 'backmason' ),
			'log in again' => __( 'log in again', 'backmason' ),
			'The database was not touched.' => __( 'The database was not touched.', 'backmason' ),
			'Good to know:' => __( 'Good to know:', 'backmason' ),
			'Import failed: %s' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Import failed: %s', 'backmason' ),
			'Export finished.' => __( 'Export finished.', 'backmason' ),
			'Exported:' => __( 'Exported:', 'backmason' ),
			'Good to know: database views not exported:' => __( 'Good to know: database views not exported:', 'backmason' ),
			'Export failed: %s' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Export failed: %s', 'backmason' ),
			'Test finished.' => __( 'Test finished.', 'backmason' ),
			'The backup can be restored:' => __( 'The backup can be restored:', 'backmason' ),
			'files are intact and the database loaded without errors. Your site did not change.' => __( 'files are intact and the database loaded without errors. Your site did not change.', 'backmason' ),
			'Test failed: %s' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Test failed: %s', 'backmason' ),
			'Testing...' => __( 'Testing...', 'backmason' ),
			'<li>Reading...</li>' => __( '<li>Reading...</li>', 'backmason' ),
			'Nothing.' => __( 'Nothing.', 'backmason' ),
			'Next backup: %s' => /* translators: %s: names, numbers or messages filled in at run time. */ __( 'Next backup: %s', 'backmason' ),
			'Automatic backups are off.' => __( 'Automatic backups are off.', 'backmason' ),
			'Note for this backup:' => __( 'Note for this backup:', 'backmason' ),
			'Delete this backup? This cannot be undone.' => __( 'Delete this backup? This cannot be undone.', 'backmason' ),
		);
	}
}
