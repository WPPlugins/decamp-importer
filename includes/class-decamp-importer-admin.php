<?php
/**
 * The importer screen (Tools → Import → Decamp) and the AJAX steps behind it.
 *
 * @package DecampImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Upload in chunks → unpack each ZIP → read the export file → import in batches. Each step is its own request,
 * so neither the host's upload limit nor its time limit stops a big site.
 */
class Decamp_Importer_Admin {

	const NONCE = 'decamp_importer';
	const SLUG  = 'decamp';

	/**
	 * Hooks in.
	 */
	public static function init() {
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( DECAMP_IMPORTER_FILE ), array( __CLASS__, 'action_links' ) );
		foreach ( array( 'start', 'chunk', 'extract', 'scan', 'run', 'reset' ) as $step ) {
			add_action( 'wp_ajax_decamp_importer_' . $step, array( __CLASS__, 'ajax_' . $step ) );
		}
	}

	/**
	 * Lists Decamp under Tools → Import.
	 */
	public static function register() {
		if ( function_exists( 'register_importer' ) ) {
			register_importer(
				self::SLUG,
				__( 'Decamp (Wix, Squarespace, GoDaddy, Weebly, Jimdo)', 'decamp-importer' ),
				__( 'Import the ZIP from decamp.app: posts, pages, comments, categories, tags, SEO fields and every image, with 301 redirects from the old addresses.', 'decamp-importer' ),
				array( __CLASS__, 'render' )
			);
		}
	}

	/**
	 * "Import" link on the Plugins screen.
	 *
	 * @param array $links Links.
	 * @return array
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?import=' . self::SLUG ) ) . '">' . esc_html__( 'Import', 'decamp-importer' ) . '</a>' );
		return $links;
	}

	/**
	 * Script and styles, only on our screen.
	 */
	public static function assets() {
		if ( ! isset( $_GET['import'] ) || self::SLUG !== $_GET['import'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only decides whether to load our script.
			return;
		}
		$url = plugin_dir_url( DECAMP_IMPORTER_FILE );
		wp_enqueue_style( 'decamp-importer', $url . 'assets/admin.css', array(), DECAMP_IMPORTER_VERSION );
		wp_enqueue_script( 'decamp-importer', $url . 'assets/admin.js', array(), DECAMP_IMPORTER_VERSION, true );
		wp_localize_script(
			'decamp-importer',
			'decampImporter',
			array(
				'ajaxUrl'   => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( self::NONCE ),
				'chunkSize' => self::chunk_size(),
				'job'       => self::summary( Decamp_Importer_Job::current() ),
				'postsUrl'  => admin_url( 'edit.php' ),
				'pagesUrl'  => admin_url( 'edit.php?post_type=page' ),
				'i18n'      => array(
					'chooseZip'   => __( 'Choose the ZIP file first (or all its parts, if Decamp gave you several).', 'decamp-importer' ),
					/* translators: %s: file name. */
					'notZip'      => __( '%s is not a ZIP file. Upload the ZIP from Decamp without unzipping it.', 'decamp-importer' ),
					/* translators: 1: file name, 2: file number, 3: number of files, 4: percent uploaded. */
					'uploading'   => __( 'Uploading %1$s (file %2$d of %3$d): %4$d%%', 'decamp-importer' ),
					/* translators: %s: file name. */
					'unpacking'   => __( 'Unpacking %s…', 'decamp-importer' ),
					'reading'     => __( 'Reading the export file…', 'decamp-importer' ),
					/* translators: 1: items done, 2: total items. */
					'importing'   => __( 'Importing posts and pages: %1$d of %2$d', 'decamp-importer' ),
					'done'        => __( 'Import finished', 'decamp-importer' ),
					/* translators: 1: number of posts, 2: number of pages, 3: number of comments. */
					'statsItems'  => __( 'Imported: %1$d posts, %2$d pages, %3$d comments.', 'decamp-importer' ),
					/* translators: 1: files taken from the ZIP, 2: files downloaded from the old site. */
					'statsMedia'  => __( 'Added to the media library: %1$d files from the ZIP, %2$d downloaded from the old site.', 'decamp-importer' ),
					/* translators: %d: number of posts. */
					'already'     => __( 'Already here from an earlier import, left as they were: %d.', 'decamp-importer' ),
					/* translators: %d: number of files. */
					'failed'      => __( 'Images or files not imported: %d. They still point at your old site:', 'decamp-importer' ),
					'problems'    => __( 'Things to check', 'decamp-importer' ),
					'viewPosts'   => __( 'View posts', 'decamp-importer' ),
					'viewPages'   => __( 'View pages', 'decamp-importer' ),
					'cleanup'     => __( 'Clear this summary', 'decamp-importer' ),
					'cleaned'     => __( 'Cleared. The uploaded files were deleted when the import finished; your imported posts, pages and media stay.', 'decamp-importer' ),
					'resume'      => __( 'Continue the import', 'decamp-importer' ),
					'startOver'   => __( 'Start over', 'decamp-importer' ),
					'unfinished'  => __( 'An import was interrupted. Your progress is saved.', 'decamp-importer' ),
					'serverError' => __( 'The server did not answer as expected.', 'decamp-importer' ),
					'stopped'     => __( 'The import stopped. Your progress is saved: press "Continue the import".', 'decamp-importer' ),
					'leaveWarn'   => __( 'The import is still running. Leave anyway? You can continue it later.', 'decamp-importer' ),
				),
			)
		);
	}

	/**
	 * The screen.
	 */
	public static function render() {
		?>
		<div class="wrap decamp-importer">
			<h1><?php esc_html_e( 'Import a Decamp export', 'decamp-importer' ); ?></h1>
			<p class="decamp-lead">
				<?php esc_html_e( 'Upload the ZIP that Decamp gave you, without unzipping it. If it came in several parts, select them all together. Posts, pages, comments, categories, tags and SEO titles and descriptions (Yoast and Rank Math) are imported, and every image comes from the ZIP into your media library, so nothing depends on your old site.', 'decamp-importer' ); ?>
			</p>
			<noscript><div class="notice notice-error"><p><?php esc_html_e( 'This importer needs JavaScript.', 'decamp-importer' ); ?></p></div></noscript>

			<div id="decamp-error" class="notice notice-error" hidden><p></p></div>

			<div id="decamp-resume" class="decamp-box" hidden>
				<p id="decamp-resume-text"></p>
				<p>
					<button type="button" class="button button-primary" id="decamp-resume-btn"></button>
					<button type="button" class="button" id="decamp-restart-btn"></button>
				</p>
			</div>

			<div id="decamp-form" class="decamp-box">
				<p>
					<label for="decamp-files" class="decamp-label"><?php esc_html_e( 'Decamp export (.zip)', 'decamp-importer' ); ?></label>
					<input type="file" id="decamp-files" accept=".zip,application/zip" multiple>
				</p>
				<p><button type="button" class="button button-primary button-hero" id="decamp-start"><?php esc_html_e( 'Upload and import', 'decamp-importer' ); ?></button></p>
				<p class="description"><?php esc_html_e( 'Big exports are sent in small pieces, so your host\'s upload limit doesn\'t matter. You can import the same ZIP again later: what is already here is skipped.', 'decamp-importer' ); ?></p>
			</div>

			<div id="decamp-progress" class="decamp-box" hidden aria-live="polite">
				<p id="decamp-stage"></p>
				<progress id="decamp-bar" max="100" value="0"></progress>
			</div>

			<div id="decamp-result" class="decamp-box" hidden aria-live="polite"></div>

			<h2><?php esc_html_e( 'Your old addresses keep working', 'decamp-importer' ); ?></h2>
			<p>
				<?php esc_html_e( 'When your domain points at this WordPress site, visits to the old addresses (for example /post/my-trip or /blog/my-trip) are sent to the imported post or page with a permanent (301) redirect, so links and Google results keep working. Keep this plugin active for that.', 'decamp-importer' ); ?>
			</p>
			<p>
				<?php
				printf(
					/* translators: %s: link to decamp.app */
					esc_html__( 'No export yet? Get one at %s: the inventory and a preview of your posts are free.', 'decamp-importer' ),
					'<a href="https://decamp.app" target="_blank" rel="noopener">decamp.app</a>'
				);
				?>
			</p>
		</div>
		<?php
	}

	/**
	 * New import.
	 */
	public static function ajax_start() {
		self::guard();
		$job = Decamp_Importer_Job::create();
		wp_send_json_success( self::summary( $job ) );
	}

	/**
	 * One piece of one ZIP file.
	 */
	public static function ajax_chunk() {
		self::guard();
		$job    = self::job( 'upload' );
		$file   = isset( $_POST['file'] ) ? absint( $_POST['file'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$chunk  = isset( $_POST['chunk'] ) ? absint( $_POST['chunk'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same.
		$chunks = isset( $_POST['chunks'] ) ? absint( $_POST['chunks'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- same.
		$tmp    = isset( $_FILES['data']['tmp_name'] ) ? (string) $_FILES['data']['tmp_name'] : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- same; a path PHP generated for the upload.
		if ( $file > 99 || $chunks < 1 || $chunk >= $chunks || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			self::fail( __( 'A piece of the upload was rejected. Try again.', 'decamp-importer' ) );
		}
		$part = Decamp_Importer_Job::dir( $job ) . '/incoming/' . $file . '.part';
		if ( $chunk > 0 && ! file_exists( $part ) ) {
			self::fail( __( 'The upload lost a piece. Start over.', 'decamp-importer' ) );
		}
		// Appending pieces needs plain streams: WP_Filesystem can only rewrite whole files.
		$out = fopen( $part, 0 === $chunk ? 'wb' : 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- see above.
		$in  = fopen( $tmp, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- same.
		if ( ! $out || ! $in ) {
			self::fail( __( 'Could not write in the uploads folder.', 'decamp-importer' ) );
		}
		stream_copy_to_stream( $in, $out );
		fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same.
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same.
		if ( $chunk === $chunks - 1 ) {
			rename( $part, Decamp_Importer_Job::dir( $job ) . '/incoming/' . $file . '.zip' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- moving our own file within our folder.
		}
		wp_send_json_success();
	}

	/**
	 * Unpacks one uploaded ZIP.
	 */
	public static function ajax_extract() {
		self::guard();
		$job  = self::job( 'upload' );
		$file = isset( $_POST['file'] ) ? absint( $_POST['file'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in guard().
		$zip  = Decamp_Importer_Job::dir( $job ) . '/incoming/' . $file . '.zip';
		if ( ! file_exists( $zip ) ) {
			self::fail( __( 'The uploaded file is missing. Start over.', 'decamp-importer' ) );
		}
		$kept = Decamp_Importer_Wxr::extract( $job, $zip );
		if ( is_wp_error( $kept ) ) {
			self::fail( $kept->get_error_message() );
		}
		wp_send_json_success( array( 'kept' => $kept ) );
	}

	/**
	 * Reads the export file into the queue.
	 */
	public static function ajax_scan() {
		self::guard();
		$job = self::job( 'upload' );
		$ok  = Decamp_Importer_Wxr::build_queue( $job );
		if ( is_wp_error( $ok ) ) {
			self::fail( $ok->get_error_message() );
		}
		$job['stage'] = 'import';
		Decamp_Importer_Job::save( $job );
		wp_send_json_success( self::summary( $job ) );
	}

	/**
	 * Imports one batch.
	 */
	public static function ajax_run() {
		self::guard();
		$job = self::job( 'import' );
		$max = (int) ini_get( 'max_execution_time' );
		Decamp_Importer_Runner::run( $job, max( 5, min( 20, ( $max > 0 ? $max : 60 ) / 3 ) ) );
		wp_send_json_success( self::summary( $job ) );
	}

	/**
	 * Deletes the uploaded files and the import state (imported content stays).
	 */
	public static function ajax_reset() {
		self::guard();
		Decamp_Importer_Job::delete();
		wp_send_json_success();
	}

	/**
	 * Nonce and capability check for every step.
	 */
	private static function guard() {
		check_ajax_referer( self::NONCE );
		if ( ! current_user_can( 'import' ) ) {
			self::fail( __( 'You are not allowed to import content.', 'decamp-importer' ), 403 );
		}
	}

	/**
	 * The current import, which must be at the given stage.
	 *
	 * @param string $stage Expected stage.
	 * @return array
	 */
	private static function job( $stage ) {
		$job = Decamp_Importer_Job::current();
		if ( ! $job || $stage !== $job['stage'] ) {
			self::fail( __( 'This import is no longer active (another tab may have started a new one). Reload the page.', 'decamp-importer' ) );
		}
		return $job;
	}

	/**
	 * What the screen needs to know about an import.
	 *
	 * @param array|null $job State.
	 * @return array|null
	 */
	private static function summary( $job ) {
		if ( ! $job ) {
			return null;
		}
		return array(
			'stage'  => $job['stage'],
			'units'  => (int) $job['units'],
			'done'   => (int) $job['done'],
			'stats'  => $job['stats'],
			'errors' => $job['errors'],
			'source' => $job['source'],
		);
	}

	/**
	 * Upload piece size: under the host's limit, and small enough for slow connections.
	 *
	 * @return int Bytes.
	 */
	private static function chunk_size() {
		$limit = (int) wp_max_upload_size();
		$size  = $limit > 0 ? (int) ( $limit * 0.8 ) : MB_IN_BYTES;
		return max( 256 * KB_IN_BYTES, min( 2 * MB_IN_BYTES, $size ) );
	}

	/**
	 * Ends the request with an error message for the screen.
	 *
	 * @param string $message Message.
	 * @param int    $status  HTTP status.
	 */
	private static function fail( $message, $status = 400 ) {
		wp_send_json_error( array( 'message' => $message ), $status );
	}
}
