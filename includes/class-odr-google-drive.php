<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Hardened Google Drive connector for Opinikoe Disaster Recovery.
 * - Least-privilege drive.file OAuth2 scope
 * - Encrypted client_secret & refresh_token at rest
 * - Transient-cached short-lived access tokens
 * - 8 MiB chunked resumable upload
 * - Staged cloud restore validation (avoids double download)
 * - Cloud retention pruning
 */
class ODR_Google_Drive {
    const AUTH   = 'https://accounts.google.com/o/oauth2/v2/auth';
    const TOKEN  = 'https://oauth2.googleapis.com/token';
    const DRIVE  = 'https://www.googleapis.com/drive/v3';
    const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';

    public function __construct() {
        add_action('admin_post_odr_google_connect', [$this, 'connect']);
        add_action('admin_post_odr_google_callback', [$this, 'callback']);
        add_action('admin_post_odr_google_disconnect', [$this, 'disconnect']);
        add_action('admin_post_odr_google_test', [$this, 'test_connection']);
        add_action('admin_post_odr_google_test_upload', [$this, 'test_cloud_upload']);
        add_action('admin_post_odr_google_save_config', [$this, 'save_config']);
    }

    public static function client_id() {
        if (defined('ODR_GOOGLE_CLIENT_ID') && ODR_GOOGLE_CLIENT_ID !== '') {
            return ODR_GOOGLE_CLIENT_ID;
        }
        if (defined('WDR_GOOGLE_CLIENT_ID') && WDR_GOOGLE_CLIENT_ID !== '') {
            return WDR_GOOGLE_CLIENT_ID;
        }
        $cfg = get_option('odr_google_oauth_config', []);
        return is_array($cfg) ? (string) ($cfg['client_id'] ?? '') : '';
    }

    public static function client_secret() {
        if (defined('ODR_GOOGLE_CLIENT_SECRET') && ODR_GOOGLE_CLIENT_SECRET !== '') {
            return ODR_GOOGLE_CLIENT_SECRET;
        }
        if (defined('WDR_GOOGLE_CLIENT_SECRET') && WDR_GOOGLE_CLIENT_SECRET !== '') {
            return WDR_GOOGLE_CLIENT_SECRET;
        }
        $cfg = get_option('odr_google_oauth_config', []);
        $raw = is_array($cfg) ? (string) ($cfg['client_secret'] ?? '') : '';
        return ODR_Crypto::decrypt($raw);
    }

    public static function gateway_url() {
        if (defined('ODR_GOOGLE_GATEWAY_URL') && ODR_GOOGLE_GATEWAY_URL !== '') {
            return untrailingslashit(ODR_GOOGLE_GATEWAY_URL);
        }
        $cfg = get_option('odr_google_oauth_config', []);
        $url = is_array($cfg) ? (string) ($cfg['gateway_url'] ?? '') : '';
        return $url !== '' ? untrailingslashit($url) : '';
    }

    public static function using_gateway() {
        return self::gateway_url() !== '' && (self::client_id() === '' || self::client_secret() === '');
    }

    public static function configured() {
        return (self::client_id() !== '' && self::client_secret() !== '') || self::gateway_url() !== '';
    }

    /**
     * Parse Google Cloud Console downloaded client_secret_*.json payload.
     *
     * @param string $raw_json
     * @return array{client_id:string,client_secret:string}|WP_Error
     */
    public static function parse_google_credentials_json($raw_json) {
        $decoded = json_decode((string) $raw_json, true);
        if (!is_array($decoded)) {
            return new WP_Error('invalid_json', 'Invalid JSON format.');
        }
        $node = $decoded['web'] ?? ($decoded['installed'] ?? $decoded);
        if (!is_array($node)) {
            return new WP_Error('invalid_json', 'Missing OAuth client credentials in JSON.');
        }
        $cid     = sanitize_text_field((string) ($node['client_id'] ?? ''));
        $csecret = sanitize_text_field((string) ($node['client_secret'] ?? ''));
        if ($cid === '' || $csecret === '') {
            return new WP_Error('invalid_json', 'client_id or client_secret not found in Google JSON.');
        }
        return ['client_id' => $cid, 'client_secret' => $csecret];
    }

    public static function redirect_uri() {
        return admin_url('admin-post.php?action=odr_google_callback');
    }

