<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WP-CLI commands for Opinikoe Disaster Recovery.
 * Usage: wp odr <backup|list|verify|restore|prune>
 */
class ODR_CLI {
    /**
     * Create a new .wbr backup package.
     *
     * ## OPTIONS
     *
     * [--mode=<mode>]
     * : Backup scope: full, db, or files. Default: full.
     *
     * [--upload]
     * : Upload to Google Drive if connected.
     */
    public function backup($args, $assoc_args) {
        $mode   = $assoc_args['mode'] ?? 'full';
        $upload = !empty($assoc_args['upload']);

        WP_CLI::line("Creating {$mode} backup...");
        $res = ODR_Backup::create(['mode' => $mode]);
        if (is_wp_error($res)) {
            WP_CLI::error($res->get_error_message());
        }

        WP_CLI::success('Created: ' . basename($res) . ' (' . size_format(filesize($res)) . ')');

        if ($upload) {
            if (!ODR_Google_Drive::is_connected()) {
                WP_CLI::warning('Google Drive is not connected; skipping upload.');
                return;
            }
            $up = ODR_Google_Drive::upload_file($res);
            if (is_wp_error($up)) {
                WP_CLI::error($up->get_error_message());
            }
            WP_CLI::success('Uploaded to Google Drive.');
        }
    }

    /**
     * List local .wbr backups.
     */
    public function list($args, $assoc_args) {
        $files = ODR_Storage_Local::list_backups();
        if (empty($files)) {
            WP_CLI::line('No local backups found.');
            return;
        }

        $rows = array_map(static function ($f) {
            return [
                'name'     => $f['name'],
                'type'     => $f['is_snapshot'] ? 'snapshot' : 'backup',
                'size'     => size_format($f['size']),
                'sha256'   => $f['has_sha256'] ? 'yes' : 'no',
                'modified' => gmdate('Y-m-d H:i:s', $f['mtime']) . ' UTC',
            ];
        }, $files);

        WP_CLI\Utils\format_items('table', $rows, ['name', 'type', 'size', 'sha256', 'modified']);
    }

    /**
     * Verify a local .wbr backup archive and its SHA-256 sidecar.
     *
     * ## OPTIONS
     *
     * <file>
     * : Filename inside odr-backups/
     */
    public function verify($args) {
        $file = sanitize_file_name($args[0] ?? '');
        $path = odr_backup_dir() . $file;
        $res  = ODR_Restore::validate_archive_file($path);
        if (is_wp_error($res)) {
            WP_CLI::error($res->get_error_message());
        }
        WP_CLI::success("Valid .wbr ({$res['file_count']} entries, SHA-256: {$res['sha256']})");
    }

    /**
     * Restore a local .wbr backup with pre-restore snapshot and automatic rollback.
     *
     * ## OPTIONS
     *
     * <file>
     * : Filename inside odr-backups/
     *
     * [--migrate]
     * : Allow domain URL search-replace and table prefix remapping.
     */
    public function restore($args, $assoc_args) {
        $file = sanitize_file_name($args[0] ?? '');
        $path = odr_backup_dir() . $file;

        $res = ODR_Restore::perform_restore($path, 'cli:' . $file, [
            'allow_migration' => !empty($assoc_args['migrate']),
        ]);

        if (empty($res['ok'])) {
            $msg = $res['message'] ?? 'Restore failed.';
            if (!empty($res['rollback'])) {
                $msg .= ' (Automatic rollback succeeded)';
            }
            WP_CLI::error($msg);
        }

        WP_CLI::success('Restore completed. Snapshot: ' . ($res['snapshot'] ?? 'none'));
    }

    /**
     * Prune old local backups keeping the newest N.
     *
     * ## OPTIONS
     *
     * [--keep=<n>]
     * : Number of backups to keep. Default: 5.
     */
    public function prune($args, $assoc_args) {
        $keep    = max(1, (int) ($assoc_args['keep'] ?? 5));
        $deleted = ODR_Storage_Local::prune($keep);
        WP_CLI::success("Pruned {$deleted} old local backup(s).");
    }
}
