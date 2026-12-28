<?php
/**
 * Media usage scanner & reference indexer.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opinikoe_MM_Scanner {

	/**
	 * Count all image attachments in Media Library.
	 *
	 * @return int
	 */
	public static function count_image_attachments() {
		global $wpdb;

		return (int) $wpdb->get_var(
			"SELECT COUNT(ID) FROM {$wpdb->posts}
			 WHERE post_type = 'attachment'
			 AND post_status != 'trash'
			 AND post_mime_type LIKE 'image/%'"
		);
	}

	/**
	 * Build reference index of used attachment IDs and filenames across WP database.
	 *
	 * @return array
	 */
	public static function build_reference_index() {
		global $wpdb;

		$used_ids       = array(); // attachment_id => array of usage labels.
		$used_filenames = array(); // basename => array of usage labels.

		$add_id_usage = static function( $id, $label ) use ( &$used_ids ) {
			$id = (int) $id;
			if ( $id <= 0 ) {
				return;
			}
			if ( ! isset( $used_ids[ $id ] ) ) {
				$used_ids[ $id ] = array();
			}
			if ( ! in_array( $label, $used_ids[ $id ], true ) ) {
				$used_ids[ $id ][] = $label;
			}
		};

		$add_file_usage = static function( $filename, $label ) use ( &$used_filenames ) {
			$filename = strtolower( wp_basename( $filename ) );
			if ( '' === $filename ) {
				return;
			}
			if ( ! isset( $used_filenames[ $filename ] ) ) {
				$used_filenames[ $filename ] = array();
			}
			if ( ! in_array( $label, $used_filenames[ $filename ], true ) ) {
				$used_filenames[ $filename ][] = $label;
			}
		};

		// 1. Featured Images (_thumbnail_id).
		$featured_rows = $wpdb->get_results(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value != ''"
		);
		foreach ( $featured_rows as $row ) {
			$add_id_usage( $row->meta_value, sprintf( 'Featured Image (Post #%d)', (int) $row->post_id ) );
		}

		// 2. WooCommerce / Gallery IDs in postmeta (_product_image_gallery).
		$gallery_rows = $wpdb->get_results(
			"SELECT post_id, meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_product_image_gallery' AND meta_value != ''"
		);
		foreach ( $gallery_rows as $row ) {
			$ids = array_filter( array_map( 'intval', explode( ',', $row->meta_value ) ) );
			foreach ( $ids as $gid ) {
				$add_id_usage( $gid, sprintf( 'Product Gallery (Post #%d)', (int) $row->post_id ) );
			}
		}

		// 3. Site Icon & Custom Logo & Theme Mods in wp_options.
		$site_icon = (int) get_option( 'site_icon', 0 );
		if ( $site_icon > 0 ) {
			$add_id_usage( $site_icon, 'Site Icon (Favicon)' );
		}
		$custom_logo = (int) get_theme_mod( 'custom_logo', 0 );
		if ( $custom_logo > 0 ) {
			$add_id_usage( $custom_logo, 'Theme Custom Logo' );
		}

		// Scan options containing uploads/ references (theme_mods, widgets, branding options).
		$option_rows = $wpdb->get_results(
			"SELECT option_name, option_value FROM {$wpdb->options}
			 WHERE option_value LIKE '%/uploads/%'
			 OR option_name LIKE 'theme_mods_%'
			 OR option_name LIKE 'widget_%'"
		);
		foreach ( $option_rows as $opt ) {
			self::extract_upload_filenames_from_text( $opt->option_value, 'Option: ' . $opt->option_name, $add_file_usage );
		}

		// 4. Scan post_content across all non-trash, non-revision, non-attachment posts.
		$posts = $wpdb->get_results(
			"SELECT ID, post_type, post_content FROM {$wpdb->posts}
			 WHERE post_type NOT IN ('attachment', 'revision')
			 AND post_status NOT IN ('trash', 'auto-draft')
			 AND post_content != ''"
		);
		foreach ( $posts as $p ) {
			$label = sprintf( '%s #%d', ucfirst( $p->post_type ), (int) $p->ID );

			// Gutenberg block class: wp-image-123.
			if ( preg_match_all( '/\bwp-image-(\d+)\b/', $p->post_content, $m_class ) ) {
				foreach ( $m_class[1] as $aid ) {
					$add_id_usage( $aid, 'Konten ' . $label );
				}
			}

			// Gutenberg block JSON: "id":123 (inside wp:image / wp:cover / wp:media-text).
			if ( preg_match_all( '/<!--\s+wp:(?:image|cover|media-text|gallery)\b[^>]*?"id":(\d+)/', $p->post_content, $m_block ) ) {
				foreach ( $m_block[1] as $aid ) {
					$add_id_usage( $aid, 'Block ' . $label );
				}
			}

			// Classic [gallery ids="1,2,3"].
			if ( preg_match_all( '/\[gallery[^\]]*ids=["\']([0-9,\s]+)["\']/', $p->post_content, $m_gal ) ) {
				foreach ( $m_gal[1] as $id_list ) {
					foreach ( explode( ',', $id_list ) as $aid ) {
						$add_id_usage( trim( $aid ), 'Gallery Shortcode ' . $label );
					}
				}
			}

			// Direct URL /uploads/... references.
			self::extract_upload_filenames_from_text( $p->post_content, 'Konten ' . $label, $add_file_usage );
		}

		// 5. Scan postmeta, termmeta, usermeta for /uploads/ references.
		$meta_rows = $wpdb->get_results(
			"SELECT post_id, meta_key, meta_value FROM {$wpdb->postmeta}
			 WHERE meta_key NOT IN ('_wp_attachment_metadata', '_wp_attached_file')
			 AND meta_value LIKE '%/uploads/%'"
		);
		foreach ( $meta_rows as $mr ) {
			self::extract_upload_filenames_from_text(
				$mr->meta_value,
				sprintf( 'Post Meta (%s) #%d', $mr->meta_key, (int) $mr->post_id ),
				$add_file_usage
			);
		}

		$term_rows = $wpdb->get_results(
			"SELECT term_id, meta_key, meta_value FROM {$wpdb->termmeta} WHERE meta_value LIKE '%/uploads/%'"
		);
		foreach ( $term_rows as $tr ) {
			self::extract_upload_filenames_from_text(
				$tr->meta_value,
				sprintf( 'Term Meta (%s) #%d', $tr->meta_key, (int) $tr->term_id ),
				$add_file_usage
			);
		}

		$user_rows = $wpdb->get_results(
			"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_value LIKE '%/uploads/%'"
		);
		foreach ( $user_rows as $ur ) {
			self::extract_upload_filenames_from_text(
				$ur->meta_value,
				sprintf( 'User Meta (%s) #%d', $ur->meta_key, (int) $ur->user_id ),
				$add_file_usage
			);
		}

		$index = array(
			'used_ids'       => $used_ids,
			'used_filenames' => $used_filenames,
			'built_at'       => time(),
		);

		set_transient( self::get_index_transient_key(), $index, HOUR_IN_SECONDS );
		delete_transient( self::get_results_transient_key() );

		return array(
			'total_images'     => self::count_image_attachments(),
			'indexed_ids'      => count( $used_ids ),
			'indexed_files'    => count( $used_filenames ),
		);
	}

	/**
	 * Extract filenames from text containing /uploads/ paths.
	 *
	 * @param string   $text     Content or serialized value.
	 * @param string   $label    Usage label.
	 * @param callable $callback Callback receiving ($filename, $label).
	 */
	private static function extract_upload_filenames_from_text( $text, $label, $callback ) {
		if ( ! is_string( $text ) || '' === $text ) {
			return;
		}
		$normalized = str_replace( '\/', '/', $text );
		if ( false === strpos( $normalized, 'uploads/' ) ) {
			return;
		}
		if ( preg_match_all( '#uploads/[^\s"\'<>\\)]+\.(?:jpe?g|png|gif|webp|avif|svg)#i', $normalized, $matches ) ) {
			foreach ( $matches[0] as $path ) {
				$callback( $path, $label );
			}
		}
	}

	/**
	 * Scan a batch of image attachments against the built reference index.
	 *
	 * @param int $offset Query offset.
	 * @param int $limit  Batch size.
	 * @return array
	 */
	public static function scan_batch( $offset = 0, $limit = 25 ) {
		global $wpdb;

		$index = get_transient( self::get_index_transient_key() );
		if ( ! is_array( $index ) ) {
			return array( 'error' => __( 'Indeks belum dibangun. Silakan mulai ulang audit.', 'opinikoe-media-manager' ) );
		}

		$offset = max( 0, (int) $offset );
		$limit  = max( 1, min( 100, (int) $limit ) );

		$attachments = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT ID, post_title, post_date FROM {$wpdb->posts}
				 WHERE post_type = 'attachment'
				 AND post_status != 'trash'
				 AND post_mime_type LIKE 'image/%%'
				 ORDER BY ID DESC
				 LIMIT %d OFFSET %d",
				$limit,
				$offset
			)
		);

		$upload_dir = wp_upload_dir();
		$basedir    = trailingslashit( $upload_dir['basedir'] );
		$batch_items = array();

		foreach ( $attachments as $att ) {
			$att_id   = (int) $att->ID;
			$rel_file = get_post_meta( $att_id, '_wp_attached_file', true );
			$meta     = wp_get_attachment_metadata( $att_id );

			$usages = array();
			if ( isset( $index['used_ids'][ $att_id ] ) ) {
				$usages = array_merge( $usages, $index['used_ids'][ $att_id ] );
			}

			// Collect all filenames belonging to this attachment (original + thumbnails) & calculate disk size.
			$disk_bytes = 0;
			$candidates = array();

			if ( $rel_file ) {
				$candidates[] = strtolower( wp_basename( $rel_file ) );
				$abs_main     = $basedir . ltrim( $rel_file, '/\\' );
				if ( file_exists( $abs_main ) ) {
					$disk_bytes += (int) filesize( $abs_main );
				}

				$dir = trailingslashit( dirname( $abs_main ) );
				if ( is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
					foreach ( $meta['sizes'] as $size_data ) {
						if ( ! empty( $size_data['file'] ) ) {
							$candidates[] = strtolower( $size_data['file'] );
							$thumb_path   = $dir . $size_data['file'];
							if ( file_exists( $thumb_path ) ) {
								$disk_bytes += (int) filesize( $thumb_path );
							}
						}
					}
				}
				if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) {
					$candidates[] = strtolower( $meta['original_image'] );
					$orig_path    = $dir . $meta['original_image'];
					if ( file_exists( $orig_path ) ) {
						$disk_bytes += (int) filesize( $orig_path );
					}
				}
			}

			foreach ( array_unique( $candidates ) as $fname ) {
				if ( isset( $index['used_filenames'][ $fname ] ) ) {
					$usages = array_merge( $usages, $index['used_filenames'][ $fname ] );
				}
			}

			$usages   = array_values( array_unique( $usages ) );
			$is_used  = ! empty( $usages );
			$thumb    = wp_get_attachment_image_url( $att_id, 'thumbnail' );

			$batch_items[] = array(
				'id'         => $att_id,
				'title'      => $att->post_title ? $att->post_title : wp_basename( (string) $rel_file ),
				'file'       => $rel_file ? $rel_file : '(missing)',
				'thumb_url'  => $thumb ? $thumb : '',
				'edit_url'   => get_edit_post_link( $att_id, 'raw' ),
				'size_bytes' => $disk_bytes,
				'size_human' => size_format( $disk_bytes, 1 ),
				'date'       => $att->post_date,
				'used'       => $is_used,
				'usages'     => $usages,
			);
		}

		// Append to cached results transient for CSV / "Backup Unused" convenience.
		$existing = get_transient( self::get_results_transient_key() );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}
		foreach ( $batch_items as $item ) {
			$existing[ $item['id'] ] = $item;
		}
		set_transient( self::get_results_transient_key(), $existing, HOUR_IN_SECONDS );

		return array(
			'items'     => $batch_items,
			'processed' => count( $batch_items ),
		);
	}

	/**
	 * Get cached scan results for current user.
	 *
	 * @return array
	 */
	public static function get_cached_results() {
		$results = get_transient( self::get_results_transient_key() );
		return is_array( $results ) ? $results : array();
	}

	private static function get_index_transient_key() {
		return 'opinikoe_mm_scan_index_' . get_current_user_id();
	}

	private static function get_results_transient_key() {
		return 'opinikoe_mm_scan_results_' . get_current_user_id();
	}
}
