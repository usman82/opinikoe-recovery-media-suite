<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Streaming backup engine creating portable .wbr (ZIP) packages
 * with manifest.json, database.sql, wp-content/, and SHA-256 sidecar.
 */
class ODR_Backup {
    public function __construct() {
        add_action('admin_post_odr_download', [$this, 'download']);
    }

    /**
     * Return default exclusion patterns for wp-content.
     *
     * @return array
     */
    public static function default_exclusions() {
        return [
            'odr-backups',
            'wdr-backups',
            'cache',
            'upgrade',
            'ai1wm-backups',
            'updraft',
            'backups-dup-lite',
            'node_modules',
            '.git',
            '*.log',
            '*.tmp',
        ];
    }

    /**
     * Return configured backup settings.
     *
     * @return array
     */
    public static function get_settings() {
        $defaults = [
            'mode'       => 'full',
            'exclusions' => self::default_exclusions(),
        ];
        $saved = get_option('odr_backup_settings', []);
        if (!is_array($saved)) {
            return $defaults;
        }

        $mode = in_array($saved['mode'] ?? 'full', ['full', 'db', 'files'], true)
            ? $saved['mode']
            : 'full';

        $exclusions = isset($saved['exclusions']) && is_array($saved['exclusions'])
            ? array_values(array_filter(array_map('trim', $saved['exclusions'])))
            : $defaults['exclusions'];

        return [
            'mode'       => $mode,
            'exclusions' => $exclusions,
        ];
    }

    /**
     * Create a .wbr backup archive.
     *
     * @param array $args {
     *     @type string $mode        'full'|'db'|'files'
     *     @type bool   $is_snapshot Whether this is a pre-restore snapshot.
     *     @type array  $exclusions  Optional override exclusion patterns.
     * }
     * @return string|WP_Error Absolute path to created .wbr file, or WP_Error.
     */
    public static function create($args = []) {
        global $wpdb;

        @set_time_limit(0);
        if (function_exists('wp_raise_memory_limit')) {
            @wp_raise_memory_limit('admin');
        }

        $dir = ODR_Storage_Local::ensure_dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        if (!class_exists('ZipArchive')) {
            return new WP_Error(
                'zip_missing',
                'PHP ZipArchive is not available on this server. Enable the PHP zip extension and try again.'
            );
        }

        $settings    = self::get_settings();
        $is_snapshot = !empty($args['is_snapshot']);
        $mode        = $is_snapshot ? 'full' : ($args['mode'] ?? $settings['mode']);
        if (!in_array($mode, ['full', 'db', 'files'], true)) {
            $mode = 'full';
        }
        $exclusions = isset($args['exclusions']) && is_array($args['exclusions'])
            ? $args['exclusions']
            : $settings['exclusions'];

        $stamp = gmdate('Ymd-His');
        $uid   = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('', true);
        $work  = trailingslashit(get_temp_dir()) . 'odr-' . $uid;
        if (!wp_mkdir_p($work)) {
            return new WP_Error('temp', 'Cannot create temporary backup directory. Check PHP temporary directory permissions.');
        }

        try {
            $include_db    = ($mode === 'full' || $mode === 'db');
            $include_files = ($mode === 'full' || $mode === 'files');

            $sql_path = $work . '/database.sql';
            if ($include_db) {
                $dump = self::dump_database($sql_path);
                if (is_wp_error($dump)) {
                    self::rrmdir($work);
                    return $dump;
                }
            }

            $manifest = [
                'format'         => 'wbr',
                'format_version' => 2,
                'plugin'         => 'opinikoe-disaster-recovery',
                'plugin_version' => ODR_VERSION,
                'backup_mode'    => $mode,
                'is_snapshot'    => $is_snapshot,
                'created_at_utc' => gmdate('c'),
                'site_url'       => home_url('/'),
                'home_url'       => get_option('home'),
                'siteurl_opt'    => get_option('siteurl'),
                'wp_version'     => get_bloginfo('version'),
                'php_version'    => PHP_VERSION,
                'db_driver'      => method_exists($wpdb, 'db_server') ? $wpdb->db_server() : '',
                'table_prefix'   => $wpdb->prefix,
                'active_theme'   => function_exists('wp_get_theme') ? wp_get_theme()->get_stylesheet() : '',
                'exclusions'     => $exclusions,
            ];

            $manifest_path = $work . '/manifest.json';
            $manifest_json = wp_json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            if ($manifest_json === false || @file_put_contents($manifest_path, $manifest_json) === false) {
                self::rrmdir($work);
                return new WP_Error('manifest', 'Cannot write backup manifest.');
            }

            $archive = $work . '/payload.wbr';
            $zip     = new ZipArchive();
            $open    = $zip->open($archive, ZipArchive::CREATE | ZipArchive::OVERWRITE);
            if ($open !== true) {
                self::rrmdir($work);
                return new WP_Error('archive_open', 'Cannot create backup archive. ZipArchive error code: ' . (int) $open);
            }

            if ($include_db && !$zip->addFile($sql_path, 'database.sql')) {
                $zip->close();
                self::rrmdir($work);
                return new WP_Error('zip_add_db', 'Failed to add database.sql to archive.');
            }

            if (!$zip->addFile($manifest_path, 'manifest.json')) {
                $zip->close();
                self::rrmdir($work);
                return new WP_Error('zip_add_manifest', 'Failed to add manifest.json to archive.');
            }

            if ($include_files) {
                $add_error = self::add_directory_to_zip($zip, WP_CONTENT_DIR, 'wp-content', $exclusions);
                if (is_wp_error($add_error)) {
                    $zip->close();
                    self::rrmdir($work);
                    return $add_error;
                }
            }

            if (!$zip->close()) {
                self::rrmdir($work);
                return new WP_Error('archive_close', 'Could not finalize the backup archive.');
            }

            $host   = wp_parse_url(home_url('/'), PHP_URL_HOST);
            $domain = sanitize_file_name($host ?: 'wordpress-site');
            $domain = preg_replace('/[^A-Za-z0-9._-]/', '-', $domain);
            $prefix = $is_snapshot ? 'odr-snapshot-' . $domain . '-' : 'odr-' . $domain . '-';
            $final  = $dir . wp_unique_filename($dir, $prefix . $stamp . '.wbr');

            if (!@rename($archive, $final)) {
                if (!@copy($archive, $final)) {
                    self::rrmdir($work);
                    return new WP_Error('copy', 'Cannot save backup package to: ' . $dir);
                }
                @unlink($archive);
            }

            $hash = ODR_Crypto::write_sha256_sidecar($final);
            if (!$hash) {
                @unlink($final);
                self::rrmdir($work);
                return new WP_Error('checksum', 'Cannot calculate backup SHA-256 checksum.');
            }

            self::rrmdir($work);
            ODR_Logger::log(
                'success',
                'backup',
                ($is_snapshot ? 'Pre-restore snapshot created: ' : 'Backup created: ') . basename($final),
                ['mode' => $mode, 'size' => (int) @filesize($final), 'sha256' => $hash]
            );

            return $final;
        } catch (Throwable $e) {
            self::rrmdir($work);
            ODR_Logger::log('error', 'backup', 'Backup failed: ' . $e->getMessage());
            return new WP_Error('backup_exception', 'Backup failed safely: ' . $e->getMessage());
        }
    }

