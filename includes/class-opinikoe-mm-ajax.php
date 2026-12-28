<?php
/**
 * AJAX & Download handlers for Opinikoe Media Auditor & Backup.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Opinikoe_MM_Ajax {

	/**
	 * Register AJAX hooks.
	 */
	public static function init() {
		add_action( 'wp_ajax_opinikoe_mm_build_index', array( __CLASS__, 'handle_build_index' ) );
		add_action( 'wp_ajax_opinikoe_mm_scan_batch', array( __CLASS__, 'handle_scan_batch' ) );
		add_action( 'wp_ajax_opinikoe_mm_delete_single', array( __CLASS__, 'handle_delete_single' ) );
		add_action( 'wp_ajax_opinikoe_mm_create_backup', array( __CLASS__, 'handle_create_backup' ) );
		add_action( 'wp_ajax_opinikoe_mm_download_backup', array( __CLASS__, 'handle_download_backup' ) );
		add_action( 'wp_ajax_opinikoe_mm_restore_backup', array( __CLASS__, 'handle_restore_backup' ) );
		add_action( 'wp_ajax_opinikoe_mm_regen_batch', array( __CLASS__, 'handle_regen_batch' ) );
	}

	/**
	 * Verify nonce and manage_options capability.
	 */
	private static function authorize() {
		check_ajax_referer( 'opinikoe_mm_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Izin ditolak.', 'opinikoe-media-manager' ) ), 403 );
		}
	}

	public static function handle_build_index() {
		self::authorize();
		$data = Opinikoe_MM_Scanner::build_reference_index();
		wp_send_json_success( $data );
	}

	public static function handle_scan_batch() {
		self::authorize();
		$offset = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;
		$limit  = isset( $_POST['limit'] ) ? (int) $_POST['limit'] : 25;

		$result = Opinikoe_MM_Scanner::scan_batch( $offset, $limit );
		if ( isset( $result['error'] ) ) {
			wp_send_json_error( array( 'message' => $result['error'] ) );
		}
		wp_send_json_success( $result );
	}

	public static function handle_delete_single() {
		self::authorize();
		$att_id = isset( $_POST['attachment_id'] ) ? (int) $_POST['attachment_id'] : 0;
		if ( $att_id <= 0 || 'attachment' !== get_post_type( $att_id ) || ! current_user_can( 'delete_post', $att_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Attachment tidak valid atau izin ditolak.', 'opinikoe-media-manager' ) ) );
		}

		$deleted = wp_delete_attachment( $att_id, true );
		if ( ! $deleted ) {
			wp_send_json_error( array( 'message' => __( 'Gagal menghapus attachment.', 'opinikoe-media-manager' ) ) );
		}

		wp_send_json_success( array( 'deleted_id' => $att_id ) );
	}

	public static function handle_create_backup() {
		self::authorize();

		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'selected';
		$ids   = array();

		if ( 'selected' === $scope && ! empty( $_POST['ids'] ) && is_array( $_POST['ids'] ) ) {
			$ids = array_map( 'intval', wp_unslash( $_POST['ids'] ) );
		} elseif ( 'unused' === $scope ) {
			$cached = Opinikoe_MM_Scanner::get_cached_results();
			foreach ( $cached as $item ) {
				if ( empty( $item['used'] ) ) {
					$ids[] = (int) $item['id'];
				}
			}
			if ( empty( $ids ) ) {
				wp_send_json_error( array( 'message' => __( 'Belum ada hasil audit Unused. Silakan jalankan Audit Media terlebih dahulu.', 'opinikoe-media-manager' ) ) );
			}
		} elseif ( 'all' === $scope ) {
			global $wpdb;
			$ids = $wpdb->get_col(
				"SELECT ID FROM {$wpdb->posts}
				 WHERE post_type = 'attachment'
				 AND post_status != 'trash'
				 AND post_mime_type LIKE 'image/%'"
			);
		}

		$result = Opinikoe_MM_Backup::create_backup_zip( $ids );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	public static function handle_download_backup() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Izin ditolak.', 'opinikoe-media-manager' ) );
		}

		$filename = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		check_admin_referer( 'opinikoe_mm_download_' . $filename );

		if ( ! preg_match( '/^opinikoe-media-backup-(?:[A-Za-z0-9._-]+-)?\d{8}-\d{6}-[A-Za-z0-9]+\.zip$/', $filename ) ) {
			wp_die( esc_html__( 'Nama file backup tidak valid.', 'opinikoe-media-manager' ) );
		}

		$backup_dir = Opinikoe_MM_Backup::get_backup_dir();
		$zip_path   = trailingslashit( $backup_dir ) . $filename;
		$real_dir   = realpath( $backup_dir );
		$real_file  = realpath( $zip_path );

		if ( ! $real_dir || ! $real_file || 0 !== strpos( $real_file, $real_dir ) || ! file_exists( $real_file ) ) {
			wp_die( esc_html__( 'File backup tidak ditemukan.', 'opinikoe-media-manager' ) );
		}

		if ( ob_get_level() ) {
			ob_end_clean();
		}

		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Content-Length: ' . filesize( $real_file ) );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Pragma: no-cache' );
		readfile( $real_file );
		exit;
	}

	public static function handle_restore_backup() {
		self::authorize();

		if ( empty( $_FILES['backup_zip']['tmp_name'] ) || ! is_uploaded_file( $_FILES['backup_zip']['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'File ZIP belum dipilih atau upload tidak valid.', 'opinikoe-media-manager' ) ) );
		}

		$file = $_FILES['backup_zip'];
		if ( ! empty( $file['error'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Upload gagal.', 'opinikoe-media-manager' ) ) );
		}

		$safe_name = sanitize_file_name( wp_unslash( $file['name'] ) );
		$checked   = wp_check_filetype( $safe_name, array( 'zip' => 'application/zip' ) );
		if ( 'zip' !== $checked['ext'] ) {
			wp_send_json_error( array( 'message' => __( 'Format file harus .zip.', 'opinikoe-media-manager' ) ) );
		}

		$result = Opinikoe_MM_Backup::restore_from_zip( $file['tmp_name'] );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	public static function handle_regen_batch() {
		self::authorize();

		$scope               = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'all';
		$offset              = isset( $_POST['offset'] ) ? (int) $_POST['offset'] : 0;
		$limit               = isset( $_POST['limit'] ) ? max( 1, min( 20, (int) $_POST['limit'] ) ) : 5;
		$skip_existing       = ! isset( $_POST['skip_existing'] ) || '1' === (string) wp_unslash( $_POST['skip_existing'] );
		$delete_unregistered = isset( $_POST['delete_unregistered'] ) && '1' === (string) wp_unslash( $_POST['delete_unregistered'] );

		if ( ! in_array( $scope, array( 'all', 'featured', 'selected' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Scope regenerasi tidak valid.', 'opinikoe-media-manager' ) ) );
		}

		if ( 'selected' === $scope ) {
			$ids = ( ! empty( $_POST['ids'] ) && is_array( $_POST['ids'] ) )
				? array_slice( array_map( 'intval', wp_unslash( $_POST['ids'] ) ), 0, 20 )
				: array();
		} else {
			$ids = Opinikoe_MM_Regenerator::get_target_ids( $scope, $offset, $limit );
		}

		$results = array();
		foreach ( $ids as $att_id ) {
			$results[] = Opinikoe_MM_Regenerator::regenerate_single( $att_id, $skip_existing, $delete_unregistered );
		}

		wp_send_json_success(
			array(
				'items'     => $results,
				'processed' => count( $results ),
			)
		);
	}
}
