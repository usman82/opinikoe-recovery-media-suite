<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Local backup repository manager with directory hardening,
 * sidecar checksum management, upload validation, and retention pruning.
 */
class ODR_Storage_Local {
    /**
     * Ensure the backup repository and staging directories exist and are hardened.
     *
     * @return string|WP_Error Directory path or WP_Error on failure.
     */
    public static function ensure_dir() {
        $dir = odr_backup_dir();
        if (!is_dir($dir) && !wp_mkdir_p($dir)) {
            return new WP_Error('dir', 'Cannot create backup directory: ' . $dir);
        }
        if (!self::dir_is_writable($dir)) {
            return new WP_Error('dir_not_writable', 'Backup directory is not writable: ' . $dir);
        }

        self::harden_directory($dir);

        $staging = $dir . '.staging/';
        if (!is_dir($staging) && wp_mkdir_p($staging)) {
            self::harden_directory($staging);
        }

        return $dir;
    }

    /**
     * Reliable cross-platform directory writability check (handles Windows NTFS quirks).
     *
     * @param string $dir
     * @return bool
     */
    private static function dir_is_writable($dir) {
        $clean = rtrim($dir, '/\\');
        if (function_exists('wp_is_writable')) {
            return wp_is_writable($clean);
        }
        if (@is_writable($clean)) {
            return true;
        }
        $probe = trailingslashit($clean) . '.odr-write-test-' . uniqid('', true);
        $fh    = @fopen($probe, 'wb');
        if ($fh) {
            fclose($fh);
            @unlink($probe);
            return true;
        }
        return false;
    }

    /**
     * Write web server access-denial files into a directory.
     *
     * @param string $dir
     */
    public static function harden_directory($dir) {
        $dir = trailingslashit($dir);

        $htaccess = $dir . '.htaccess';
        if (!file_exists($htaccess)) {
            $rules = "Options -Indexes\n<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n<FilesMatch \".*\">\n    <IfModule mod_authz_core.c>\n        Require all denied\n    </IfModule>\n    <IfModule !mod_authz_core.c>\n        Order deny,allow\n        Deny from all\n    </IfModule>\n</FilesMatch>\n";
            @file_put_contents($htaccess, $rules);
        }

        $web_config = $dir . 'web.config';
        if (!file_exists($web_config)) {
            $iis = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <authorization>\n      <deny users=\"*\" />\n    </authorization>\n  </system.webServer>\n</configuration>\n";
            @file_put_contents($web_config, $iis);
        }

        $index = $dir . 'index.php';
        if (!file_exists($index)) {
            @file_put_contents($index, "<?php\n// Silence is golden.\n");
        }
    }

    /**
     * List all local .wbr backup packages sorted newest first.
     *
     * @return array
     */
    public static function list_backups() {
        $dir = odr_backup_dir();
        if (!is_dir($dir)) {
            return [];
        }

        $out = [];
        foreach (glob($dir . '*.wbr') ?: [] as $file) {
            if (!is_file($file)) {
                continue;
            }
            $name = basename($file);
            $out[] = [
                'name'          => $name,
                'path'          => $file,
                'size'          => (int) filesize($file),
                'mtime'         => (int) filemtime($file),
                'has_sha256'    => is_file($file . '.sha256'),
                'is_snapshot'   => strpos($name, 'odr-snapshot-') === 0,
            ];
        }

        usort($out, static function ($a, $b) {
            return $b['mtime'] <=> $a['mtime'];
        });

        return $out;
    }

    /**
     * Delete a local backup archive and its .sha256 sidecar.
     *
     * @param string $filename
     * @return bool
     */
    public static function delete_backup($filename) {
        $filename = sanitize_file_name($filename);
        if ($filename === '' || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'wbr') {
            return false;
        }

        $path = odr_backup_dir() . $filename;
        $deleted = false;
        if (is_file($path)) {
            $deleted = @unlink($path);
        }

        $sidecar = $path . '.sha256';
        if (is_file($sidecar)) {
            @unlink($sidecar);
        }

        if ($deleted) {
            ODR_Logger::log('info', 'storage', 'Deleted local backup: ' . $filename);
        }

        return $deleted;
    }