    /**
     * Stream the database dump in batches.
     * Uses keyset pagination only for single-column primary keys and falls back
     * to deterministic ORDER BY + LIMIT/OFFSET for composite or keyless tables.
     *
     * @param string $file
     * @return true|WP_Error
     */
    public static function dump_database($file) {
        global $wpdb;

        $fh = @fopen($file, 'wb');
        if (!$fh) {
            return new WP_Error('dbfile', 'Cannot create database dump file: ' . $file);
        }

        fwrite($fh, "-- Opinikoe Disaster Recovery database dump\n");
        fwrite($fh, "-- Generated UTC: " . gmdate('c') . "\n\n");
        fwrite($fh, "SET SQL_MODE='NO_AUTO_VALUE_ON_ZERO';\n");
        fwrite($fh, "SET NAMES utf8mb4;\n");
        fwrite($fh, "SET FOREIGN_KEY_CHECKS=0;\n\n");

        $tables = $wpdb->get_col('SHOW TABLES');
        if ($tables === null) {
            fclose($fh);
            return new WP_Error('db_tables', 'Could not read the WordPress database table list.');
        }

        foreach ($tables as $table) {
            $safe_table = str_replace('`', '``', $table);
            $create     = $wpdb->get_row("SHOW CREATE TABLE `" . $safe_table . "`", ARRAY_N);

            if (!$create || empty($create[1])) {
                continue;
            }

            // Skip views here; tables only.
            if (stripos($create[1], 'CREATE ALGORITHM=') === 0 || stripos($create[1], 'CREATE VIEW ') === 0) {
                continue;
            }

            fwrite(
                $fh,
                "DROP TABLE IF EXISTS `" . $safe_table . "`;\n" .
                $create[1] . ";\n\n"
            );

            $columns  = $wpdb->get_results("SHOW COLUMNS FROM `" . $safe_table . "`", ARRAY_A);
            $pk_cols  = [];
            $pk_types = [];
            if (is_array($columns)) {
                foreach ($columns as $col) {
                    if (($col['Key'] ?? '') === 'PRI') {
                        $pk_cols[]               = $col['Field'];
                        $pk_types[$col['Field']] = strtolower((string) ($col['Type'] ?? ''));
                    }
                }
            }

            $batch = 500;
            if (count($pk_cols) === 1) {
                $primary    = $pk_cols[0];
                $safe_pk    = str_replace('`', '``', $primary);
                $is_numeric = (bool) preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double)/', $pk_types[$primary]);
                $last       = null;

                while (true) {
                    $where = '';
                    if ($last !== null) {
                        if ($is_numeric && preg_match('/^-?\d+$/', (string) $last)) {
                            $where = " WHERE `" . $safe_pk . "` > " . (int) $last;
                        } else {
                            $where = " WHERE `" . $safe_pk . "` > '" . $wpdb->_real_escape($last) . "'";
                        }
                    }

                    $rows = $wpdb->get_results(
                        "SELECT * FROM `" . $safe_table . "`" . $where . " ORDER BY `" . $safe_pk . "` ASC LIMIT " . (int) $batch,
                        ARRAY_A
                    );

                    if (empty($rows)) {
                        break;
                    }

                    self::write_rows_batched($fh, $safe_table, $rows, $wpdb);
                    $last_row = end($rows);
                    $last     = $last_row[$primary];
                    unset($rows, $last_row);
                }
            } else {
                $order_by = '';
                if (!empty($pk_cols)) {
                    $escaped_pks = array_map(static function ($c) {
                        return '`' . str_replace('`', '``', $c) . '` ASC';
                    }, $pk_cols);
                    $order_by = ' ORDER BY ' . implode(', ', $escaped_pks);
                }

                $offset = 0;
                while (true) {
                    $rows = $wpdb->get_results(
                        "SELECT * FROM `" . $safe_table . "`" . $order_by . " LIMIT " . (int) $offset . ", " . (int) $batch,
                        ARRAY_A
                    );
                    if (empty($rows)) {
                        break;
                    }

                    self::write_rows_batched($fh, $safe_table, $rows, $wpdb);
                    $count = count($rows);
                    unset($rows);

                    if ($count < $batch) {
                        break;
                    }
                    $offset += $batch;
                }
            }

            fwrite($fh, "\n");
        }

