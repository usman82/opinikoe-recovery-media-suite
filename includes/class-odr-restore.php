<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Protected restore & migration engine:
 * - Shared local/cloud archive validation (SHA-256 + Zip-Slip + manifest)
 * - Pre-restore snapshot gate
 * - Chunk-boundary-safe SQL stream execution
 * - Optional domain URL search-replace (serialized-aware) & table prefix remapping
 * - Protected wp-content restore (keeps plugin & backup repositories intact)
 * - Post-restore health check & automatic snapshot rollback
 */
class ODR_Restore {
    public function __construct() {
        add_action('admin_post_odr_restore', [$this, 'restore']);
        add_action('admin_post_odr_restore_execute', [$this, 'execute_local']);
        add_action('admin_post_odr_cloud_restore_execute', [$this, 'execute_cloud']);
    }

    public function restore() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        $file = sanitize_file_name(wp_unslash($_GET['file'] ?? ''));
        check_admin_referer('odr_restore_' . $file);

        $path = odr_backup_dir() . $file;
        if (!is_file($path)) {
            wp_die('Backup not found.');
        }

        $validation = self::validate_archive_file($path);
        if (is_wp_error($validation)) {
            wp_die(esc_html($validation->get_error_message()));
        }

        self::confirmation_page($file, $validation, null);
    }

    public function execute_local() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        $file = sanitize_file_name(wp_unslash($_POST['file'] ?? ''));
        check_admin_referer('odr_restore_execute_' . $file);

        $path = odr_backup_dir() . $file;
        if (!is_file($path)) {
            wp_die('Backup not found.');
        }

        $options = [
            'allow_migration' => !empty($_POST['allow_migration']),
            'skip_snapshot'   => !empty($_POST['skip_snapshot']),
        ];

        $result = self::perform_restore($path, 'local:' . $file, $options);
        self::render_result($result, $file);
    }

    public function execute_cloud() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        $id            = sanitize_text_field(wp_unslash($_POST['file_id'] ?? ''));
        $file          = sanitize_file_name(wp_unslash($_POST['file'] ?? ''));
        $staging_token = sanitize_key(wp_unslash($_POST['staging_token'] ?? ''));
        check_admin_referer('odr_cloud_restore_execute_' . $id);

        if (!$id || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'wbr') {
            wp_die('Invalid cloud backup.');
        }

        $staged_path = '';
        $is_staged   = false;

        if ($staging_token !== '') {
            $meta = get_transient('odr_cloud_stage_' . $staging_token);
            delete_transient('odr_cloud_stage_' . $staging_token);
            if (is_array($meta) && ($meta['file_id'] ?? '') === $id && !empty($meta['path']) && is_file($meta['path'])) {
                $staged_path = $meta['path'];
                $is_staged   = true;
            }
        }

        if (!$is_staged) {
            $staged_path = ODR_Google_Drive::download_to_temp($id, $file);
            if (is_wp_error($staged_path)) {
                wp_die(esc_html($staged_path->get_error_message()));
            }
        }

        $options = [
            'allow_migration' => !empty($_POST['allow_migration']),
            'skip_snapshot'   => !empty($_POST['skip_snapshot']),
        ];

        $result = self::perform_restore($staged_path, 'cloud:' . $file, $options);
        @unlink($staged_path);
        self::render_result($result, $file);
    }

    /**
     * Validate a .wbr archive for integrity, path traversal, and required components.
     *
     * @param string $path
     * @return array|WP_Error
     */
    public static function validate_archive_file($path) {
        if (!is_file($path)) {
            return new WP_Error('restore_missing', 'Backup file not found.');
        }
        if (!class_exists('ZipArchive')) {
            return new WP_Error('restore_zip', 'PHP ZipArchive is required.');
        }

        $hash_check = ODR_Crypto::verify_sha256($path);
        if (!$hash_check['ok']) {
            return new WP_Error('restore_hash', $hash_check['error']);
        }

        $zip  = new ZipArchive();
        $open = $zip->open($path, ZipArchive::CHECKCONS);
        if ($open !== true) {
            return new WP_Error('restore_archive', 'Backup archive could not be opened. ZipArchive error code: ' . (int) $open);
        }

        $result = [
            'size'            => (int) filesize($path),
            'sha256'          => $hash_check['sha256'],
            'sidecar_checked' => $hash_check['sidecar_checked'],
            'archive_valid'   => true,
            'has_database'    => false,
            'has_manifest'    => false,
            'has_content'     => false,
            'manifest_valid'  => false,
            'manifest'        => [],
            'file_count'      => $zip->numFiles,
        ];

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || empty($stat['name'])) {
                continue;
            }
            $entry = ltrim(str_replace('\\', '/', (string) $stat['name']), '/');
            if (self::entry_has_traversal($entry)) {
                $zip->close();
                return new WP_Error('restore_path', 'Backup contains an unsafe archive path: ' . $entry);
            }
            if (strcasecmp($entry, 'database.sql') === 0) {
                $result['has_database'] = true;
            }
            if (strcasecmp($entry, 'manifest.json') === 0) {
                $result['has_manifest'] = true;
            }
            if (strcasecmp(rtrim($entry, '/'), 'wp-content') === 0 || strpos($entry, 'wp-content/') === 0) {
                $result['has_content'] = true;
            }
        }

        if ($result['has_manifest']) {
            $raw     = $zip->getFromName('manifest.json');
            $decoded = json_decode((string) $raw, true);
            if (is_array($decoded)) {
                $result['manifest']       = $decoded;
                $result['manifest_valid'] = true;
            }
        }
        $zip->close();

        $mode = $result['manifest']['backup_mode'] ?? 'full';
        if (!in_array($mode, ['full', 'db', 'files'], true)) {
            $mode = 'full';
        }

        $need_db      = ($mode === 'full' || $mode === 'db');
        $need_content = ($mode === 'full' || $mode === 'files');

        $missing = [];
        if (!$result['has_manifest'] || !$result['manifest_valid']) {
            $missing[] = 'manifest.json';
        }
        if ($need_db && !$result['has_database']) {
            $missing[] = 'database.sql';
        }
        if ($need_content && !$result['has_content']) {
            $missing[] = 'wp-content/';
        }

        if (!empty($missing)) {
            return new WP_Error(
                'restore_components',
                'Backup validation failed. Missing or invalid: ' . implode(', ', $missing) . '.'
            );
        }

        return $result;
    }

    /**
     * Execute full/partial restore with pre-restore snapshot, optional migration,
     * post-restore health check, and automatic rollback on failure.
     *
     * @param string $archive
     * @param string $source_label
     * @param array  $options
     * @return array
     */
    public static function perform_restore($archive, $source_label, $options = []) {
        @set_time_limit(0);
        if (function_exists('wp_raise_memory_limit')) {
            @wp_raise_memory_limit('admin');
        }

        $allow_migration = !empty($options['allow_migration']);
        $skip_snapshot   = !empty($options['skip_snapshot']);

        $validation = self::validate_archive_file($archive);
        if (is_wp_error($validation)) {
            ODR_Logger::log('error', 'restore', 'Validation failed: ' . $validation->get_error_message());
            return [
                'ok'       => false,
                'stage'    => 'validation',
                'message'  => $validation->get_error_message(),
                'rollback' => false,
            ];
        }

        $manifest      = $validation['manifest'];
        $mode          = $manifest['backup_mode'] ?? 'full';
        $backup_url    = isset($manifest['site_url']) ? untrailingslashit((string) $manifest['site_url']) : '';
        $target_url    = untrailingslashit(home_url('/'));
        $backup_host   = $backup_url ? strtolower((string) wp_parse_url($backup_url, PHP_URL_HOST)) : '';
        $target_host   = strtolower((string) wp_parse_url($target_url, PHP_URL_HOST));
        $domain_diff   = ($backup_host !== '' && $target_host !== '' && $backup_host !== $target_host) || ($backup_url !== '' && $backup_url !== $target_url);

        global $wpdb;
        $source_prefix = isset($manifest['table_prefix']) ? (string) $manifest['table_prefix'] : '';
        $target_prefix = (string) $wpdb->prefix;
        $prefix_diff   = ($source_prefix !== '' && $target_prefix !== '' && $source_prefix !== $target_prefix);

        if (!$allow_migration && ($backup_host && $backup_host !== $target_host)) {
            return [
                'ok'       => false,
                'stage'    => 'preflight',
                'message'  => 'Domain mismatch. Enable "Migration Mode" to restore across domains. Backup host: ' . $backup_host . '; target host: ' . $target_host . '.',
                'rollback' => false,
            ];
        }

        if (!$allow_migration && $prefix_diff) {
            return [
                'ok'       => false,
                'stage'    => 'preflight',
                'message'  => 'Database table prefix mismatch (' . $source_prefix . ' vs ' . $target_prefix . '). Enable "Migration Mode" to remap table prefixes automatically.',
                'rollback' => false,
            ];
        }

        $snapshot = '';
        if (!$skip_snapshot) {
            $snapshot = ODR_Backup::create(['is_snapshot' => true]);
            if (is_wp_error($snapshot)) {
                ODR_Logger::log('error', 'restore', 'Pre-restore snapshot failed: ' . $snapshot->get_error_message());
                return [
                    'ok'       => false,
                    'stage'    => 'snapshot',
                    'message'  => 'Pre-restore snapshot could not be created: ' . $snapshot->get_error_message(),
                    'rollback' => false,
                ];
            }
        }

        $maintenance_file    = trailingslashit(ABSPATH) . '.maintenance';
        $maintenance_created = false;
        $db_restored         = false;
        $files_restored      = false;

        try {
            @file_put_contents($maintenance_file, "<?php \$upgrading = " . time() . ";\n");
            $maintenance_created = true;

            if ($validation['has_database'] && ($mode === 'full' || $mode === 'db')) {
                $remap_from = ($allow_migration && $prefix_diff) ? $source_prefix : '';
                $remap_to   = ($allow_migration && $prefix_diff) ? $target_prefix : '';

                if (!self::restore_database_from_archive($archive, $remap_from, $remap_to)) {
                    throw new Exception('Database restore failed: ' . self::last_db_error());
                }
                $db_restored = true;

                if ($allow_migration && $prefix_diff) {
                    self::remap_prefix_metadata($remap_from, $remap_to);
                }

                if ($allow_migration && $domain_diff && $backup_url !== '' && $target_url !== '') {
                    self::search_replace_url($backup_url, $target_url);
                }
            }

            if ($validation['has_content'] && ($mode === 'full' || $mode === 'files')) {
                if (!self::restore_wp_content_from_archive($archive)) {
                    throw new Exception('wp-content restore failed.');
                }
                $files_restored = true;
            }

            self::refresh_runtime_options();
            $health = self::health_check();
            if (!$health['ok']) {
                throw new Exception('Post-restore health check failed: ' . implode(' ', $health['errors']));
            }

            if ($maintenance_created && is_file($maintenance_file)) {
                @unlink($maintenance_file);
            }

            update_option('odr_last_restore', [
                'source'           => $source_label,
                'snapshot'         => $snapshot ? basename($snapshot) : '',
                'completed_at_utc' => gmdate('c'),
                'migration_used'   => $allow_migration,
                'health'           => $health,
            ], false);

            ODR_Logger::log('success', 'restore', 'Restore completed from ' . $source_label, [
                'snapshot'  => $snapshot ? basename($snapshot) : '',
                'migration' => $allow_migration,
            ]);

            return [
                'ok'       => true,
                'stage'    => 'complete',
                'message'  => 'Restore completed successfully.',
                'snapshot' => $snapshot ? basename($snapshot) : '',
                'source'   => $source_label,
                'health'   => $health,
                'rollback' => false,
            ];
        } catch (Throwable $e) {
            if ($maintenance_created && is_file($maintenance_file)) {
                @unlink($maintenance_file);
            }

            $error    = $e->getMessage();
            $rollback = false;

            if ($snapshot !== '' && is_file($snapshot)) {
                $rb       = self::rollback_from_snapshot($snapshot);
                $rollback = (!is_wp_error($rb) && $rb === true);
                if (!$rollback) {
                    $error .= ' Rollback also failed: ' . (is_wp_error($rb) ? $rb->get_error_message() : 'unknown rollback error');
                }
            }

            ODR_Logger::log('error', 'restore', 'Restore failed: ' . $error, [
                'rollback' => $rollback,
                'snapshot' => $snapshot ? basename($snapshot) : '',
            ]);

            return [
                'ok'       => false,
                'stage'    => ($db_restored || $files_restored) ? 'restore' : 'preflight',
                'message'  => $error,
                'snapshot' => $snapshot ? basename($snapshot) : '',
                'source'   => $source_label,
                'rollback' => $rollback,
            ];
        }
    }

    /**
     * Stream database.sql from the .wbr archive and execute statements.
     *
     * @param string $archive
     * @param string $remap_from
     * @param string $remap_to
     * @return bool
     */
    private static function restore_database_from_archive($archive, $remap_from = '', $remap_to = '') {
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CHECKCONS) !== true) {
            return false;
        }
        $stream = $zip->getStream('database.sql');
        if (!$stream) {
            $zip->close();
            return false;
        }

        $ok = self::execute_sql_stream($stream, $remap_from, $remap_to);
        fclose($stream);
        $zip->close();

        if (!$ok) {
            return false;
        }
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        return true;
    }

    /**
     * Chunk-boundary-safe SQL stream parser.
     * Handles single/double quotes, backticks, escapes, `--` comments, `#` comments,
     * and `/* ... * /` block comments even when split across 1 MiB fread boundaries.
     *
     * @param resource $stream
     * @param string   $remap_from
     * @param string   $remap_to
     * @return bool
     */
    public static function execute_sql_stream($stream, $remap_from = '', $remap_to = '') {
        $buffer        = '';
        $single        = false;
        $double        = false;
        $backtick      = false;
        $line_comment  = false;
        $block_comment = false;
        $pending_dash  = false;
        $pending_slash = false;
        $pending_star  = false;

        while (!feof($stream)) {
            $chunk = fread($stream, 1024 * 1024);
            if ($chunk === false) {
                return false;
            }
            $len = strlen($chunk);

            for ($i = 0; $i < $len; $i++) {
                $c = $chunk[$i];

                if ($line_comment) {
                    $buffer .= $c;
                    if ($c === "\n") {
                        $line_comment = false;
                    }
                    continue;
                }

                if ($block_comment) {
                    $buffer .= $c;
                    if ($pending_star && $c === '/') {
                        $block_comment = false;
                        $pending_star  = false;
                    } else {
                        $pending_star = ($c === '*');
                    }
                    continue;
                }

                if ($pending_dash) {
                    $pending_dash = false;
                    if ($c === '-') {
                        $line_comment = true;
                        $buffer      .= $c;
                        continue;
                    }
                }

                if ($pending_slash) {
                    $pending_slash = false;
                    if ($c === '*') {
                        $block_comment = true;
                        $pending_star  = false;
                        $buffer       .= $c;
                        continue;
                    }
                }

                if (!$single && !$double && !$backtick) {
                    if ($c === '#') {
                        $line_comment = true;
                        $buffer      .= $c;
                        continue;
                    }
                    if ($c === '-') {
                        $pending_dash = true;
                        $buffer      .= $c;
                        continue;
                    }
                    if ($c === '/') {
                        $pending_slash = true;
                        $buffer       .= $c;
                        continue;
                    }
                }

                $buffer .= $c;

                if ($c === "'" && !$double && !$backtick) {
                    if (!self::quote_is_escaped($buffer)) {
                        $single = !$single;
                    }
                } elseif ($c === '"' && !$single && !$backtick) {
                    if (!self::quote_is_escaped($buffer)) {
                        $double = !$double;
                    }
                } elseif ($c === '`' && !$single && !$double) {
                    $backtick = !$backtick;
                }

                if ($c === ';' && !$single && !$double && !$backtick) {
                    $statement = self::strip_leading_sql_comments(trim($buffer));
                    $buffer    = '';
                    if ($statement === ';' || $statement === '') {
                        continue;
                    }
                    if ($remap_from !== '' && $remap_to !== '' && $remap_from !== $remap_to) {
                        $statement = self::remap_sql_table_prefix($statement, $remap_from, $remap_to);
                    }
                    if (!self::run_sql_statement($statement)) {
                        return false;
                    }
                }
            }
        }

        $tail = self::strip_leading_sql_comments(trim($buffer));
        if ($tail !== '' && $tail !== ';') {
            if ($remap_from !== '' && $remap_to !== '' && $remap_from !== $remap_to) {
                $tail = self::remap_sql_table_prefix($tail, $remap_from, $remap_to);
            }
            if (!self::run_sql_statement($tail)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Remap table prefix in DDL/DML SQL statements.
     *
     * @param string $statement
     * @param string $from
     * @param string $to
     * @return string
     */
    private static function remap_sql_table_prefix($statement, $from, $to) {
        $q_from = preg_quote($from, '/');
        return preg_replace(
            '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO)\s+`' . $q_from . '([^`]+)`/i',
            '$1 `' . $to . '$2`',
            $statement
        );
    }

    /**
     * Update prefix-dependent keys in options and usermeta after prefix remapping.
     *
     * @param string $from
     * @param string $to
     */
    private static function remap_prefix_metadata($from, $to) {
        global $wpdb;
        $options_table  = str_replace('`', '``', $to . 'options');
        $usermeta_table = str_replace('`', '``', $to . 'usermeta');

        $wpdb->query($wpdb->prepare(
            "UPDATE `{$options_table}` SET option_name = %s WHERE option_name = %s",
            $to . 'user_roles',
            $from . 'user_roles'
        ));

        foreach (['capabilities', 'user_level', 'autosave_draft_ids', 'dashboard_quick_press_last_post_id'] as $suffix) {
            $wpdb->query($wpdb->prepare(
                "UPDATE `{$usermeta_table}` SET meta_key = %s WHERE meta_key = %s",
                $to . $suffix,
                $from . $suffix
            ));
        }
    }

    /**
     * Serialized-aware search and replace across all WordPress tables.
     *
     * @param string $old_url
     * @param string $new_url
     */
    public static function search_replace_url($old_url, $new_url) {
        global $wpdb;

        $old_url = untrailingslashit($old_url);
        $new_url = untrailingslashit($new_url);
        if ($old_url === '' || $new_url === '' || $old_url === $new_url) {
            return;
        }

        $tables = $wpdb->get_col('SHOW TABLES');
        if (!is_array($tables)) {
            return;
        }

        foreach ($tables as $table) {
            $safe_table = str_replace('`', '``', $table);
            $columns    = $wpdb->get_results("SHOW COLUMNS FROM `{$safe_table}`", ARRAY_A);
            if (!is_array($columns)) {
                continue;
            }

            $pk_cols  = [];
            $text_cols = [];
            foreach ($columns as $col) {
                if (($col['Key'] ?? '') === 'PRI') {
                    $pk_cols[] = $col['Field'];
                }
                $type = strtolower((string) ($col['Type'] ?? ''));
                if (preg_match('/(char|text|blob|json)/', $type)) {
                    $text_cols[] = $col['Field'];
                }
            }

            if (empty($pk_cols) || empty($text_cols)) {
                continue;
            }

            foreach ($text_cols as $col_name) {
                $safe_col = str_replace('`', '``', $col_name);
                $select_pks = array_map(static function ($c) {
                    return '`' . str_replace('`', '``', $c) . '`';
                }, $pk_cols);

                $like = '%' . $wpdb->esc_like($old_url) . '%';
                $rows = $wpdb->get_results(
                    $wpdb->prepare(
                        "SELECT " . implode(', ', $select_pks) . ", `{$safe_col}` FROM `{$safe_table}` WHERE `{$safe_col}` LIKE %s",
                        $like
                    ),
                    ARRAY_A
                );

                if (empty($rows)) {
                    continue;
                }

                foreach ($rows as $row) {
                    $original = $row[$col_name];
                    if (!is_string($original) || strpos($original, $old_url) === false) {
                        continue;
                    }

                    $replaced = self::recursive_replace($old_url, $new_url, $original);
                    if ($replaced === $original) {
                        continue;
                    }

                    $where = [];
                    foreach ($pk_cols as $pk) {
                        $where[$pk] = $row[$pk];
                    }
                    $wpdb->update($table, [$col_name => $replaced], $where);
                }
            }
        }
    }

    /**
     * Recursively replace strings while preserving PHP serialized data structures.
     *
     * @param string $search
     * @param string $replace
     * @param mixed  $data
     * @return mixed
     */
    public static function recursive_replace($search, $replace, $data) {
        if (is_string($data)) {
            if (is_serialized($data)) {
                $unserialized = @unserialize($data, ['allowed_classes' => ['stdClass']]);
                if ($unserialized !== false || $data === 'b:0;') {
                    $updated = self::recursive_replace($search, $replace, $unserialized);
                    return serialize($updated);
                }
            }
            return str_replace($search, $replace, $data);
        }

        if (is_array($data)) {
            $out = [];
            foreach ($data as $k => $v) {
                $new_key       = is_string($k) ? str_replace($search, $replace, $k) : $k;
                $out[$new_key] = self::recursive_replace($search, $replace, $v);
            }
            return $out;
        }

        if (is_object($data)) {
            if ($data instanceof __PHP_Incomplete_Class) {
                return $data;
            }
            foreach (get_object_vars($data) as $prop => $val) {
                $data->$prop = self::recursive_replace($search, $replace, $val);
            }
            return $data;
        }

        return $data;
    }

    private static function quote_is_escaped($buffer) {
        $count = 0;
        for ($i = strlen($buffer) - 2; $i >= 0 && $buffer[$i] === '\\'; $i--) {
            $count++;
        }
        return ($count % 2) === 1;
    }

    private static function strip_leading_sql_comments($statement) {
        while ($statement !== '') {
            if (strpos($statement, '--') === 0) {
                $pos = strpos($statement, "\n");
                if ($pos === false) {
                    return '';
                }
                $statement = ltrim(substr($statement, $pos + 1));
                continue;
            }
            if ($statement[0] === '#') {
                $pos = strpos($statement, "\n");
                if ($pos === false) {
                    return '';
                }
                $statement = ltrim(substr($statement, $pos + 1));
                continue;
            }
            if (strpos($statement, '/*') === 0) {
                $pos = strpos($statement, '*/', 2);
                if ($pos === false) {
                    return '';
                }
                $statement = ltrim(substr($statement, $pos + 2));
                continue;
            }
            break;
        }
        return $statement;
    }

    private static function run_sql_statement($statement) {
        global $wpdb;
        $result = $wpdb->query(trim($statement));
        return $result !== false;
    }

    private static function last_db_error() {
        global $wpdb;
        return !empty($wpdb->last_error) ? $wpdb->last_error : 'Unknown database error.';
    }

    /**
     * Restore wp-content files from archive while protecting the recovery plugin
     * and backup repositories.
     *
     * @param string $archive
     * @return bool
     */
    private static function restore_wp_content_from_archive($archive) {
        $root = realpath(WP_CONTENT_DIR);
        if (!$root || !is_dir($root) || !is_writable($root)) {
            return false;
        }

        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CHECKCONS) !== true) {
            return false;
        }

        $protected = [
            wp_normalize_path(realpath(odr_backup_dir()) ?: odr_backup_dir()),
            wp_normalize_path(realpath(ODR_DIR) ?: ODR_DIR),
        ];

        $legacy_backups = trailingslashit(WP_CONTENT_DIR) . 'uploads/wdr-backups/';
        if (is_dir($legacy_backups)) {
            $protected[] = wp_normalize_path(realpath($legacy_backups) ?: $legacy_backups);
        }

        self::clear_directory_except($root, $protected);

        $root_norm  = trailingslashit(wp_normalize_path($root));
        $plugin_dir = basename(rtrim(ODR_DIR, '/\\'));
        $backup_dir = basename(rtrim(odr_backup_dir(), '/\\'));

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if (!is_array($stat) || empty($stat['name'])) {
                continue;
            }
            $entry = ltrim(str_replace('\\', '/', (string) $stat['name']), '/');
            if (strpos($entry, 'wp-content/') !== 0) {
                continue;
            }
            $relative = substr($entry, strlen('wp-content/'));
            if ($relative === '' || substr($relative, -1) === '/') {
                continue;
            }

            $top = explode('/', $relative)[0];
            if ($top === $plugin_dir || $top === $backup_dir) {
                continue;
            }
            if (strpos($relative, 'uploads/' . $backup_dir . '/') === 0) {
                continue;
            }

            $dest   = wp_normalize_path($root . '/' . $relative);
            $inside = (DIRECTORY_SEPARATOR === '\\')
                ? (stripos($dest, $root_norm) === 0)
                : (strpos($dest, $root_norm) === 0);

            if (!$inside) {
                $zip->close();
                return false;
            }

            $parent = dirname($dest);
            if (!is_dir($parent) && !wp_mkdir_p($parent)) {
                $zip->close();
                return false;
            }

            $in = $zip->getStream($entry);
            if (!$in) {
                $zip->close();
                return false;
            }
            $out = @fopen($dest, 'wb');
            if (!$out) {
                fclose($in);
                $zip->close();
                return false;
            }

            while (!feof($in)) {
                $data = fread($in, 1024 * 1024);
                if ($data === false) {
                    fclose($in);
                    fclose($out);
                    $zip->close();
                    return false;
                }
                if ($data !== '' && fwrite($out, $data) !== strlen($data)) {
                    fclose($in);
                    fclose($out);
                    $zip->close();
                    return false;
                }
            }
            fclose($in);
            fclose($out);
        }

        $zip->close();
        return true;
    }

    private static function clear_directory_except($root, $protected) {
        $root = wp_normalize_path($root);
        $it   = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($it as $item) {
            $path = wp_normalize_path($item->getPathname());
            $skip = false;
            foreach ($protected as $p) {
                $p_norm = trailingslashit(wp_normalize_path($p));
                $p_trim = rtrim($p_norm, '/');
                if (DIRECTORY_SEPARATOR === '\\') {
                    if (strcasecmp($path, $p_trim) === 0 || stripos($path, $p_norm) === 0) {
                        $skip = true;
                        break;
                    }
                } else {
                    if ($path === $p_trim || strpos($path, $p_norm) === 0) {
                        $skip = true;
                        break;
                    }
                }
            }
            if ($skip) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($path);
            } else {
                @unlink($path);
            }
        }
    }

    private static function rollback_from_snapshot($snapshot) {
        if (!is_file($snapshot)) {
            return new WP_Error('rollback_missing', 'Snapshot file is missing.');
        }
        $v = self::validate_archive_file($snapshot);
        if (is_wp_error($v)) {
            return $v;
        }
        if (!self::restore_database_from_archive($snapshot)) {
            return new WP_Error('rollback_db', 'Snapshot database restore failed: ' . self::last_db_error());
        }
        if (!self::restore_wp_content_from_archive($snapshot)) {
            return new WP_Error('rollback_files', 'Snapshot file restore failed.');
        }
        self::refresh_runtime_options();
        $health = self::health_check();
        return $health['ok'] ? true : new WP_Error('rollback_health', implode(' ', $health['errors']));
    }

    private static function refresh_runtime_options() {
        if (function_exists('wp_cache_flush')) {
            wp_cache_flush();
        }
        if (function_exists('flush_rewrite_rules')) {
            flush_rewrite_rules(false);
        }
    }

    public static function health_check() {
        global $wpdb;
        $errors = [];
        if (!function_exists('home_url') || !home_url('/')) {
            $errors[] = 'home_url unavailable.';
        }
        if (!$wpdb || !empty($wpdb->last_error)) {
            $errors[] = 'Database connection reported an error.';
        }
        if (!is_dir(WP_CONTENT_DIR)) {
            $errors[] = 'wp-content directory is unavailable.';
        }
        if (!function_exists('wp_get_theme') || !wp_get_theme()->exists()) {
            $errors[] = 'Active theme could not be resolved.';
        }
        if (!get_option('siteurl') || !get_option('home')) {
            $errors[] = 'WordPress URL options are missing.';
        }
        return ['ok' => empty($errors), 'errors' => $errors];
    }

    /**
     * Check archive entry for path traversal, NUL bytes, or Windows drive prefixes.
     *
     * @param string $entry
     * @return bool
     */
    public static function entry_has_traversal($entry) {
        if (strpos($entry, "\0") !== false) {
            return true;
        }
        if (preg_match('/^[A-Za-z]:/', $entry)) {
            return true;
        }
        foreach (explode('/', $entry) as $part) {
            if ($part === '..') {
                return true;
            }
        }
        return false;
    }

    /**
     * Render pre-restore confirmation screen.
     *
     * @param string     $file
     * @param array      $validation
     * @param array|null $cloud
     */
    public static function confirmation_page($file, $validation, $cloud = null) {
        global $wpdb;

        $manifest      = $validation['manifest'];
        $is_cloud      = is_array($cloud) && !empty($cloud['id']);
        $action        = admin_url('admin-post.php');
        $nonce_action  = $is_cloud ? 'odr_cloud_restore_execute_' . $cloud['id'] : 'odr_restore_execute_' . $file;
        $mode          = $manifest['backup_mode'] ?? 'full';
        $backup_url    = isset($manifest['site_url']) ? untrailingslashit((string) $manifest['site_url']) : '';
        $target_url    = untrailingslashit(home_url('/'));
        $backup_host   = $backup_url ? strtolower((string) wp_parse_url($backup_url, PHP_URL_HOST)) : '';
        $target_host   = strtolower((string) wp_parse_url($target_url, PHP_URL_HOST));
        $source_prefix = isset($manifest['table_prefix']) ? (string) $manifest['table_prefix'] : '';
        $prefix_diff   = ($source_prefix !== '' && $source_prefix !== $wpdb->prefix);
        $domain_diff   = ($backup_url !== '' && $backup_url !== $target_url);
        ?>
        <div class="wrap odr-wrap" style="max-width:920px;">
            <h1>Prepare Full Restore — Opinikoe Disaster Recovery</h1>

            <div class="odr-alert odr-alert-warning">
                <strong>This action will modify the live WordPress site.</strong><br>
                Opinikoe Disaster Recovery will first create a <strong>pre-restore snapshot</strong>. Only after the snapshot succeeds will it restore the database and/or <code>wp-content</code>. If any step or health check fails, automatic rollback is triggered.
            </div>

            <table class="widefat striped" style="max-width:780px;margin:16px 0;">
                <tbody>
                    <tr><th>Backup Package</th><td><code><?php echo esc_html($file); ?></code></td></tr>
                    <tr><th>Source</th><td><?php echo $is_cloud ? '☁ Google Drive' : '💾 Local Hosting'; ?></td></tr>
                    <tr><th>Backup Mode</th><td><strong><?php echo esc_html(strtoupper($mode)); ?></strong></td></tr>
                    <tr><th>Size</th><td><?php echo esc_html(size_format($validation['size'])); ?></td></tr>
                    <tr><th>SHA-256</th><td><code style="font-size:11px;"><?php echo esc_html($validation['sha256'] ?: 'N/A'); ?></code></td></tr>
                    <tr><th>Backup URL</th><td><?php echo esc_html($backup_url ?: 'Unknown'); ?></td></tr>
                    <tr><th>Target URL</th><td><?php echo esc_html($target_url); ?></td></tr>
                    <tr><th>Table Prefix</th><td>Backup: <code><?php echo esc_html($source_prefix ?: 'Unknown'); ?></code> → Target: <code><?php echo esc_html($wpdb->prefix); ?></code></td></tr>
                    <tr><th>Components</th><td>
                        <?php echo $validation['has_manifest'] ? '✓ manifest.json &nbsp;' : '✗ manifest.json &nbsp;'; ?>
                        <?php echo $validation['has_database'] ? '✓ database.sql &nbsp;' : '— database.sql &nbsp;'; ?>
                        <?php echo $validation['has_content'] ? '✓ wp-content/' : '— wp-content/'; ?>
                    </td></tr>
                </tbody>
            </table>

            <form method="post" action="<?php echo esc_url($action); ?>" style="margin-top:20px;">
                <?php wp_nonce_field($nonce_action); ?>
                <input type="hidden" name="action" value="<?php echo $is_cloud ? 'odr_cloud_restore_execute' : 'odr_restore_execute'; ?>">
                <input type="hidden" name="file" value="<?php echo esc_attr($file); ?>">
                <?php if ($is_cloud): ?>
                    <input type="hidden" name="file_id" value="<?php echo esc_attr($cloud['id']); ?>">
                    <?php if (!empty($cloud['staging_token'])): ?>
                        <input type="hidden" name="staging_token" value="<?php echo esc_attr($cloud['staging_token']); ?>">
                    <?php endif; ?>
                <?php endif; ?>

                <?php if ($domain_diff || $prefix_diff): ?>
                    <div class="odr-alert odr-alert-info" style="max-width:780px;">
                        <label>
                            <input type="checkbox" name="allow_migration" value="1" checked>
                            <strong>Enable Migration Mode</strong> —
                            <?php if ($domain_diff): ?>
                                Automatically search &amp; replace <code><?php echo esc_html($backup_url); ?></code> → <code><?php echo esc_html($target_url); ?></code> (serialized-safe).
                            <?php endif; ?>
                            <?php if ($prefix_diff): ?>
                                Remap table prefix <code><?php echo esc_html($source_prefix); ?></code> → <code><?php echo esc_html($wpdb->prefix); ?></code>.
                            <?php endif; ?>
                        </label>
                    </div>
                <?php endif; ?>

                <p><strong>Protected:</strong> <code>opinikoe-disaster-recovery</code> and <code>odr-backups</code> remain untouched during restore.</p>

                <p style="margin-top:16px;">
                    <button class="button button-primary button-hero" onclick="return confirm('Create a pre-restore snapshot and restore this backup? The live site will be replaced after the snapshot succeeds.');">
                        Create Snapshot &amp; Start Restore
                    </button>
                    <a class="button button-secondary" href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite')); ?>">Cancel</a>
                </p>
            </form>
        </div>
        <?php
    }

    private static function render_result($result, $file) {
        $ok    = !empty($result['ok']);
        $title = $ok ? 'Restore Completed' : 'Restore Failed';
        $color = $ok ? '#008a20' : '#b32d2e';
        ?>
        <div class="wrap odr-wrap" style="max-width:900px;">
            <h1><?php echo esc_html($title); ?></h1>
            <p><strong>Backup:</strong> <code><?php echo esc_html($file); ?></code></p>
            <p><strong>Status:</strong> <span style="color:<?php echo esc_attr($color); ?>;font-weight:600;"><?php echo $ok ? '✓ PASS' : '✗ FAILED'; ?></span></p>
            <?php if (!empty($result['snapshot'])): ?>
                <p><strong>Pre-restore snapshot:</strong> <code><?php echo esc_html($result['snapshot']); ?></code></p>
            <?php endif; ?>
            <p><strong>Details:</strong> <?php echo esc_html($result['message'] ?? ''); ?></p>
            <?php if (!empty($result['rollback'])): ?>
                <p style="color:#008a20;"><strong>Rollback:</strong> ✓ Previous site state restored and health check passed.</p>
            <?php elseif (isset($result['rollback']) && !$result['rollback'] && !$ok && !empty($result['snapshot'])): ?>
                <p style="color:#b32d2e;"><strong>Rollback:</strong> Could not be confirmed automatically. Verify the snapshot before using the site.</p>
            <?php endif; ?>

            <?php if (!empty($result['health']['ok'])): ?>
                <h2>Post-Restore Health Check</h2>
                <ul>
                    <li>Database connection ✓</li>
                    <li>wp-content directory ✓</li>
                    <li>Active theme ✓</li>
                    <li>WordPress URL options ✓</li>
                </ul>
            <?php endif; ?>

            <p><a class="button button-primary" href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite')); ?>">Return to Dashboard</a></p>
        </div>
        <?php
    }
}
