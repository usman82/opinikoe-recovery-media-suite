<?php
/**
 * Plugin Name:       Opinikoe Recovery & Media Suite
 * Plugin URI:        https://www.opinikoe.id/
 * Description:       Unified WordPress Disaster Recovery (.wbr full/DB/files backup, Google Drive sync, scheduled retention, protected restore & migration) and Media Auditor & Backup (unused media audit, thumbnail regeneration, partial media ZIP backup & relation-aware restore).
 * Version:           1.0.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Opinikoe.id
 * Author URI:        https://www.opinikoe.id/
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       opinikoe-recovery-media-suite
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'ORMS_VERSION', '1.0.0' );
define( 'ORMS_FILE', __FILE__ );
define( 'ORMS_DIR', plugin_dir_path( __FILE__ ) );
define( 'ORMS_URL', plugin_dir_url( __FILE__ ) );
define( 'ORMS_BASENAME', plugin_basename( __FILE__ ) );

// Backward-compatible constants for internal modules.
if ( ! defined( 'ODR_VERSION' ) ) {
	define( 'ODR_VERSION', ORMS_VERSION );
}
if ( ! defined( 'ODR_FILE' ) ) {
	define( 'ODR_FILE', ORMS_FILE );
}
if ( ! defined( 'ODR_DIR' ) ) {
	define( 'ODR_DIR', ORMS_DIR );
}
if ( ! defined( 'ODR_URL' ) ) {
	define( 'ODR_URL', ORMS_URL );
}
if ( ! defined( 'ODR_BASENAME' ) ) {
	define( 'ODR_BASENAME', ORMS_BASENAME );
}

if ( ! defined( 'OPINIKOE_MM_VERSION' ) ) {
	define( 'OPINIKOE_MM_VERSION', ORMS_VERSION );
}
if ( ! defined( 'OPINIKOE_MM_URL' ) ) {
	define( 'OPINIKOE_MM_URL', ORMS_URL );
}
if ( ! defined( 'OPINIKOE_MM_PATH' ) ) {
	define( 'OPINIKOE_MM_PATH', ORMS_DIR );
}

// Disaster Recovery modules.
require_once ORMS_DIR . 'includes/class-odr-crypto.php';
require_once ORMS_DIR . 'includes/class-odr-logger.php';
require_once ORMS_DIR . 'includes/class-odr-storage-local.php';
require_once ORMS_DIR . 'includes/class-odr-backup.php';
require_once ORMS_DIR . 'includes/class-odr-restore.php';
require_once ORMS_DIR . 'includes/class-odr-google-drive.php';
require_once ORMS_DIR . 'includes/class-odr-scheduler.php';
require_once ORMS_DIR . 'includes/class-odr-admin.php';

// Media Auditor, Regenerator & Partial Backup modules.
require_once ORMS_DIR . 'includes/class-opinikoe-mm-scanner.php';
require_once ORMS_DIR . 'includes/class-opinikoe-mm-regenerator.php';
require_once ORMS_DIR . 'includes/class-opinikoe-mm-backup.php';
require_once ORMS_DIR . 'includes/class-opinikoe-mm-ajax.php';
require_once ORMS_DIR . 'includes/class-opinikoe-mm-view.php';

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once ORMS_DIR . 'includes/class-odr-cli.php';
}

register_activation_hook( __FILE__, array( 'ODR_Admin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'ODR_Scheduler', 'deactivate' ) );

add_action(
	'plugins_loaded',
	static function () {
		new ODR_Admin();
		new ODR_Backup();
		new ODR_Restore();
		new ODR_Google_Drive();
		new ODR_Scheduler();

		Opinikoe_MM_Ajax::init();

		if ( defined( 'WP_CLI' ) && WP_CLI && class_exists( 'ODR_CLI' ) ) {
			WP_CLI::add_command( 'odr', 'ODR_CLI' );
		}
	}
);

if ( ! function_exists( 'odr_backup_dir' ) ) {
	/**
	 * Return the local backup repository directory with trailing slash.
	 * Prefers a directory outside ABSPATH (webroot) when writable,
	 * falling back to an unguessable random-suffixed directory in uploads/.
	 *
	 * @return string
	 */
	function odr_backup_dir() {
		if ( defined( 'ODR_BACKUP_DIR' ) && ODR_BACKUP_DIR ) {
			return trailingslashit( ODR_BACKUP_DIR );
		}

		$host   = wp_parse_url( home_url( '/' ), PHP_URL_HOST );
		$domain = preg_replace( '/[^A-Za-z0-9._-]/', '-', sanitize_file_name( $host ?: 'wordpress-site' ) );
		$abs    = rtrim( ABSPATH, '/\\' );
		$parent = dirname( $abs );

		if ( $parent && $parent !== $abs && '/' !== $parent && '\\' !== $parent ) {
			$outside = trailingslashit( $parent ) . 'opinikoe-backups/' . $domain . '/';
			if ( ( @is_dir( $outside ) && wp_is_writable( $outside ) ) || ( @is_writable( $parent ) && @wp_mkdir_p( $outside ) ) ) {
				return $outside;
			}
		}

		$secret = get_option( 'odr_backup_dir_secret', '' );
		if ( ! is_string( $secret ) || ! preg_match( '/^[A-Za-z0-9]{12}$/', $secret ) ) {
			$secret = wp_generate_password( 12, false, false );
			update_option( 'odr_backup_dir_secret', $secret, false );
		}

		$uploads = wp_upload_dir();
		$base    = isset( $uploads['basedir'] ) ? $uploads['basedir'] : ( WP_CONTENT_DIR . '/uploads' );
		return trailingslashit( $base ) . 'odr-backups-' . $secret . '/';
	}
}
