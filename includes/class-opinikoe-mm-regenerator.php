<?php
/**
 * Thumbnail regenerator & unregistered-size cleaner.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opinikoe_MM_Regenerator {

	/**
	 * Get all currently registered image sizes with dimensions & crop mode.
	 *
	 * @return array
	 */
	public static function get_registered_sizes() {
		if ( function_exists( 'wp_get_registered_image_subsizes' ) ) {
			return wp_get_registered_image_subsizes();
		}

		global $_wp_additional_image_sizes;
		$sizes = array();
		foreach ( get_intermediate_image_sizes() as $name ) {
			if ( in_array( $name, array( 'thumbnail', 'medium', 'medium_large', 'large' ), true ) ) {
				$sizes[ $name ] = array(
					'width'  => (int) get_option( $name . '_size_w' ),
					'height' => (int) get_option( $name . '_size_h' ),
					'crop'   => (bool) get_option( $name . '_crop' ),
				);
			} elseif ( isset( $_wp_additional_image_sizes[ $name ] ) ) {
				$sizes[ $name ] = array(
					'width'  => (int) $_wp_additional_image_sizes[ $name ]['width'],
					'height' => (int) $_wp_additional_image_sizes[ $name ]['height'],
					'crop'   => (bool) $_wp_additional_image_sizes[ $name ]['crop'],
				);
			}
		}

		return $sizes;
	}

	/**
	 * Count image attachments for a given regeneration scope.
	 *
	 * @param string $scope 'all' or 'featured'.
	 * @return int
	 */
	public static function count_targets( $scope = 'all' ) {
		global $wpdb;

		if ( 'featured' === $scope ) {
			return (int) $wpdb->get_var(
				"SELECT COUNT(DISTINCT p.ID)
				 FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->postmeta} pm ON p.ID = CAST(pm.meta_value AS UNSIGNED)
				 WHERE pm.meta_key = '_thumbnail_id'
				 AND pm.meta_value != ''
				 AND p.post_type = 'attachment'
				 AND p.post_status != 'trash'
				 AND p.post_mime_type LIKE 'image/%'"
			);
		}

		return Opinikoe_MM_Scanner::count_image_attachments();
	}

	/**
	 * Fetch a batch of attachment IDs for regeneration.
	 *
	 * @param string $scope  'all' or 'featured'.
	 * @param int    $offset Offset.
	 * @param int    $limit  Batch limit.
	 * @return int[]
	 */
	public static function get_target_ids( $scope = 'all', $offset = 0, $limit = 10 ) {
		global $wpdb;

		$offset = max( 0, (int) $offset );
		$limit  = max( 1, min( 50, (int) $limit ) );

		if ( 'featured' === $scope ) {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON p.ID = CAST(pm.meta_value AS UNSIGNED)
					 WHERE pm.meta_key = '_thumbnail_id'
					 AND pm.meta_value != ''
					 AND p.post_type = 'attachment'
					 AND p.post_status != 'trash'
					 AND p.post_mime_type LIKE 'image/%%'
					 ORDER BY p.ID DESC
					 LIMIT %d OFFSET %d",
					$limit,
					$offset
				)
			);
		} else {
			$ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT ID FROM {$wpdb->posts}
					 WHERE post_type = 'attachment'
					 AND post_status != 'trash'
					 AND post_mime_type LIKE 'image/%%'
					 ORDER BY ID DESC
					 LIMIT %d OFFSET %d",
					$limit,
					$offset
				)
			);
		}

		return array_map( 'intval', $ids );
	}

	/**
	 * Regenerate thumbnails for a single image attachment.
	 *
	 * @param int  $attachment_id       Attachment ID.
	 * @param bool $skip_existing       Skip sizes that already exist with matching dimensions.
	 * @param bool $delete_unregistered Delete thumbnail files for sizes no longer registered.
	 * @return array
	 */
	public static function regenerate_single( $attachment_id, $skip_existing = true, $delete_unregistered = false ) {
		$attachment_id = (int) $attachment_id;
		$post          = get_post( $attachment_id );

		if ( ! $post || 'attachment' !== $post->post_type || ! wp_attachment_is_image( $attachment_id ) ) {
			return array(
				'id'     => $attachment_id,
				'status' => 'error',
				'error'  => __( 'Bukan attachment gambar yang valid.', 'opinikoe-media-manager' ),
			);
		}

		$fullsize_path = function_exists( 'wp_get_original_image_path' )
			? wp_get_original_image_path( $attachment_id )
			: get_attached_file( $attachment_id );

		if ( ! $fullsize_path || ! file_exists( $fullsize_path ) ) {
			$fullsize_path = get_attached_file( $attachment_id );
		}

		if ( ! $fullsize_path || ! file_exists( $fullsize_path ) ) {
			return array(
				'id'     => $attachment_id,
				'title'  => $post->post_title,
				'status' => 'error',
				'error'  => __( 'File gambar asli tidak ditemukan di server.', 'opinikoe-media-manager' ),
			);
		}

		require_once ABSPATH . 'wp-admin/includes/image.php';

		$registered_sizes = self::get_registered_sizes();
		$old_meta         = wp_get_attachment_metadata( $attachment_id );
		$old_sizes        = ( is_array( $old_meta ) && ! empty( $old_meta['sizes'] ) ) ? $old_meta['sizes'] : array();
		$dir              = trailingslashit( dirname( $fullsize_path ) );

		$sizes_to_make = $registered_sizes;
		$skipped_sizes = array();

		if ( $skip_existing && ! empty( $old_sizes ) ) {
			$orig_dims = @getimagesize( $fullsize_path );
			$orig_w    = $orig_dims ? (int) $orig_dims[0] : 0;
			$orig_h    = $orig_dims ? (int) $orig_dims[1] : 0;

			foreach ( $registered_sizes as $size_name => $size_spec ) {
				if ( empty( $old_sizes[ $size_name ]['file'] ) ) {
					continue;
				}
				$existing_file = $dir . $old_sizes[ $size_name ]['file'];
				if ( ! file_exists( $existing_file ) ) {
					continue;
				}

				$expected = image_resize_dimensions(
					$orig_w,
					$orig_h,
					(int) $size_spec['width'],
					(int) $size_spec['height'],
					isset( $size_spec['crop'] ) ? $size_spec['crop'] : false
				);

				// If image is smaller than target size, no resize is needed.
				if ( false === $expected ) {
					$skipped_sizes[] = $size_name;
					unset( $sizes_to_make[ $size_name ] );
					continue;
				}

				$exp_w = (int) $expected[4];
				$exp_h = (int) $expected[5];
				$cur_w = isset( $old_sizes[ $size_name ]['width'] ) ? (int) $old_sizes[ $size_name ]['width'] : 0;
				$cur_h = isset( $old_sizes[ $size_name ]['height'] ) ? (int) $old_sizes[ $size_name ]['height'] : 0;

				if ( $cur_w === $exp_w && $cur_h === $exp_h ) {
					$skipped_sizes[] = $size_name;
					unset( $sizes_to_make[ $size_name ] );
				}
			}
		}

		$generated_count = 0;
		$new_meta        = is_array( $old_meta ) ? $old_meta : array();

		if ( ! empty( $sizes_to_make ) ) {
			if ( ! $skip_existing || empty( $new_meta ) || empty( $new_meta['file'] ) ) {
				$generated_meta = wp_generate_attachment_metadata( $attachment_id, $fullsize_path );
				if ( is_array( $generated_meta ) ) {
					$new_meta        = $generated_meta;
					$generated_count = isset( $new_meta['sizes'] ) ? count( $new_meta['sizes'] ) : 0;
				}
			} else {
				$editor = wp_get_image_editor( $fullsize_path );
				if ( is_wp_error( $editor ) ) {
					return array(
						'id'     => $attachment_id,
						'title'  => $post->post_title,
						'status' => 'error',
						'error'  => $editor->get_error_message(),
					);
				}

				$resized = $editor->multi_resize( $sizes_to_make );
				if ( is_array( $resized ) ) {
					if ( empty( $new_meta['sizes'] ) || ! is_array( $new_meta['sizes'] ) ) {
						$new_meta['sizes'] = array();
					}
					foreach ( $resized as $sname => $sdata ) {
						$new_meta['sizes'][ $sname ] = $sdata;
						++$generated_count;
					}
				}
			}
		}

		// Optionally delete thumbnail files for unregistered sizes.
		$deleted_files = 0;
		if ( $delete_unregistered && ! empty( $new_meta['sizes'] ) && is_array( $new_meta['sizes'] ) ) {
			$upload_dir    = wp_upload_dir();
			$real_base     = realpath( $upload_dir['basedir'] );
			$attached_main = get_attached_file( $attachment_id );
			$active_files  = array_filter(
				array(
					wp_basename( $fullsize_path ),
					$attached_main ? wp_basename( $attached_main ) : '',
				)
			);

			foreach ( $new_meta['sizes'] as $sname => $sdata ) {
				if ( isset( $registered_sizes[ $sname ] ) && ! empty( $sdata['file'] ) ) {
					$active_files[] = $sdata['file'];
				}
			}

			foreach ( $new_meta['sizes'] as $sname => $sdata ) {
				if ( isset( $registered_sizes[ $sname ] ) ) {
					continue;
				}
				if ( ! empty( $sdata['file'] ) && ! in_array( $sdata['file'], $active_files, true ) ) {
					$target_path = $dir . $sdata['file'];
					$real_target = realpath( $target_path );
					if ( $real_base && $real_target && 0 === strpos( $real_target, $real_base ) && file_exists( $real_target ) ) {
						wp_delete_file( $real_target );
						++$deleted_files;
					}
				}
				unset( $new_meta['sizes'][ $sname ] );
			}
		}

		if ( $generated_count > 0 || $deleted_files > 0 ) {
			wp_update_attachment_metadata( $attachment_id, $new_meta );
		}

		return array(
			'id'              => $attachment_id,
			'title'           => $post->post_title ? $post->post_title : wp_basename( $fullsize_path ),
			'status'          => ( 0 === $generated_count && 0 === $deleted_files ) ? 'skipped' : 'regenerated',
			'generated_count' => $generated_count,
			'skipped_count'   => count( $skipped_sizes ),
			'deleted_files'   => $deleted_files,
		);
	}
}
