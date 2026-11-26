<?php
/**
 * Imports the queue in short batches: each post or page with its images, terms, SEO fields and comments.
 *
 * @package DecampImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every step can run twice without duplicating anything: posts are matched by their original address and
 * media by their original URL, so an import cut short by a timeout simply continues.
 */
class Decamp_Importer_Runner {

	/**
	 * Imports as many queued posts and pages as fit in the time budget.
	 *
	 * @param array $job     State (updated and saved after every item).
	 * @param float $seconds Time budget for this request.
	 */
	public static function run( array &$job, $seconds ) {
		if ( ! defined( 'WP_IMPORTING' ) ) {
			define( 'WP_IMPORTING', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- core's own flag: it skips pings and some notifications while importing.
		}
		wp_defer_term_counting( true );
		wp_defer_comment_counting( true );

		$start = microtime( true );
		while ( $job['done'] < $job['units'] && microtime( true ) - $start < $seconds ) {
			$unit = json_decode( (string) get_option( Decamp_Importer_Job::unit_option( $job['done'] ) ), true );
			if ( is_array( $unit ) ) {
				self::unit( $job, $unit );
			}
			delete_option( Decamp_Importer_Job::unit_option( $job['done'] ) );
			++$job['done'];
			Decamp_Importer_Job::save( $job );
		}
		if ( $job['done'] >= $job['units'] ) {
			$job['stage'] = 'done';
			Decamp_Importer_Job::save( $job );
			// The images and files from the ZIP are in the media library now: nothing in the working folder is needed.
			Decamp_Importer_Job::remove_tree( Decamp_Importer_Job::dir( $job ) );
		}
		wp_defer_term_counting( false );
		wp_defer_comment_counting( false );
	}

	/**
	 * One post or page with its media.
	 *
	 * @param array $job  State.
	 * @param array $unit Queue line.
	 */
	private static function unit( array &$job, array $unit ) {
		if ( 'attachment' === $unit['type'] ) {
			foreach ( $unit['attachments'] as $media ) {
				self::media( $job, $media, 0 );
			}
			return;
		}

		$post_id = self::find_post( $unit );
		$is_new  = ! $post_id;
		if ( $is_new ) {
			$post_id = self::create_post( $job, $unit );
			if ( ! $post_id ) {
				return;
			}
		} else {
			++$job['stats']['already'];
		}

		// Media: the copy in the ZIP, then point the content at it.
		$urls = array();
		$ids  = array();
		foreach ( $unit['attachments'] as $media ) {
			$attachment_id = self::media( $job, $media, $post_id );
			if ( ! $attachment_id ) {
				continue;
			}
			$ids[ $media['id'] ] = $attachment_id;
			$new                 = wp_get_attachment_url( $attachment_id );
			if ( $new && $media['url'] ) {
				$urls[ $media['url'] ]                   = $new;
				$urls[ esc_attr( $media['url'] ) ]       = $new;
				$urls[ str_replace( '&', '&#038;', $media['url'] ) ] = $new;
			}
		}
		if ( $urls ) {
			$post    = get_post( $post_id );
			$content = str_replace( array_keys( $urls ), array_values( $urls ), $post->post_content );
			if ( $content !== $post->post_content ) {
				wp_update_post(
					wp_slash(
						array(
							'ID'           => $post_id,
							'post_content' => $content,
						)
					)
				);
			}
		}
		foreach ( $unit['meta'] as $meta ) {
			if ( '_thumbnail_id' === $meta[0] && isset( $ids[ (int) $meta[1] ] ) ) {
				set_post_thumbnail( $post_id, $ids[ (int) $meta[1] ] );
			}
		}
		if ( $is_new ) {
			self::comments( $job, $post_id, $unit['comments'] );
		}
	}

	/**
	 * The post imported earlier from the same original address, if any.
	 *
	 * @param array $unit Queue line.
	 * @return int
	 */
	private static function find_post( array $unit ) {
		if ( '' === $unit['link'] ) {
			return 0;
		}
		$found = get_posts(
			array(
				'post_type'        => $unit['type'],
				'post_status'      => 'any',
				'meta_key'         => '_decamp_original_url', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup per imported post.
				'meta_value'       => $unit['link'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- same.
				'fields'           => 'ids',
				'numberposts'      => 1,
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * Inserts the post or page with its terms and meta.
	 *
	 * @param array $job  State.
	 * @param array $unit Queue line.
	 * @return int Post ID, 0 on failure.
	 */
	private static function create_post( array &$job, array $unit ) {
		$status  = in_array( $unit['status'], array( 'publish', 'draft', 'pending', 'private' ), true ) ? $unit['status'] : 'publish';
		$post_id = wp_insert_post(
			wp_slash(
				array(
					'post_type'      => $unit['type'],
					'post_title'     => $unit['title'],
					'post_content'   => $unit['content'],
					'post_excerpt'   => $unit['excerpt'],
					'post_name'      => $unit['slug'],
					'post_status'    => $status,
					'post_date'      => $unit['date'],
					'post_date_gmt'  => $unit['date_gmt'],
					'comment_status' => 'closed' === $unit['comment_status'] ? 'closed' : 'open',
					'ping_status'    => 'closed',
					'menu_order'     => $unit['menu_order'],
					'post_author'    => get_current_user_id(),
				)
			),
			true
		);
		if ( is_wp_error( $post_id ) ) {
			/* translators: 1: post title, 2: error message. */
			Decamp_Importer_Job::error( $job, sprintf( __( '"%1$s" was not imported: %2$s', 'decamp-importer' ), $unit['title'], $post_id->get_error_message() ) );
			return 0;
		}
		++$job['stats'][ 'page' === $unit['type'] ? 'pages' : 'posts' ];

		if ( 'post' === $unit['type'] ) {
			$by_tax = array(
				'category' => array(),
				'post_tag' => array(),
			);
			foreach ( $unit['terms'] as $term ) {
				list( $taxonomy, $slug, $name ) = $term;
				if ( ! isset( $by_tax[ $taxonomy ] ) || '' === $name ) {
					continue;
				}
				$existing = term_exists( $slug ? $slug : $name, $taxonomy );
				if ( ! $existing ) {
					$existing = wp_insert_term( $name, $taxonomy, $slug ? array( 'slug' => $slug ) : array() );
				}
				if ( ! is_wp_error( $existing ) ) {
					$by_tax[ $taxonomy ][] = (int) $existing['term_id'];
				}
			}
			foreach ( $by_tax as $taxonomy => $term_ids ) {
				if ( $term_ids ) {
					wp_set_post_terms( $post_id, $term_ids, $taxonomy );
				}
			}
		}

		foreach ( $unit['meta'] as $meta ) {
			if ( '_thumbnail_id' !== $meta[0] && '' !== $meta[0] ) {
				update_post_meta( $post_id, $meta[0], wp_slash( $meta[1] ) );
			}
		}
		if ( $unit['link'] ) {
			update_post_meta( $post_id, '_decamp_original_url', wp_slash( $unit['link'] ) );
			$path = Decamp_Importer_Redirects::path_of( $unit['link'] );
			if ( '/' !== $path ) {
				update_post_meta( $post_id, '_decamp_original_path', wp_slash( $path ) );
			}
		}
		return (int) $post_id;
	}

	/**
	 * Adds one image, video or document to the media library, from the ZIP when it is there.
	 *
	 * @param array $job       State.
	 * @param array $media     Attachment from the queue.
	 * @param int   $parent_id Post it belongs to (0 for none).
	 * @return int Attachment ID, 0 on failure.
	 */
	private static function media( array &$job, array $media, $parent_id ) {
		if ( '' === $media['url'] ) {
			return 0;
		}
		$existing = get_posts(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'any',
				'meta_key'         => '_decamp_source', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one lookup per image.
				'meta_value'       => $media['url'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- same.
				'fields'           => 'ids',
				'numberposts'      => 1,
			)
		);
		if ( $existing ) {
			return (int) $existing[0];
		}

		$meta = array();
		foreach ( $media['meta'] as $pair ) {
			$meta[ $pair[0] ] = $pair[1];
		}
		$local         = self::local_file( $job, $media, $meta );
		$attachment_id = $local ? self::sideload( $local, basename( $local ), $media, $parent_id, true ) : null;
		$source        = 'media_local';
		if ( ! $attachment_id || is_wp_error( $attachment_id ) ) {
			// Not in the ZIP (older exports, or a file that failed to download then): fetch it from the old site.
			$tmp = download_url( $media['url'], 60 );
			if ( is_wp_error( $tmp ) ) {
				++$job['stats']['media_failed'];
				/* translators: 1: file address, 2: error message. */
				Decamp_Importer_Job::error( $job, sprintf( __( 'Image not imported (%1$s): %2$s', 'decamp-importer' ), $media['url'], $tmp->get_error_message() ) );
				return 0;
			}
			$attachment_id = self::sideload( $tmp, self::remote_name( $media['url'], $tmp ), $media, $parent_id, false );
			$source        = 'media_download';
		}
		if ( is_wp_error( $attachment_id ) || ! $attachment_id ) {
			++$job['stats']['media_failed'];
			$message = is_wp_error( $attachment_id ) ? $attachment_id->get_error_message() : '';
			/* translators: 1: file address, 2: error message. */
			Decamp_Importer_Job::error( $job, sprintf( __( 'Image not imported (%1$s): %2$s', 'decamp-importer' ), $media['url'], $message ) );
			return 0;
		}
		++$job['stats'][ $source ];
		update_post_meta( $attachment_id, '_decamp_source', wp_slash( $media['url'] ) );
		if ( ! empty( $meta['_wp_attachment_image_alt'] ) ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $meta['_wp_attachment_image_alt'] ) );
		}
		return (int) $attachment_id;
	}

	/**
	 * Hands a file to WordPress as an upload (checks its type and builds the thumbnails).
	 *
	 * @param string $file      Path of the file.
	 * @param string $name      File name to use.
	 * @param array  $media     Attachment from the queue.
	 * @param int    $parent_id Post it belongs to.
	 * @param bool   $copy      Copy first (the ZIP's copy stays for a re-run) instead of moving.
	 * @return int|WP_Error
	 */
	private static function sideload( $file, $name, array $media, $parent_id, $copy ) {
		$tmp = $file;
		if ( $copy ) {
			$tmp = wp_tempnam( $name );
			if ( ! $tmp || ! copy( $file, $tmp ) ) {
				return new WP_Error( 'decamp_copy', __( 'Could not copy the file from the upload.', 'decamp-importer' ) );
			}
		}
		$post_data = array( 'post_excerpt' => $media['excerpt'] );
		$id        = media_handle_sideload(
			array(
				'name'     => sanitize_file_name( $name ),
				'tmp_name' => $tmp,
			),
			$parent_id,
			$media['title'],
			$post_data
		);
		if ( is_wp_error( $id ) && file_exists( $tmp ) ) {
			wp_delete_file( $tmp );
		}
		return $id;
	}

	/**
	 * Where this attachment sits in the unpacked ZIP, if it is there.
	 *
	 * @param array $job   State.
	 * @param array $media Attachment from the queue.
	 * @param array $meta  Its meta, by key.
	 * @return string Path, or '' when the ZIP doesn't have it.
	 */
	private static function local_file( array $job, array $media, array $meta ) {
		$site       = Decamp_Importer_Job::dir( $job ) . '/site/';
		$candidates = array();
		if ( ! empty( $meta['_decamp_file'] ) ) {
			$candidates[] = $meta['_decamp_file'];
		}
		// Exports made before the _decamp_file field: Wix image URLs end with the ZIP's file name.
		$base = wp_basename( (string) wp_parse_url( $media['url'], PHP_URL_PATH ) );
		if ( $base ) {
			$candidates[] = 'images/' . $base;
			$candidates[] = 'images/' . preg_replace( '/\.png$/i', '.webp', $base );
		}
		foreach ( $candidates as $rel ) {
			if ( ! preg_match( '#^(?:images|videos|files)/[^/.][^/]*$#', $rel ) ) {
				continue;
			}
			if ( is_file( $site . $rel ) ) {
				return $site . $rel;
			}
		}
		return '';
	}

	/**
	 * A file name with an extension for a downloaded file (some image URLs have none).
	 *
	 * @param string $url Original URL.
	 * @param string $tmp Downloaded file.
	 * @return string
	 */
	private static function remote_name( $url, $tmp ) {
		$name = wp_basename( (string) wp_parse_url( $url, PHP_URL_PATH ) );
		if ( '' === $name ) {
			$name = 'image';
		}
		if ( ! preg_match( '/\.[a-z0-9]{2,5}$/i', $name ) ) {
			$mime = wp_get_image_mime( $tmp );
			$ext  = $mime ? wp_get_default_extension_for_mime_type( $mime ) : '';
			if ( $ext ) {
				$name .= '.' . $ext;
			}
		}
		return $name;
	}

	/**
	 * Comments, with replies under their parent.
	 *
	 * @param array $job      State.
	 * @param int   $post_id  Post.
	 * @param array $comments Comments from the queue.
	 */
	private static function comments( array &$job, $post_id, array $comments ) {
		$ids     = array();
		$pending = $comments;
		// Parents first: a reply may come before the comment it answers.
		while ( $pending ) {
			$left = array();
			foreach ( $pending as $c ) {
				if ( $c['parent'] && ! isset( $ids[ $c['parent'] ] ) && self::has_comment( $pending, $c['parent'] ) ) {
					$left[] = $c;
					continue;
				}
				$comment_id = wp_insert_comment(
					wp_slash(
						array(
							'comment_post_ID'      => $post_id,
							'comment_author'       => $c['author'],
							'comment_author_email' => $c['email'],
							'comment_author_url'   => $c['url'],
							'comment_date'         => $c['date'],
							'comment_date_gmt'     => $c['date_gmt'],
							'comment_content'      => wp_kses_post( $c['content'] ),
							'comment_approved'     => '1' === $c['approved'] ? 1 : 0,
							'comment_parent'       => isset( $ids[ $c['parent'] ] ) ? $ids[ $c['parent'] ] : 0,
							'comment_type'         => 'comment',
						)
					)
				);
				if ( $comment_id ) {
					$ids[ $c['id'] ] = $comment_id;
					++$job['stats']['comments'];
				}
			}
			if ( count( $left ) === count( $pending ) ) {
				break; // A loop in the parent links: stop rather than spin.
			}
			$pending = $left;
		}
	}

	/**
	 * Whether a comment ID is still waiting in the list.
	 *
	 * @param array $comments Comments.
	 * @param int   $id       Comment ID.
	 * @return bool
	 */
	private static function has_comment( array $comments, $id ) {
		foreach ( $comments as $c ) {
			if ( $c['id'] === $id ) {
				return true;
			}
		}
		return false;
	}
}
