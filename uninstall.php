<?php
/**
 * Removes the import state and the uploaded files. Imported posts, pages and media stay.
 *
 * @package DecampImporter
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/includes/class-decamp-importer-job.php';

Decamp_Importer_Job::delete();
Decamp_Importer_Job::remove_all();