        fwrite($fh, "SET FOREIGN_KEY_CHECKS=1;\n");
        fclose($fh);
        return true;
    }

    /**
     * Write rows as multi-row INSERT statements (up to 100 rows or ~512 KiB per statement).
     *
     * @param resource $fh
     * @param string   $safe_table
     * @param array    $rows
     * @param wpdb     $wpdb
     */
    private static function write_rows_batched($fh, $safe_table, $rows, $wpdb) {
        if (empty($rows)) {
            return;
        }

        $first_row = reset($rows);
        $cols      = [];
        foreach (array_keys($first_row) as $key) {
            $cols[] = '`' . str_replace('`', '``', $key) . '`';
        }
        $insert_prefix = "INSERT INTO `" . $safe_table . "` (" . implode(',', $cols) . ") VALUES\n";

        $tuples      = [];
        $tuples_bytes = 0;
        $max_bytes   = 512 * 1024;
        $max_rows    = 100;

        foreach ($rows as $row) {
            $vals = [];
            foreach ($row as $value) {
                if ($value === null) {
                    $vals[] = 'NULL';
                } else {
                    $vals[] = "'" . $wpdb->_real_escape($value) . "'";
                }
            }
            $tuple = '(' . implode(',', $vals) . ')';
            $tuples[] = $tuple;
            $tuples_bytes += strlen($tuple);

            if (count($tuples) >= $max_rows || $tuples_bytes >= $max_bytes) {
                fwrite($fh, $insert_prefix . implode(",\n", $tuples) . ";\n");
                $tuples       = [];
                $tuples_bytes = 0;
            }
        }

        if (!empty($tuples)) {
            fwrite($fh, $insert_prefix . implode(",\n", $tuples) . ";\n");
        }
    }

    /**
     * Recursively add directory files to ZipArchive while honoring exclusions.
     *
     * @param ZipArchive $zip
     * @param string     $dir
     * @param string     $base
     * @param array      $exclusions
     * @return true|WP_Error
     */
    private static function add_directory_to_zip($zip, $dir, $base, $exclusions = []) {
        if (!is_dir($dir)) {
            return new WP_Error('content_missing', 'WordPress content directory not found: ' . $dir);
        }

        $backup_real = realpath(odr_backup_dir());
        $dir_real    = realpath($dir);
        $dir_norm    = rtrim(str_replace('\\', '/', $dir_real ?: $dir), '/');

        $stack = [$dir_norm];

        while (!empty($stack)) {
            $current = array_pop($stack);
            if (!is_dir($current) || !is_readable($current)) {
                continue;
            }

            $entries = @scandir($current);
            if (!is_array($entries)) {
                continue;
            }

            foreach ($entries as $entry) {
                if ($entry === '.' || $entry === '..') {
                    continue;
                }

                $path = $current . '/' . $entry;
                if (is_link($path)) {
                    continue;
                }

                $real = realpath($path);
                if ($real === false) {
                    // File or directory vanished mid-scan (e.g., cache/plugin cleanup).
                    continue;
                }

                if ($backup_real && self::path_is_inside($real, $backup_real)) {
                    continue;
                }
                if ($dir_real && !self::path_is_inside($real, $dir_real)) {
                    continue;
                }

                $norm_path = str_replace('\\', '/', $real);
                $relative  = ltrim(substr($norm_path, strlen($dir_norm)), '/');
                if ($relative === '' || self::is_excluded($relative, $exclusions)) {
                    continue;
                }

                if (is_dir($real)) {
                    $stack[] = $norm_path;
                } elseif (is_file($real) && is_readable($real)) {
                    if (!$zip->addFile($real, $base . '/' . $relative)) {
                        return new WP_Error('zip_add', 'Failed to add file to archive: ' . $real);
                    }
                }
            }
        }

        return true;
    }

    /**
     * Check whether a relative path matches any exclusion pattern.
     *
     * @param string $relative
     * @param array  $exclusions
     * @return bool
     */
    public static function is_excluded($relative, $exclusions) {
        if (empty($exclusions)) {
            return false;
        }
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        $segments = explode('/', $relative);
        $basename = end($segments);

        foreach ($exclusions as $pattern) {
            $pattern = trim(str_replace('\\', '/', (string) $pattern), '/');
            if ($pattern === '') {
                continue;
            }
            if (strpos($pattern, '*') !== false) {
                if (fnmatch($pattern, $basename) || fnmatch($pattern, $relative)) {
                    return true;
                }
            } else {
                if ($relative === $pattern || strpos($relative, $pattern . '/') === 0 || in_array($pattern, $segments, true)) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function path_is_inside($path, $parent) {
        $path   = rtrim(str_replace('\\', '/', $path), '/') . '/';
        $parent = rtrim(str_replace('\\', '/', $parent), '/') . '/';
        if (DIRECTORY_SEPARATOR === '\\') {
            return stripos($path, $parent) === 0;
        }
        return strpos($path, $parent) === 0;
    }

    /**
     * Stream a local .wbr backup download to the browser.
     */
    public function download() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        $file = sanitize_file_name(wp_unslash($_GET['file'] ?? ''));
        check_admin_referer('odr_download_' . $file);

        if ($file === '' || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'wbr') {
            wp_die('Invalid backup file.');
        }

        $base = realpath(odr_backup_dir());
        $path = realpath(odr_backup_dir() . $file);
        if (!$base || !$path || !self::path_is_inside($path, $base) || !is_file($path)) {
            wp_die('Backup not found.');
        }

        while (ob_get_level()) {
            ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . basename($path) . '"');
        header('Content-Length: ' . filesize($path));

        $fp = @fopen($path, 'rb');
        if (!$fp) {
            wp_die('Could not open backup file.');
        }

        while (!feof($fp)) {
            echo fread($fp, 1024 * 1024);
            flush();
        }
        fclose($fp);
        exit;
    }

    private static function rrmdir($dir) {
        if (!is_dir($dir)) {
            return;
        }
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                if ($f->isDir() && !$f->isLink()) {
                    @rmdir($f->getPathname());
                } else {
                    @unlink($f->getPathname());
                }
            }
        } catch (Throwable $e) {
            // Best-effort cleanup.
        }
        @rmdir($dir);
    }
}
