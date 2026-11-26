<?php
/**
 * 301 redirects from the old site's addresses to the imported posts and pages.
 *
 * @package DecampImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Once the domain points at WordPress, an old address such as /post/my-trip or /blog/my-trip would be a 404.
 * Only then do we look it up among the imported posts and send a permanent redirect to where the post lives now,
 * so it keeps working even if the post's slug changes later.
 */
class Decamp_Importer_Redirects {

	/**
	 * Hooks in.
	 */
	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'maybe_redirect' ), 1 );
	}

	/**
	 * Normalized path of an address: decoded, leading slash, no trailing slash.
	 *
	 * @param string $url Address or path.
	 * @return string
	 */
	public static function path_of( $url ) {
		$path = wp_parse_url( $url, PHP_URL_PATH );
		if ( ! is_string( $path ) ) {
			return '/';
		}
		return '/' . trim( rawurldecode( $path ), '/' );
	}

	/**
	 * Redirects a 404 that matches an imported post's old address.
	 */
	public static function maybe_redirect() {
		if ( ! is_404() || empty( $_SERVER['REQUEST_URI'] ) ) {
			return;
		}
		// esc_url_raw keeps %-encoded characters (non-Latin slugs); sanitize_text_field would strip them.
		$path = self::path_of( esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) );
		if ( '/' === $path ) {
			return;
		}
		$candidates = array( $path );
		if ( preg_match( '#^/single-post/(.+)$#', $path, $m ) ) {
			$candidates[] = '/post/' . $m[1]; // Wix's older blog addresses.
		}
		foreach ( $candidates as $candidate ) {
			$ids = get_posts(
				array(
					'post_type'        => array( 'post', 'page' ),
					'post_status'      => 'publish',
					'meta_key'         => '_decamp_original_path', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- only on 404s.
					'meta_value'       => $candidate, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- same.
					'fields'           => 'ids',
					'numberposts'      => 1,
				)
			);
			if ( ! $ids ) {
				continue;
			}
			$to = get_permalink( $ids[0] );
			if ( $to && self::path_of( $to ) !== $path ) {
				wp_safe_redirect( $to, 301, 'Decamp Importer' );
				exit;
			}
		}
	}
}