    /**
     * Validate and store an uploaded .wbr backup file.
     *
     * @param array $file_entry $_FILES['odr_file']
     * @return string|WP_Error Saved filename or WP_Error.
     */
    public static function store_upload($file_entry) {
        if (empty($file_entry['tmp_name']) || !is_uploaded_file($file_entry['tmp_name'])) {
            return new WP_Error('upload_missing', 'No valid uploaded file received.');
        }
        if (!empty($file_entry['error'])) {
            return new WP_Error('upload_php', 'Upload failed with PHP upload error code ' . (int) $file_entry['error'] . '.');
        }

        $name = sanitize_file_name($file_entry['name'] ?? '');
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'wbr') {
            return new WP_Error('upload_ext', 'Only .wbr backup archives are accepted.');
        }

        $dir = self::ensure_dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $unique = wp_unique_filename($dir, $name);
        $dest   = $dir . $unique;

        if (!@move_uploaded_file($file_entry['tmp_name'], $dest)) {
            return new WP_Error('upload_move', 'Failed to move uploaded backup file.');
        }

        $validation = ODR_Restore::validate_archive_file($dest);
        if (is_wp_error($validation)) {
            @unlink($dest);
            return new WP_Error('upload_invalid', 'Uploaded .wbr failed validation: ' . $validation->get_error_message());
        }

        ODR_Crypto::write_sha256_sidecar($dest);
        ODR_Logger::log('success', 'storage', 'Uploaded and validated backup: ' . $unique);

