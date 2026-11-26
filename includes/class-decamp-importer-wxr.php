<?php
/**
 * Unpacks the uploaded ZIP files and turns the WordPress export file into a queue of posts to import.
 *
 * @package DecampImporter
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Only the files the import needs leave the ZIP: the export file, images, videos and documents.
 */
class Decamp_Importer_Wxr {

	/** Paths kept from the ZIP, relative to its top folder (flat folders, no hidden files). */
	const KEEP = '#(?:^|/)(wordpress/wordpress-import\.xml|(?:images|videos|files)/[^/.][^/]*)$#';

	/** File types kept in images/, videos/ and files/. Anything else in the ZIP is ignored. */
	const MEDIA_EXT = 'jpg|jpeg|png|gif|webp|avif|svg|bmp|tif|tiff|mp4|m4v|mov|webm|pdf|doc|docx|xls|xlsx|ppt|pptx|odt|ods|odp|rtf|txt|csv|zip|epub|mp3|m4a|wav';

	/**
	 * Path of the export file once unpacked.
	 *
	 * @param array $job State.
	 * @return string
	 */
	public static function xml_path( array $job ) {
		return Decamp_Importer_Job::dir( $job ) . '/site/wordpress/wordpress-import.xml';
	}

	/**
	 * Unpacks one uploaded ZIP into the import folder, then deletes the ZIP.
	 *
	 * @param array  $job State.
	 * @param string $zip_file Path of the uploaded ZIP.
	 * @return int|WP_Error Number of files kept.
	 */
	public static function extract( array $job, $zip_file ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'decamp_no_zip', __( 'This server cannot open ZIP files (the PHP zip extension is missing). Ask your host to enable it.', 'decamp-importer' ) );
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_file ) ) {
			return new WP_Error( 'decamp_bad_zip', __( 'This file is not a ZIP we can open. Upload the ZIP that Decamp gave you, without unzipping it.', 'decamp-importer' ) );
		}
		$site = Decamp_Importer_Job::dir( $job ) . '/site/';
		$kept = 0;
		for ( $i = 0; $i < $zip->numFiles; $i++ ) {
			$name = (string) $zip->getNameIndex( $i );
			if ( false !== strpos( $name, '..' ) || false !== strpos( $name, "\0" ) || ! preg_match( self::KEEP, $name, $m ) ) {
				continue;
			}
			$rel = $m[1];
			if ( 0 !== strpos( $rel, 'wordpress/' ) && ! preg_match( '/\.(' . self::MEDIA_EXT . ')$/i', $rel ) ) {
				continue;
			}
			$target = $site . $rel;
			wp_mkdir_p( dirname( $target ) );
			$in = $zip->getStream( $name );
			if ( ! $in ) {
				continue;
			}
			// Streaming copy: images and videos can be large, so they never go through memory.
			$out = fopen( $target, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming out of the ZIP into our own uploads folder.
			if ( $out ) {
				stream_copy_to_stream( $in, $out );
				fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same.
				++$kept;
			}
			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- same.
		}
		$zip->close();
		wp_delete_file( $zip_file );
		return $kept;
	}

	/**
	 * Reads the export file item by item (so big blogs don't exhaust memory), writes the queue and deletes the file.
	 *
	 * @param array $job State, updated with the number of units and the old site's address.
	 * @return true|WP_Error
	 */
	public static function build_queue( array &$job ) {
		$xml = self::xml_path( $job );
		if ( ! file_exists( $xml ) ) {
			return new WP_Error( 'decamp_no_wxr', __( 'The upload has no wordpress/wordpress-import.xml. If Decamp gave you several ZIP parts, include part 1, which holds the posts and pages.', 'decamp-importer' ) );
		}
		if ( ! class_exists( 'XMLReader' ) || ! class_exists( 'DOMDocument' ) ) {
			return new WP_Error( 'decamp_no_xml', __( 'This server is missing the PHP XML extensions (XMLReader and DOM). Ask your host to enable them.', 'decamp-importer' ) );
		}
		$reader = new XMLReader();
		if ( ! $reader->open( $xml, null, LIBXML_NONET | LIBXML_PARSEHUGE ) ) {
			return new WP_Error( 'decamp_bad_wxr', __( 'The export file could not be read.', 'decamp-importer' ) );
		}
		$units   = 0;
		$current = null;
		// Each post or page goes to its own option (not autoloaded), never to a file under uploads.
		$flush = function () use ( &$current, &$units ) {
			if ( $current ) {
				update_option( Decamp_Importer_Job::unit_option( $units ), wp_json_encode( $current ), false );
				++$units;
				$current = null;
			}
		};
		while ( $reader->read() ) {
			if ( XMLReader::ELEMENT !== $reader->nodeType ) {
				continue;
			}
			if ( 'wp:base_site_url' === $reader->name ) {
				$job['source'] = esc_url_raw( trim( $reader->readString() ) );
				continue;
			}
			if ( 'item' !== $reader->localName ) {
				continue;
			}
			$item = self::parse_item( $reader );
			if ( ! $item ) {
				continue;
			}
			if ( 'attachment' === $item['type'] ) {
				if ( $current && $item['parent'] === $current['id'] ) {
					$current['attachments'][] = $item;
				} else {
					$flush();
					$item['attachments'] = array( $item );
					$current             = $item;
				}
				continue;
			}
			if ( ! in_array( $item['type'], array( 'post', 'page' ), true ) ) {
				continue;
			}
			$flush();
			$item['attachments'] = array();
			$current             = $item;
		}
		$flush();
		$reader->close();
		// Everything the import needs from the export file is in the queue now.
		wp_delete_file( $xml );
		$job['units'] = $units;
		$job['done']  = 0;
		return true;
	}

	/**
	 * One <item> as a plain array.
	 *
	 * @param XMLReader $reader Positioned on an <item>.
	 * @return array|null
	 */
	private static function parse_item( XMLReader $reader ) {
		$doc  = new DOMDocument();
		$node = $reader->expand();
		if ( ! $node ) {
			return null;
		}
		$node = $doc->importNode( $node, true );
		$doc->appendChild( $node );
		$sx = simplexml_import_dom( $node );
		if ( ! $sx ) {
			return null;
		}
		$ns      = $sx->getNamespaces( true );
		$wp      = $sx->children( isset( $ns['wp'] ) ? $ns['wp'] : 'http://wordpress.org/export/1.2/' );
		$content = $sx->children( isset( $ns['content'] ) ? $ns['content'] : 'http://purl.org/rss/1.0/modules/content/' );
		$excerpt = $sx->children( isset( $ns['excerpt'] ) ? $ns['excerpt'] : 'http://wordpress.org/export/1.2/excerpt/' );

		$item = array(
			'id'             => (int) $wp->post_id,
			'type'           => (string) $wp->post_type,
			'title'          => (string) $sx->title,
			'link'           => (string) $sx->link,
			'content'        => (string) $content->encoded,
			'excerpt'        => (string) $excerpt->encoded,
			'date'           => (string) $wp->post_date,
			'date_gmt'       => (string) $wp->post_date_gmt,
			'modified'       => (string) $wp->post_modified,
			'modified_gmt'   => (string) $wp->post_modified_gmt,
			'slug'           => (string) $wp->post_name,
			'status'         => (string) $wp->status,
			'comment_status' => (string) $wp->comment_status,
			'menu_order'     => (int) $wp->menu_order,
			'parent'         => (int) $wp->post_parent,
			'url'            => (string) $wp->attachment_url,
			'terms'          => array(),
			'meta'           => array(),
			'comments'       => array(),
		);
		foreach ( $sx->category as $cat ) {
			$item['terms'][] = array( (string) $cat['domain'], (string) $cat['nicename'], (string) $cat );
		}
		foreach ( $wp->postmeta as $meta ) {
			$item['meta'][] = array( (string) $meta->meta_key, (string) $meta->meta_value );
		}
		foreach ( $wp->comment as $c ) {
			$item['comments'][] = array(
				'id'       => (int) $c->comment_id,
				'author'   => (string) $c->comment_author,
				'email'    => (string) $c->comment_author_email,
				'url'      => (string) $c->comment_author_url,
				'date'     => (string) $c->comment_date,
				'date_gmt' => (string) $c->comment_date_gmt,
				'content'  => (string) $c->comment_content,
				'approved' => (string) $c->comment_approved,
				'parent'   => (int) $c->comment_parent,
			);
		}
		return $item;
	}
}
