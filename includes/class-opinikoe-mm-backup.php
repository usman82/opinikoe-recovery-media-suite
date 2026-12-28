<?php
/**
 * Backup ZIP creator (with JSON manifest) and Auto-Reconnect Restore engine.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opinikoe_MM_Backup {

	/**
	 * Get protected backup directory path.
	 *
	 * @return string
	 */
	public static function get_backup_dir() {
		$dir = rtrim( odr_backup_dir(), '/\\' ) . DIRECTORY_SEPARATOR . 'media';

		if ( ! file_exists( $dir ) ) {
			wp_mkdir_p( $dir );
		}
		if ( class_exists( 'ODR_Storage_Local' ) ) {
			ODR_Storage_Local::harden_directory( $dir );
		}

		return $dir;
	}

	/**
	 * Create a ZIP archive containing selected attachments, thumbnails, and manifest.json.
	 *
	 * @param int[] $attachment_ids List of attachment IDs to back up.
	 * @return array|WP_Error
	 */
	public static function create_backup_zip( $attachment_ids ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip', __( 'Ekstensi PHP ZipArchive tidak tersedia.', 'opinikoe-media-manager' ) );
		}

		$attachment_ids = array_values( array_unique( array_filter( array_map( 'intval', (array) $attachment_ids ) ) ) );
		if ( empty( $attachment_ids ) ) {
			return new WP_Error( 'empty_ids', __( 'Tidak ada gambar yang dipilih untuk di-backup.', 'opinikoe-media-manager' ) );
		}

		$backup_dir = self::get_backup_dir();
		$host       = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$domain     = preg_replace( '/[^A-Za-z0-9._-]/', '-', sanitize_file_name( $host ?: 'wordpress-site' ) );
		$filename   = 'opinikoe-media-backup-' . $domain . '-' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false, false ) . '.zip';
		$zip_path   = trailingslashit( $backup_dir ) . $filename;

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return new WP_Error( 'zip_open_failed', __( 'Gagal membuat file ZIP backup.', 'opinikoe-media-manager' ) );
		}

		$upload_dir = wp_upload_dir();
		$basedir    = trailingslashit( $upload_dir['basedir'] );
		$manifest   = array(
			'format_version' => 1,
			'plugin_version' => OPINIKOE_MM_VERSION,
			'site_url'       => home_url(),
			'created_at'     => gmdate( 'c' ),
			'items'          => array(),
		);

		foreach ( $attachment_ids as $att_id ) {
			$post = get_post( $att_id );
			if ( ! $post || 'attachment' !== $post->post_type ) {
				continue;
			}

			$rel_file = get_post_meta( $att_id, '_wp_attached_file', true );
			$meta     = wp_get_attachment_metadata( $att_id );
			$alt_text = get_post_meta( $att_id, '_wp_attachment_alt', true );

			// Collect custom postmeta (excluding internal WP keys we handle explicitly).
			$all_meta    = get_post_meta( $att_id );
			$custom_meta = array();
			$skip_keys   = array( '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_alt', '_edit_lock', '_edit_last' );
			if ( is_array( $all_meta ) ) {
				foreach ( $all_meta as $mkey => $mvals ) {
					if ( in_array( $mkey, $skip_keys, true ) ) {
						continue;
					}
					$custom_meta[ $mkey ] = array_map( 'maybe_unserialize', $mvals );
				}
			}

			// Add physical files into ZIP under files/<relative_path>.
			$packaged_files = array();
			if ( $rel_file ) {
				$rel_file_norm = ltrim( str_replace( '\\', '/', $rel_file ), '/' );
				$abs_main      = $basedir . $rel_file_norm;
				if ( file_exists( $abs_main ) && is_readable( $abs_main ) ) {
					$zip->addFile( $abs_main, 'files/' . $rel_file_norm );
					$packaged_files[] = $rel_file_norm;
				}

				$rel_dir = trailingslashit( dirname( $rel_file_norm ) );
				if ( './' === $rel_dir ) {
					$rel_dir = '';
				}

				if ( is_array( $meta ) && ! empty( $meta['original_image'] ) ) {
					$orig_rel = $rel_dir . $meta['original_image'];
					$abs_orig = $basedir . $orig_rel;
					if ( file_exists( $abs_orig ) && is_readable( $abs_orig ) ) {
						$zip->addFile( $abs_orig, 'files/' . $orig_rel );
						$packaged_files[] = $orig_rel;
					}
				}

				if ( is_array( $meta ) && ! empty( $meta['sizes'] ) ) {
					foreach ( $meta['sizes'] as $size_info ) {
						if ( empty( $size_info['file'] ) ) {
							continue;
						}
						$thumb_rel = $rel_dir . $size_info['file'];
						$abs_thumb = $basedir . $thumb_rel;
						if ( file_exists( $abs_thumb ) && is_readable( $abs_thumb ) && ! in_array( $thumb_rel, $packaged_files, true ) ) {
							$zip->addFile( $abs_thumb, 'files/' . $thumb_rel );
							$packaged_files[] = $thumb_rel;
						}
					}
				}
			}

			// Collect relationships so restore can auto-reconnect to owning posts/options.
			$relations = self::collect_attachment_relations( $att_id, $rel_file );

			$manifest['items'][] = array(
				'original_id'         => $att_id,
				'post'                => array(
					'post_title'     => $post->post_title,
					'post_content'   => $post->post_content,
					'post_excerpt'   => $post->post_excerpt,
					'post_status'    => $post->post_status,
					'post_date'      => $post->post_date,
					'post_date_gmt'  => $post->post_date_gmt,
					'post_name'      => $post->post_name,
					'post_mime_type' => $post->post_mime_type,
					'post_author'    => (int) $post->post_author,
					'post_parent'    => (int) $post->post_parent,
				),
				'attached_file'       => $rel_file,
				'alt_text'            => $alt_text,
				'attachment_metadata' => $meta,
				'custom_meta'         => $custom_meta,
				'packaged_files'      => $packaged_files,
				'relations'           => $relations,
			);
		}

		$zip->addFromString( 'manifest.json', wp_json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) );
		$zip->close();

		if ( ! file_exists( $zip_path ) ) {
			return new WP_Error( 'zip_missing', __( 'File ZIP backup gagal dibuat.', 'opinikoe-media-manager' ) );
		}

		$download_url = add_query_arg(
			array(
				'action'   => 'opinikoe_mm_download_backup',
				'file'     => rawurlencode( $filename ),
				'_wpnonce' => wp_create_nonce( 'opinikoe_mm_download_' . $filename ),
			),
			admin_url( 'admin-ajax.php' )
		);

		return array(
			'filename'     => $filename,
			'count'        => count( $manifest['items'] ),
			'size_human'   => size_format( filesize( $zip_path ), 1 ),
			'download_url' => $download_url,
		);
	}

	/**
	 * Collect all post/option relations for an attachment ID.
	 *
	 * @param int    $att_id   Attachment ID.
	 * @param string $rel_file Relative path under uploads.
	 * @return array
	 */
	private static function collect_attachment_relations( $att_id, $rel_file ) {
		global $wpdb;

		$featured_posts = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_thumbnail_id' AND meta_value = %s",
				(string) $att_id
			)
		);

		$content_posts = array();
		$like_class    = '%' . $wpdb->esc_like( 'wp-image-' . $att_id ) . '%';
		$like_block    = '%' . $wpdb->esc_like( '"id":' . $att_id ) . '%';
		$like_file     = $rel_file ? '%' . $wpdb->esc_like( wp_basename( $rel_file ) ) . '%' : '';

		if ( $like_file ) {
			$content_posts = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_type NOT IN ('attachment', 'revision')
					 AND post_status != 'trash'
					 AND (post_content LIKE %s OR post_content LIKE %s OR post_content LIKE %s)",
					$like_class,
					$like_block,
					$like_file
				)
			);
		} else {
			$content_posts = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_type NOT IN ('attachment', 'revision')
					 AND post_status != 'trash'
					 AND (post_content LIKE %s OR post_content LIKE %s)",
					$like_class,
					$like_block
				)
			);
		}

		$options = array();
		if ( (int) get_option( 'site_icon', 0 ) === $att_id ) {
			$options[] = 'site_icon';
		}
		if ( (int) get_theme_mod( 'custom_logo', 0 ) === $att_id ) {
			$options[] = 'custom_logo';
		}

		return array(
			'featured_on_posts' => array_map( 'intval', $featured_posts ),
			'content_posts'     => array_map( 'intval', $content_posts ),
			'options'           => $options,
		);
	}

	/**
	 * Restore media attachments, files, metadata, and auto-reconnect relations from a backup ZIP.
	 *
	 * @param string $zip_path Temporary uploaded ZIP file path.
	 * @return array|WP_Error
	 */
	public static function restore_from_zip( $zip_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip', __( 'Ekstensi PHP ZipArchive tidak tersedia.', 'opinikoe-media-manager' ) );
		}

		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return new WP_Error( 'zip_invalid', __( 'File ZIP tidak valid atau rusak.', 'opinikoe-media-manager' ) );
		}

		$manifest_raw = $zip->getFromName( 'manifest.json' );
		if ( false === $manifest_raw ) {
			$zip->close();
			return new WP_Error( 'no_manifest', __( 'manifest.json tidak ditemukan di dalam file ZIP backup.', 'opinikoe-media-manager' ) );
		}

		$manifest = json_decode( $manifest_raw, true );
		if ( ! is_array( $manifest ) || empty( $manifest['items'] ) ) {
			$zip->close();
			return new WP_Error( 'invalid_manifest', __( 'Format manifest.json tidak valid atau kosong.', 'opinikoe-media-manager' ) );
		}

		$upload_dir = wp_upload_dir();
		$basedir    = trailingslashit( $upload_dir['basedir'] );

		$stats = array(
			'restored_count'        => 0,
			'files_written'         => 0,
			'id_preserved'          => 0,
			'id_remapped'           => 0,
			'relations_reconnected' => 0,
		);

		foreach ( $manifest['items'] as $item ) {
			$original_id = isset( $item['original_id'] ) ? (int) $item['original_id'] : 0;
			$post_data   = isset( $item['post'] ) && is_array( $item['post'] ) ? $item['post'] : array();
			$rel_file    = isset( $item['attached_file'] ) ? (string) $item['attached_file'] : '';

			// 1. Restore physical files from ZIP into exact uploads/ path (strict image allowlist + traversal guard).
			$allowed_exts = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif' );
			if ( ! empty( $item['packaged_files'] ) && is_array( $item['packaged_files'] ) ) {
				foreach ( $item['packaged_files'] as $pkg_rel ) {
					$pkg_rel = ltrim( str_replace( array( '\\', "\0" ), array( '/', '' ), (string) $pkg_rel ), '/' );
					if ( '' === $pkg_rel || false !== strpos( $pkg_rel, '..' ) || preg_match( '/^[a-zA-Z]:/', $pkg_rel ) ) {
						continue;
					}

					$ext = strtolower( pathinfo( $pkg_rel, PATHINFO_EXTENSION ) );
					if ( ! in_array( $ext, $allowed_exts, true ) ) {
						continue;
					}

					$contents = $zip->getFromName( 'files/' . $pkg_rel );
					if ( false === $contents || '' === $contents ) {
						continue;
					}

					// Verify binary content is actually a valid raster image before writing to disk.
					if ( function_exists( 'getimagesizefromstring' ) && 'avif' !== $ext && 'webp' !== $ext ) {
						$img_info = @getimagesizefromstring( $contents );
						if ( false === $img_info || empty( $img_info['mime'] ) || 0 !== strpos( $img_info['mime'], 'image/' ) ) {
							continue;
						}
					}

					$dest_path = $basedir . $pkg_rel;
					wp_mkdir_p( dirname( $dest_path ) );

					$real_base = realpath( $basedir );
					$real_dir  = realpath( dirname( $dest_path ) );
					if ( false === $real_base || false === $real_dir || 0 !== strpos( $real_dir, $real_base ) ) {
						continue;
					}

					if ( false !== file_put_contents( $dest_path, $contents ) ) {
						++$stats['files_written'];
					}
				}
			}

			// 2. Restore or insert Attachment Post (preserving original ID if available).
			$rel_file = ltrim( str_replace( array( '\\', "\0" ), array( '/', '' ), $rel_file ), '/' );
			if ( false !== strpos( $rel_file, '..' ) ) {
				$rel_file = '';
			}

			$mime_type = isset( $post_data['post_mime_type'] ) ? sanitize_mime_type( $post_data['post_mime_type'] ) : 'image/jpeg';
			if ( 0 !== strpos( $mime_type, 'image/' ) ) {
				$mime_type = 'image/jpeg';
			}

			$existing = $original_id > 0 ? get_post( $original_id ) : null;
			$new_id   = 0;

			if ( $existing && 'attachment' === $existing->post_type ) {
				$new_id = $original_id;
				++$stats['id_preserved'];
			} else {
				$insert_args = array(
					'post_title'     => isset( $post_data['post_title'] ) ? sanitize_text_field( $post_data['post_title'] ) : wp_basename( $rel_file ),
					'post_content'   => isset( $post_data['post_content'] ) ? wp_kses_post( $post_data['post_content'] ) : '',
					'post_excerpt'   => isset( $post_data['post_excerpt'] ) ? sanitize_textarea_field( $post_data['post_excerpt'] ) : '',
					'post_status'    => 'inherit',
					'post_type'      => 'attachment',
					'post_date'      => isset( $post_data['post_date'] ) ? sanitize_text_field( $post_data['post_date'] ) : current_time( 'mysql' ),
					'post_date_gmt'  => isset( $post_data['post_date_gmt'] ) ? sanitize_text_field( $post_data['post_date_gmt'] ) : current_time( 'mysql', 1 ),
					'post_name'      => isset( $post_data['post_name'] ) ? sanitize_title( $post_data['post_name'] ) : '',
					'post_mime_type' => $mime_type,
					'post_author'    => isset( $post_data['post_author'] ) && get_userdata( (int) $post_data['post_author'] ) ? (int) $post_data['post_author'] : get_current_user_id(),
					'post_parent'    => ( ! empty( $post_data['post_parent'] ) && get_post( (int) $post_data['post_parent'] ) ) ? (int) $post_data['post_parent'] : 0,
				);

				// Attempt to keep the exact original ID if no post currently occupies it.
				if ( $original_id > 0 && ! $existing ) {
					$insert_args['import_id'] = $original_id;
				}

				$inserted = wp_insert_post( $insert_args, true );
				if ( is_wp_error( $inserted ) ) {
					continue;
				}
				$new_id = (int) $inserted;

				if ( $new_id === $original_id ) {
					++$stats['id_preserved'];
				} else {
					++$stats['id_remapped'];
				}
			}

			// 3. Restore Attachment Metadata, Alt Text, and safe Custom Meta.
			if ( $rel_file ) {
				update_post_meta( $new_id, '_wp_attached_file', $rel_file );
			}
			if ( isset( $item['alt_text'] ) && '' !== $item['alt_text'] ) {
				update_post_meta( $new_id, '_wp_attachment_alt', sanitize_text_field( $item['alt_text'] ) );
			}
			if ( ! empty( $item['attachment_metadata'] ) && is_array( $item['attachment_metadata'] ) ) {
				wp_update_attachment_metadata( $new_id, $item['attachment_metadata'] );
			}
			if ( ! empty( $item['custom_meta'] ) && is_array( $item['custom_meta'] ) ) {
				foreach ( $item['custom_meta'] as $mkey => $mvals ) {
					$mkey = sanitize_key( (string) $mkey );
					if ( '' === $mkey || is_protected_meta( $mkey, 'post' ) ) {
						continue;
					}
					delete_post_meta( $new_id, $mkey );
					foreach ( (array) $mvals as $mv ) {
						add_post_meta( $new_id, $mkey, is_string( $mv ) ? sanitize_text_field( $mv ) : $mv );
					}
				}
			}

			// 4. Auto-Reconnect to owning posts & options.
			$relations = isset( $item['relations'] ) && is_array( $item['relations'] ) ? $item['relations'] : array();

			// 4a. Featured Image links.
			if ( ! empty( $relations['featured_on_posts'] ) ) {
				foreach ( $relations['featured_on_posts'] as $pid ) {
					$pid = (int) $pid;
					if ( $pid > 0 && get_post( $pid ) ) {
						update_post_meta( $pid, '_thumbnail_id', $new_id );
						++$stats['relations_reconnected'];
					}
				}
			}

			// 4b. Content Gutenberg IDs if attachment ID changed.
			if ( $new_id !== $original_id && $original_id > 0 && ! empty( $relations['content_posts'] ) ) {
				foreach ( $relations['content_posts'] as $pid ) {
					$target_post = get_post( (int) $pid );
					if ( ! $target_post ) {
						continue;
					}
					$qid             = preg_quote( (string) $original_id, '/' );
					$updated_content = preg_replace(
						array(
							'/\bwp-image-' . $qid . '\b/',
							'/"id":' . $qid . '(?![0-9])/',
						),
						array(
							'wp-image-' . $new_id,
							'"id":' . $new_id,
						),
						$target_post->post_content
					);
					if ( $updated_content !== $target_post->post_content ) {
						wp_update_post(
							array(
								'ID'           => $target_post->ID,
								'post_content' => $updated_content,
							)
						);
						++$stats['relations_reconnected'];
					}
				}
			}

			// 4c. Site Icon / Custom Logo.
			if ( ! empty( $relations['options'] ) ) {
				foreach ( $relations['options'] as $opt_name ) {
					if ( 'site_icon' === $opt_name ) {
						update_option( 'site_icon', $new_id );
						++$stats['relations_reconnected'];
					} elseif ( 'custom_logo' === $opt_name ) {
						set_theme_mod( 'custom_logo', $new_id );
						++$stats['relations_reconnected'];
					}
				}
			}

			++$stats['restored_count'];
		}

		$zip->close();

		return $stats;
	}
}