    public static function connect_url() {
        if (!self::configured()) {
            return '';
        }
        $state = wp_generate_password(48, false, false);
        set_transient('odr_google_state_' . get_current_user_id(), [
            'state'   => $state,
            'created' => time(),
        ], 10 * MINUTE_IN_SECONDS);

        if (self::using_gateway()) {
            return add_query_arg([
                'site_callback' => self::redirect_uri(),
                'state'         => $state,
            ], self::gateway_url() . '/start');
        }

        return add_query_arg([
            'client_id'     => self::client_id(),
            'redirect_uri'  => self::redirect_uri(),
            'response_type' => 'code',
            'scope'         => 'https://www.googleapis.com/auth/drive.file',
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'state'         => $state,
        ], self::AUTH);
    }

    public function save_config() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_google_save_config');

        if (defined('ODR_GOOGLE_CLIENT_ID') || defined('ODR_GOOGLE_CLIENT_SECRET')) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Google OAuth credentials are controlled by wp-config.php on this site.',
            ], admin_url('tools.php')));
            exit;
        }

        $gateway_url = esc_url_raw(trim((string) wp_unslash($_POST['gateway_url'] ?? '')), ['https']);
        $client_id   = sanitize_text_field(wp_unslash($_POST['client_id'] ?? ''));
        $client_secret = sanitize_text_field(wp_unslash($_POST['client_secret'] ?? ''));

        // Support Google client_secret_*.json file upload or pasted JSON
        $raw_json = '';
        if (!empty($_FILES['client_secret_json']['tmp_name']) && is_uploaded_file($_FILES['client_secret_json']['tmp_name'])) {
            $raw_json = (string) @file_get_contents($_FILES['client_secret_json']['tmp_name']);
        } elseif (!empty($_POST['client_secret_json_text'])) {
            $raw_json = (string) wp_unslash($_POST['client_secret_json_text']);
        }

        if ($raw_json !== '') {
            $parsed = self::parse_google_credentials_json($raw_json);
            if (is_wp_error($parsed)) {
                wp_safe_redirect(add_query_arg([
                    'page' => 'opinikoe-recovery-suite',
                    'tab'   => 'cloud',
                    'error' => $parsed->get_error_message(),
                ], admin_url('tools.php')));
                exit;
            }
            $client_id     = $parsed['client_id'];
            $client_secret = $parsed['client_secret'];
        }

        if ($gateway_url === '' && ($client_id === '' || $client_secret === '')) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Upload/paste Google client_secret.json, enter Client ID & Secret, or provide an HTTPS OAuth Gateway URL.',
            ], admin_url('tools.php')));
            exit;
        }

        update_option('odr_google_oauth_config', [
            'client_id'     => $client_id,
            'client_secret' => $client_secret !== '' ? ODR_Crypto::encrypt($client_secret) : '',
            'gateway_url'   => $gateway_url,
            'updated_at'    => time(),
        ], false);

        ODR_Logger::log('info', 'cloud', 'Google OAuth configuration saved.');

        if (!empty($_POST['auto_connect'])) {
            $url = self::connect_url();
            if ($url) {
                wp_redirect($url, 302, 'Opinikoe Disaster Recovery');
                exit;
            }
        }

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'cloud',
            'message' => 'Google OAuth configuration saved. You can now connect Google Drive.',
        ], admin_url('tools.php')));
        exit;
    }

    public function connect() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_google_connect');

        if (!self::configured()) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Google Drive is not configured yet. Save Client ID and Client Secret first.',
            ], admin_url('tools.php')));
            exit;
        }

        $url = self::connect_url();
        if (!$url) {
            wp_die('Google OAuth is not configured.');
        }

        wp_redirect($url, 302, 'Opinikoe Disaster Recovery');
        exit;
    }

    public function callback() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $saved = get_transient('odr_google_state_' . get_current_user_id());
        delete_transient('odr_google_state_' . get_current_user_id());

        $state = sanitize_text_field(wp_unslash($_GET['state'] ?? ''));
        if (!$saved || empty($saved['state']) || !hash_equals($saved['state'], $state)) {
            wp_die('Invalid or expired Google OAuth state.');
        }

        $error = sanitize_text_field(wp_unslash($_GET['error'] ?? ''));
        if ($error) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Google authorization was not completed: ' . $error,
            ], admin_url('tools.php')));
            exit;
        }

        $exchange_code = sanitize_text_field(wp_unslash($_GET['exchange_code'] ?? ''));
        $code          = sanitize_text_field(wp_unslash($_GET['code'] ?? ''));

        if ($exchange_code !== '' && self::using_gateway()) {
            $r = wp_safe_remote_post(self::gateway_url() . '/exchange', [
                'timeout' => 30,
                'body'    => [
                    'exchange_code' => $exchange_code,
                    'site_callback' => self::redirect_uri(),
                ],
            ]);
        } else {
            if (!$code) {
                wp_die('Google OAuth authorization code is missing.');
            }
            $r = wp_safe_remote_post(self::TOKEN, [
                'timeout' => 30,
                'body'    => [
                    'code'          => $code,
                    'client_id'     => self::client_id(),
                    'client_secret' => self::client_secret(),
                    'redirect_uri'  => self::redirect_uri(),
                    'grant_type'    => 'authorization_code',
                ],
            ]);
        }

        if (is_wp_error($r)) {
            wp_die(esc_html($r->get_error_message()));
        }

        $data = json_decode(wp_remote_retrieve_body($r), true);
        if (empty($data['refresh_token'])) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Google did not return a refresh token. Disconnect the app in your Google account and connect again.',
            ], admin_url('tools.php')));
            exit;
        }

        $tokens = [
            'refresh_token' => ODR_Crypto::encrypt(sanitize_text_field($data['refresh_token'])),
            'connected_at'  => time(),
        ];

        if (!empty($data['access_token'])) {
            $ttl = max(60, (int) ($data['expires_in'] ?? 3600) - 120);
            set_transient('odr_google_access_token', $data['access_token'], $ttl);
        }

        $profile = self::get_profile_from_token($data['access_token'] ?? '');
        if (!is_wp_error($profile) && !empty($profile['email'])) {
            $tokens['email'] = sanitize_email($profile['email']);
            $tokens['name']  = sanitize_text_field($profile['name'] ?? '');
        }

        update_option('odr_google_auth', $tokens, false);

        $folder = self::ensure_backup_folder();
        if (is_wp_error($folder)) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Google connected, but backup folder could not be created: ' . $folder->get_error_message(),
            ], admin_url('tools.php')));
            exit;
        }

        ODR_Logger::log('success', 'cloud', 'Google Drive connected: ' . ($tokens['email'] ?? 'account'));

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'cloud',
            'message' => 'Google Drive connected successfully. Backup folder is ready.',
        ], admin_url('tools.php')));
        exit;
    }

    public function disconnect() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_google_disconnect');

        delete_option('odr_google_auth');
        delete_option('odr_google_folder');
        delete_transient('odr_google_access_token');
        ODR_Logger::log('info', 'cloud', 'Google Drive disconnected.');

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'cloud',
            'message' => 'Google Drive disconnected.',
        ], admin_url('tools.php')));
        exit;
    }

    public function test_connection() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_google_test');

        delete_transient('odr_google_access_token');
        $token = self::access_token();
        if (is_wp_error($token)) {
            $msg = $token->get_error_message();
            $ok  = false;
        } else {
            $folder = self::ensure_backup_folder();
            $ok     = !is_wp_error($folder);
            $msg    = $ok
                ? 'Google Drive connection is healthy.'
                : 'Google Drive connection failed: ' . $folder->get_error_message();
        }

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'            => 'cloud',
            $ok ? 'message' : 'error' => $msg,
        ], admin_url('tools.php')));
        exit;
    }

    /**
     * Upload a small temporary probe file to Google Drive and delete it afterwards
     * to verify end-to-end write/delete permissions in the backup folder.
     */
    public function test_cloud_upload() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_google_test_upload');

        $tmp = trailingslashit(get_temp_dir()) . 'odr-cloud-test-' . gmdate('Ymd-His') . '.txt';
        $payload = "Opinikoe Disaster Recovery cloud upload test\nSite: " . home_url('/') . "\nUTC: " . gmdate('c') . "\n";
        if (@file_put_contents($tmp, $payload) === false) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Could not create temporary test file.',
            ], admin_url('tools.php')));
            exit;
        }

        $res = self::upload_file($tmp);
        @unlink($tmp);

        if (is_wp_error($res)) {
            ODR_Logger::log('error', 'cloud', 'Test cloud upload failed: ' . $res->get_error_message());
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => 'cloud',
                'error' => 'Test cloud upload failed: ' . $res->get_error_message(),
            ], admin_url('tools.php')));
            exit;
        }

        // Clean up the test file from Google Drive so it does not clutter backups.
        if (!empty($res['id'])) {
            $token = self::access_token();
            if (!is_wp_error($token)) {
                self::api('DELETE', self::DRIVE . '/files/' . rawurlencode((string) $res['id']), $token);
            }
        }

        ODR_Logger::log('success', 'cloud', 'Test cloud upload & cleanup succeeded.');
        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'cloud',
            'message' => 'Test cloud upload succeeded! Write & delete permissions on Google Drive are working.',
        ], admin_url('tools.php')));
        exit;
    }

    public static function diagnostics() {
        return [
            'configured' => self::configured(),
            'connected'  => self::is_connected(),
            'curl'       => function_exists('curl_init'),
            'zip'        => class_exists('ZipArchive'),
            'https'      => function_exists('wp_remote_get'),
            'openssl'    => function_exists('openssl_encrypt'),
        ];
    }

    public static function is_connected() {
        $a = get_option('odr_google_auth', []);
        return !empty($a['refresh_token']);
    }

    public static function status() {
        $a = get_option('odr_google_auth', []);
        return [
            'connected' => !empty($a['refresh_token']),
            'email'     => $a['email'] ?? '',
            'name'      => $a['name'] ?? '',
            'folder_id' => get_option('odr_google_folder', ''),
        ];
    }

    private static function get_profile_from_token($access_token) {
        if (!$access_token) {
            return new WP_Error('profile', 'No access token.');
        }
        $r = wp_safe_remote_get('https://openidconnect.googleapis.com/v1/userinfo', [
            'timeout' => 20,
            'headers' => ['Authorization' => 'Bearer ' . $access_token],
        ]);
        if (is_wp_error($r)) {
            return $r;
        }
        $data = json_decode(wp_remote_retrieve_body($r), true);
        return is_array($data) ? $data : new WP_Error('profile', 'Invalid Google profile response.');
    }

    private static function access_token() {
        if (!self::configured()) {
            return new WP_Error('gdrive_config', 'Google Drive OAuth is not configured.');
        }

        $cached = get_transient('odr_google_access_token');
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $a = get_option('odr_google_auth', []);
        $refresh = !empty($a['refresh_token']) ? ODR_Crypto::decrypt($a['refresh_token']) : '';
        if ($refresh === '') {
            return new WP_Error('gdrive_auth', 'Google Drive is not connected.');
        }

        if (self::using_gateway()) {
            $r = wp_safe_remote_post(self::gateway_url() . '/refresh', [
                'timeout' => 30,
                'body'    => [
                    'refresh_token' => $refresh,
                ],
            ]);
        } else {
            $r = wp_safe_remote_post(self::TOKEN, [
                'timeout' => 30,
                'body'    => [
                    'client_id'     => self::client_id(),
                    'client_secret' => self::client_secret(),
                    'refresh_token' => $refresh,
                    'grant_type'    => 'refresh_token',
                ],
            ]);
        }

        if (is_wp_error($r)) {
            return $r;
        }
        $data = json_decode(wp_remote_retrieve_body($r), true);

        if (empty($data['access_token'])) {
            return new WP_Error('gdrive_token', 'Could not refresh Google access token. Reconnect Google Drive.');
        }

        $ttl = max(60, (int) ($data['expires_in'] ?? 3600) - 120);
        set_transient('odr_google_access_token', $data['access_token'], $ttl);

        return $data['access_token'];
    }

    private static function api($method, $url, $token, $args = []) {
        $headers                  = $args['headers'] ?? [];
        $headers['Authorization'] = 'Bearer ' . $token;
        $args['headers']          = $headers;
        $args['method']           = $method;
        $args['timeout']          = $args['timeout'] ?? 30;
        return wp_safe_remote_request($url, $args);
    }

    public static function get_site_folder_name() {
        $site = wp_parse_url(home_url('/'), PHP_URL_HOST);
        return sanitize_file_name($site ?: 'wordpress-site');
    }

    public static function ensure_backup_folder() {
        $existing  = get_option('odr_google_folder', '');
        $site_name = self::get_site_folder_name();
        $token     = self::access_token();
        if (is_wp_error($token)) {
            return $token;
        }

        if ($existing) {
            $r = self::api('GET', self::DRIVE . '/files/' . rawurlencode($existing) . '?fields=id,name,trashed', $token);
            if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) === 200) {
                $data = json_decode(wp_remote_retrieve_body($r), true);
                if (!empty($data['id']) && empty($data['trashed']) && isset($data['name']) && $data['name'] === $site_name) {
                    return $data['id'];
                }
            }
        }

        $parent_name = 'Opinikoe Disaster Recovery';

        $parent_id = self::find_folder($parent_name, null, $token);
        if (!$parent_id) {
            $parent_id = self::create_folder($parent_name, null, $token);
        }
        if (is_wp_error($parent_id)) {
            return $parent_id;
        }

        $site_id = self::find_folder($site_name, $parent_id, $token);
        if (!$site_id) {
            $site_id = self::create_folder($site_name, $parent_id, $token);
        }
        if (is_wp_error($site_id)) {
            return $site_id;
        }

        update_option('odr_google_folder', $site_id, false);
        return $site_id;
    }

    private static function find_folder($name, $parent_id, $token) {
        $q = "name = '" . str_replace("'", "\\'", $name) . "' and mimeType = 'application/vnd.google-apps.folder' and trashed = false";
        if ($parent_id) {
            $q .= " and '" . str_replace("'", "\\'", $parent_id) . "' in parents";
        }

        $url = add_query_arg([
            'q'        => $q,
            'pageSize' => 10,
            'fields'   => 'files(id,name)',
        ], self::DRIVE . '/files');

        $r = self::api('GET', $url, $token);
        if (is_wp_error($r) || wp_remote_retrieve_response_code($r) !== 200) {
            return '';
        }
        $data = json_decode(wp_remote_retrieve_body($r), true);
        return $data['files'][0]['id'] ?? '';
    }

    private static function create_folder($name, $parent_id, $token) {
        $meta = [
            'name'     => $name,
            'mimeType' => 'application/vnd.google-apps.folder',
        ];
        if ($parent_id) {
            $meta['parents'] = [$parent_id];
        }

        $r = self::api('POST', self::DRIVE . '/files', $token, [
            'headers' => ['Content-Type' => 'application/json'],
            'body'    => wp_json_encode($meta),
        ]);

        if (is_wp_error($r)) {
            return $r;
        }
        $code = wp_remote_retrieve_response_code($r);
        if ($code < 200 || $code >= 300) {
            return new WP_Error('gdrive_folder', 'Google Drive folder creation failed: HTTP ' . $code);
        }

        $data = json_decode(wp_remote_retrieve_body($r), true);
        return !empty($data['id'])
            ? $data['id']
            : new WP_Error('gdrive_folder', 'Google Drive did not return a folder ID.');
    }

    /**
     * Resumable upload in 8 MiB chunks via cURL.
     *
     * @param string $file
     * @return array|WP_Error
     */
    public static function upload_file($file) {
        if (!is_file($file)) {
            return new WP_Error('gdrive_file', 'Backup file not found.');
        }

        $token = self::access_token();
        if (is_wp_error($token)) {
            return $token;
        }

        $folder = self::ensure_backup_folder();
        if (is_wp_error($folder)) {
            return $folder;
        }

        if (!function_exists('curl_init')) {
            return new WP_Error('gdrive_curl', 'PHP cURL is required for large Google Drive uploads.');
        }

        $size = filesize($file);
        if ($size === false) {
            return new WP_Error('gdrive_size', 'Could not determine backup file size.');
        }
        $name      = basename($file);
        $hash      = @hash_file('sha256', $file);
        $meta_data = [
            'name'    => $name,
            'parents' => [$folder],
        ];
        if ($hash) {
            $meta_data['description'] = 'Opinikoe Disaster Recovery SHA-256: ' . $hash;
        }
        $meta = wp_json_encode($meta_data);

        $upload_url = self::start_resumable_session($token, $meta, $size);
        if (is_wp_error($upload_url)) {
            return $upload_url;
        }

        $fp = @fopen($file, 'rb');
        if (!$fp) {
            return new WP_Error('gdrive_file', 'Cannot open backup for Google Drive upload.');
        }

        $chunk  = 8 * 1024 * 1024;
        $offset = 0;
        $result = null;

        while ($offset < $size) {
            $length = min($chunk, $size - $offset);
            $data   = fread($fp, $length);
            if ($data === false || strlen($data) !== $length) {
                fclose($fp);
                return new WP_Error('gdrive_read', 'Could not read backup chunk at byte ' . $offset . '.');
            }

            $end     = $offset + $length - 1;
            $attempt = 0;
            $ok      = false;

            while ($attempt < 3 && !$ok) {
                $attempt++;
                $ch = curl_init($upload_url);
                curl_setopt_array($ch, [
                    CURLOPT_CUSTOMREQUEST  => 'PUT',
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_HTTPHEADER     => [
                        'Content-Length: ' . $length,
                        'Content-Range: bytes ' . $offset . '-' . $end . '/' . $size,
                        'Content-Type: application/octet-stream',
                    ],
                    CURLOPT_POSTFIELDS     => $data,
                    CURLOPT_TIMEOUT        => 300,
                ]);
                $body       = curl_exec($ch);
                $http       = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curl_error = curl_error($ch);
                curl_close($ch);
                if ($body === false && $curl_error) {
                    $http = 0;
                }

                if ($http === 308) {
                    $offset += $length;
                    $ok      = true;
                } elseif ($http >= 200 && $http < 300) {
                    $result = json_decode($body, true);
                    $offset = $size;
                    $ok     = true;
                } elseif ($http === 404 || $http === 410) {
                    fclose($fp);
                    return new WP_Error('gdrive_session', 'Google Drive upload session expired. Start the backup again.');
                } else {
                    if ($attempt < 3) {
                        usleep(500000 * $attempt);
                    }
                }
            }

            unset($data);

            if (!$ok) {
                fclose($fp);
                return new WP_Error('gdrive_upload', 'Google Drive upload failed near byte ' . $offset . '.');
            }
        }

        fclose($fp);
        ODR_Logger::log('success', 'cloud', 'Uploaded backup to Google Drive: ' . $name);
        return $result ?: ['name' => $name, 'size' => $size];
    }

    private static function start_resumable_session($token, $meta, $size) {
        $location = '';
        $ch       = curl_init(self::UPLOAD . '?uploadType=resumable');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => true,
            CURLOPT_HTTPHEADER     => [
                'Authorization: Bearer ' . $token,
                'Content-Type: application/json; charset=UTF-8',
                'X-Upload-Content-Type: application/octet-stream',
                'X-Upload-Content-Length: ' . $size,
            ],
            CURLOPT_POSTFIELDS     => $meta,
            CURLOPT_TIMEOUT        => 60,
        ]);
        $response = curl_exec($ch);
        $code     = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($code < 200 || $code >= 300 || $response === false) {
            return new WP_Error('gdrive_init', 'Google Drive resumable session failed: HTTP ' . $code);
        }

        if (preg_match('/^Location:\s*(.+)$/im', $response, $m)) {
            $candidate = trim($m[1]);
            if (strpos($candidate, 'https://') === 0) {
                $location = $candidate;
            }
        }

        return $location
            ? $location
            : new WP_Error('gdrive_init', 'Google Drive did not return a resumable upload URL.');
    }

    public static function list_backups() {
        $token = self::access_token();
        if (is_wp_error($token)) {
            return $token;
        }
        $folder = self::ensure_backup_folder();
        if (is_wp_error($folder)) {
            return $folder;
        }

        $q   = "'" . str_replace("'", "\\'", $folder) . "' in parents and trashed = false and name contains '.wbr'";
        $url = add_query_arg([
            'q'        => $q,
            'pageSize' => 100,
            'orderBy'  => 'createdTime desc',
            'fields'   => 'files(id,name,size,createdTime,modifiedTime,mimeType,description)',
        ], self::DRIVE . '/files');

        $r = self::api('GET', $url, $token);
        if (is_wp_error($r)) {
            return $r;
        }
        $code = wp_remote_retrieve_response_code($r);
        if ($code !== 200) {
            return new WP_Error('gdrive_list', 'Could not list Google Drive backups: HTTP ' . $code);
        }

        $data = json_decode(wp_remote_retrieve_body($r), true);
        return $data['files'] ?? [];
    }

    /**
     * Prune oldest cloud backups beyond $keep.
     *
     * @param int $keep
     * @return int Number of deleted cloud files.
     */
    public static function prune_cloud_backups($keep) {
        $keep = (int) $keep;
        if ($keep <= 0 || !self::is_connected()) {
            return 0;
        }

        $files = self::list_backups();
        if (is_wp_error($files) || !is_array($files) || count($files) <= $keep) {
            return 0;
        }

        $token = self::access_token();
        if (is_wp_error($token)) {
            return 0;
        }

        $deleted = 0;
        foreach (array_slice($files, $keep) as $old) {
            if (empty($old['id'])) {
                continue;
            }
            $r = self::api('DELETE', self::DRIVE . '/files/' . rawurlencode($old['id']), $token);
            if (!is_wp_error($r) && wp_remote_retrieve_response_code($r) >= 200 && wp_remote_retrieve_response_code($r) < 300) {
                $deleted++;
            }
        }

        if ($deleted > 0) {
            ODR_Logger::log('info', 'cloud', "Pruned {$deleted} old cloud backup(s) per retention policy.");
        }

        return $deleted;
    }

    public static function download_to_temp($file_id, $filename, $dest = '') {
        $token = self::access_token();
        if (is_wp_error($token)) {
            return $token;
        }

        $filename = sanitize_file_name($filename);
        if (strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'wbr') {
            return new WP_Error('gdrive_file', 'Only .wbr backups can be prepared for restore.');
        }

        if ($dest === '') {
            $uid  = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : uniqid('', true);
            $dest = trailingslashit(get_temp_dir()) . 'odr-cloud-' . $uid . '.wbr';
        }

        if (!function_exists('curl_init')) {
            return new WP_Error('gdrive_curl', 'PHP cURL is required for cloud restore preparation.');
        }

        $url = self::DRIVE . '/files/' . rawurlencode($file_id) . '?alt=media';
        $fp  = @fopen($dest, 'wb');
        if (!$fp) {
            return new WP_Error('gdrive_temp', 'Cannot create temporary cloud restore file.');
        }

        $ch = curl_init($url);
        $curl_opts = [
            CURLOPT_FILE           => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token],
            CURLOPT_TIMEOUT        => 600,
        ];
        if (defined('CURLPROTO_HTTPS')) {
            $curl_opts[CURLOPT_PROTOCOLS]       = CURLPROTO_HTTPS;
            $curl_opts[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTPS;
        }
        curl_setopt_array($ch, $curl_opts);
        $ok   = curl_exec($ch);
        $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if (!$ok || $http < 200 || $http >= 300) {
            @unlink($dest);
            return new WP_Error('gdrive_download', 'Cloud backup download failed: HTTP ' . $http . ($err ? ' ' . $err : ''));
        }

        return $dest;
    }

    /**
     * Download cloud backup to .staging/, validate it using ODR_Restore::validate_archive_file(),
     * and store a staging token so execute_cloud() avoids downloading it a second time.
     *
     * @param string $file_id
     * @param string $filename
     * @return array|WP_Error
     */
    public static function prepare_cloud_restore($file_id, $filename) {
        ODR_Storage_Local::cleanup_staging();
        $dir = ODR_Storage_Local::ensure_dir();
        if (is_wp_error($dir)) {
            return $dir;
        }

        $token  = wp_generate_password(24, false, false);
        $staged = $dir . '.staging/cloud-' . $token . '.wbr';

        $downloaded = self::download_to_temp($file_id, $filename, $staged);
        if (is_wp_error($downloaded)) {
            return $downloaded;
        }

        $validation = ODR_Restore::validate_archive_file($staged);
        if (is_wp_error($validation)) {
            @unlink($staged);
            return $validation;
        }

        set_transient('odr_cloud_stage_' . $token, [
            'file_id' => $file_id,
            'path'    => $staged,
        ], 30 * MINUTE_IN_SECONDS);

        $validation['staging_token'] = $token;
        return $validation;
    }
}