        return $unique;
    }

    /**
     * Enforce local retention policy by pruning oldest regular backups beyond $keep.
     * Pre-restore snapshots are preserved separately up to max($keep, 3).
     *
     * @param int $keep Number of regular backups to retain (0 = unlimited).
     * @return int Number of deleted backups.
     */
    public static function prune($keep) {
        $keep = (int) $keep;
        if ($keep <= 0) {
            return 0;
        }

        $all = self::list_backups();
        $regular   = array_values(array_filter($all, static function ($b) { return empty($b['is_snapshot']); }));
        $snapshots = array_values(array_filter($all, static function ($b) { return !empty($b['is_snapshot']); }));

        $deleted = 0;
        if (count($regular) > $keep) {
            foreach (array_slice($regular, $keep) as $old) {
                if (self::delete_backup($old['name'])) {
                    $deleted++;
                }
            }
        }

        $snap_keep = max($keep, 3);
        if (count($snapshots) > $snap_keep) {
            foreach (array_slice($snapshots, $snap_keep) as $old) {
                if (self::delete_backup($old['name'])) {
                    $deleted++;
                }
            }
        }

        return $deleted;
    }

    /**
     * Clean up stale staging files older than 6 hours.
     */
    public static function cleanup_staging() {
        $staging = odr_backup_dir() . '.staging/';
        if (!is_dir($staging)) {
            return;
        }
        $cutoff = time() - (6 * HOUR_IN_SECONDS);
        foreach (glob($staging . '*') ?: [] as $file) {
            if (is_file($file) && @filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }

    /**
     * Check whether the active backup directory is located outside ABSPATH (webroot).
     *
     * @return bool
     */
    public static function is_outside_webroot() {
        $dir = wp_normalize_path(realpath(odr_backup_dir()) ?: odr_backup_dir());
        $abs = wp_normalize_path(realpath(ABSPATH) ?: ABSPATH);
        return strpos(trailingslashit($dir), trailingslashit($abs)) !== 0;
    }

    /**
     * Detect legacy backup directories inside wp-content/uploads/ that may be publicly exposed.
     *
     * @return array<string, array{path:string, files:int, size:int}>
     */
    public static function detect_legacy_webroot_dirs() {
        $uploads = wp_upload_dir();
        $base    = trailingslashit(isset($uploads['basedir']) ? $uploads['basedir'] : (WP_CONTENT_DIR . '/uploads'));

        $candidates = [
            'odr-backups'         => $base . 'odr-backups',
            'opinikoe-mm-backups' => $base . 'opinikoe-mm-backups',
            'wdr-backups'         => $base . 'wdr-backups',
        ];

        $found = [];
        foreach ($candidates as $slug => $path) {
            if (!is_dir($path)) {
                continue;
            }
            $count = 0;
            $size  = 0;
            $it    = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS)
            );
            foreach ($it as $f) {
                if ($f->isFile()) {
                    $name = $f->getFilename();
                    if (in_array($name, ['.htaccess', 'index.php', 'web.config'], true)) {
                        continue;
                    }
                    $count++;
                    $size += (int) $f->getSize();
                }
            }
            $found[$slug] = [
                'path'  => trailingslashit($path),
                'files' => $count,
                'size'  => $size,
            ];
        }

        return $found;
    }

    /**
     * Move valid .wbr/.sha256 backups from legacy uploads/odr-backups into the active
     * outside-webroot repository, and remove exposed legacy directories.
     *
     * @return array{moved:int, removed_dirs:int}
     */
    public static function migrate_and_clean_legacy_dirs() {
        $target = self::ensure_dir();
        $moved  = 0;
        $removed = 0;

        $legacy = self::detect_legacy_webroot_dirs();
        foreach ($legacy as $slug => $info) {
            $src = $info['path'];
            if (!is_dir($src)) {
                continue;
            }

            if ($slug === 'odr-backups' && !is_wp_error($target)) {
                $target_norm = wp_normalize_path(realpath($target) ?: $target);
                $src_norm    = wp_normalize_path(realpath($src) ?: $src);
                if ($target_norm !== $src_norm) {
                    foreach (glob($src . '*.wbr') ?: [] as $wbr) {
                        $name = basename($wbr);
                        $dest = trailingslashit($target) . $name;
                        if (@rename($wbr, $dest) || (@copy($wbr, $dest) && @unlink($wbr))) {
                            $moved++;
                            $sha = $wbr . '.sha256';
                            if (file_exists($sha)) {
                                @rename($sha, $dest . '.sha256') || (@copy($sha, $dest . '.sha256') && @unlink($sha));
                            }
                        }
                    }
                }
            }

            if (self::rrmdir($src)) {
                $removed++;
            }
        }

        delete_transient('odr_public_exposure_probe');
        return ['moved' => $moved, 'removed_dirs' => $removed];
    }

    /**
     * Probe whether the active backup directory (if inside webroot) is publicly reachable over HTTP.
     * Cached for 1 hour to avoid repeated HTTP requests.
     *
     * @return array{exposed:bool, status:int, url:string}
     */
    public static function probe_public_exposure() {
        if (self::is_outside_webroot()) {
            return ['exposed' => false, 'status' => 0, 'url' => ''];
        }

        $cached = get_transient('odr_public_exposure_probe');
        if (is_array($cached) && isset($cached['exposed'])) {
            return $cached;
        }

        $dir = odr_backup_dir();
        $abs = wp_normalize_path(realpath(ABSPATH) ?: ABSPATH);
        $d   = wp_normalize_path(realpath($dir) ?: $dir);

        if (strpos($d, $abs) !== 0) {
            return ['exposed' => false, 'status' => 0, 'url' => ''];
        }

        $rel   = ltrim(substr($d, strlen(rtrim($abs, '/'))), '/');
        $probe = trailingslashit($dir) . '.odr-probe.txt';
        @file_put_contents($probe, 'probe');
        $url = trailingslashit(site_url('/')) . trailingslashit($rel) . '.odr-probe.txt';

        $resp   = wp_remote_head($url, ['timeout' => 4, 'sslverify' => false]);
        $status = is_wp_error($resp) ? 0 : (int) wp_remote_retrieve_response_code($resp);
        @unlink($probe);

        $result = [
            'exposed' => ($status === 200),
            'status'  => $status,
            'url'     => $url,
        ];
        set_transient('odr_public_exposure_probe', $result, HOUR_IN_SECONDS);
        return $result;
    }

    private static function rrmdir($dir) {
        if (!is_dir($dir)) {
            return false;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        return @rmdir($dir);
    }
}
