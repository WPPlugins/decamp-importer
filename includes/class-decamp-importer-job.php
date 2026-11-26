<?php
/**
 * The import in progress: its state and queue (options) and its working folder under uploads.
 *
 * @package DecampImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One import at a time. The state lives in the `decamp_importer_job` option so a closed tab can resume.
 */
class Decamp_Importer_Job {

	const OPTION = 'decamp_importer_job';
	const MAX_ERRORS = 200;

	/**
	 * Current state, or null when there is no import.
	 *
	 * @return array|null
	 */
	public static function current() {
		$job = get_option( self::OPTION );
		return is_array( $job ) ? $job : null;
	}

	/**
	 * Starts a new import, discarding any previous one.
	 *
	 * @return array
	 */
	public static function create() {
		self::delete();
		$job = array(
			'id'      => strtolower( wp_generate_password( 16, false ) ),
			'stage'   => 'upload',
			'source'  => '',
			'units'   => 0,
			'done'    => 0,
			'stats'   => array(
				'posts'          => 0,
				'pages'          => 0,
				'already'        => 0,
				'comments'       => 0,
				'media_local'    => 0,
				'media_download' => 0,
				'media_failed'   => 0,
			),
			'errors'  => array(),
			'created' => time(),
		);
		wp_mkdir_p( self::dir( $job ) . '/incoming' );
		wp_mkdir_p( self::dir( $job ) . '/site' );
		self::protect( self::base_dir() );
		self::save( $job );
		return $job;
	}

	/**
	 * Persists the state.
	 *
	 * @param array $job State.
	 */
	public static function save( array $job ) {
		update_option( self::OPTION, $job, false );
	}

	/**
	 * Removes the working folder, the queue and the state. Imported posts and media stay.
	 */
	public static function delete() {
		$job = self::current();
		if ( $job ) {
			self::remove_tree( self::dir( $job ) );
			// Imported units are already gone; delete the rest until the first missing one (also after a cut-short scan).
			$i = (int) $job['done'];
			while ( delete_option( self::unit_option( $i ) ) ) {
				++$i;
			}
		}
		delete_option( self::OPTION );
	}

	/**
	 * Option that holds one queued post or page (JSON), so its content never sits in a file under uploads.
	 *
	 * @param int $index Position in the queue.
	 * @return string
	 */
	public static function unit_option( $index ) {
		return self::OPTION . '_unit_' . (int) $index;
	}

	/**
	 * Records a problem to show at the end (capped so the option stays small).
	 *
	 * @param array  $job     State.
	 * @param string $message Plain-text message.
	 */
	public static function error( array &$job, $message ) {
		if ( count( $job['errors'] ) < self::MAX_ERRORS ) {
			$job['errors'][] = $message;
		}
	}

	/**
	 * Folder that holds every import's files.
	 *
	 * @return string
	 */
	public static function base_dir() {
		$uploads = wp_upload_dir( null, false );
		return trailingslashit( $uploads['basedir'] ) . 'decamp-import';
	}

	/**
	 * Working folder of an import.
	 *
	 * @param array $job State.
	 * @return string
	 */
	public static function dir( array $job ) {
		return self::base_dir() . '/' . preg_replace( '/[^a-z0-9]/', '', $job['id'] );
	}

	/**
	 * Keeps the folder out of directory listings and, on Apache, out of reach from the web.
	 *
	 * @param string $dir Folder.
	 */
	private static function protect( $dir ) {
		if ( ! file_exists( $dir . '/index.php' ) ) {
			file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- tiny static file in our own uploads folder.
		}
		if ( ! file_exists( $dir . '/.htaccess' ) ) {
			file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- same.
		}
	}

	/**
	 * Removes the whole uploads/decamp-import folder (on uninstall).
	 */
	public static function remove_all() {
		$base = self::base_dir();
		if ( ! is_dir( $base ) ) {
			return;
		}
		foreach ( scandir( $base ) as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}
			if ( is_dir( $base . '/' . $name ) ) {
				self::remove_tree( $base . '/' . $name );
			} else {
				wp_delete_file( $base . '/' . $name );
			}
		}
		rmdir( $base ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- our own folder.
	}

	/**
	 * Deletes a folder recursively, only inside our base folder.
	 *
	 * @param string $dir Folder.
	 */
	public static function remove_tree( $dir ) {
		$base = realpath( self::base_dir() );
		$real = realpath( $dir );
		if ( ! $base || ! $real || 0 !== strpos( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return;
		}
		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			if ( $item->isDir() && ! $item->isLink() ) {
				rmdir( $item->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- removing our own temporary folder.
			} else {
				wp_delete_file( $item->getPathname() );
			}
		}
		rmdir( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- same.
	}
}
