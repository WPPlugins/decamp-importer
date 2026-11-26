<?php
/**
 * Plugin Name:       Decamp Importer
 * Plugin URI:        https://decamp.app/wix-to-wordpress
 * Description:       Imports a Decamp export (Wix, Squarespace, GoDaddy, Weebly or Jimdo) into WordPress: posts, pages, comments, categories, tags, SEO fields and every image from the ZIP, with 301 redirects from the old addresses.
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Decamp
 * Author URI:        https://decamp.app
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       decamp-importer
 *
 * @package DecampImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'DECAMP_IMPORTER_VERSION', '1.0.0' );
define( 'DECAMP_IMPORTER_FILE', __FILE__ );
define( 'DECAMP_IMPORTER_DIR', plugin_dir_path( __FILE__ ) );

require_once DECAMP_IMPORTER_DIR . 'includes/class-decamp-importer-job.php';
require_once DECAMP_IMPORTER_DIR . 'includes/class-decamp-importer-wxr.php';
require_once DECAMP_IMPORTER_DIR . 'includes/class-decamp-importer-runner.php';
require_once DECAMP_IMPORTER_DIR . 'includes/class-decamp-importer-redirects.php';
require_once DECAMP_IMPORTER_DIR . 'includes/class-decamp-importer-admin.php';

Decamp_Importer_Redirects::init();
if ( is_admin() ) {
	Decamp_Importer_Admin::init();
}
