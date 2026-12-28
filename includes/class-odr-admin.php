<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Tabbed Admin UI & action handlers for Opinikoe Disaster Recovery.
 */
class ODR_Admin {
    public function __construct() {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_assets']);
        add_action('admin_notices', [$this, 'notice']);

        add_action('admin_post_odr_settings', [$this, 'save_settings']);
        add_action('admin_post_odr_schedule_save', [$this, 'save_schedule']);
        add_action('admin_post_odr_backup_settings_save', [$this, 'save_backup_settings']);
        add_action('admin_post_odr_backup', [$this, 'backup']);
        add_action('admin_post_odr_upload', [$this, 'upload']);
        add_action('admin_post_odr_delete', [$this, 'delete']);
        add_action('admin_post_odr_cloud_restore', [$this, 'cloud_restore']);
        add_action('admin_post_odr_clear_logs', [$this, 'clear_logs']);
        add_action('admin_post_odr_migrate_legacy_dirs', [$this, 'migrate_legacy_dirs']);
    }

    public static function activate() {
        ODR_Storage_Local::ensure_dir();
        $sched = ODR_Scheduler::get_settings();
        if (!empty($sched['enabled'])) {
            ODR_Scheduler::sync_cron($sched);
        }
    }

    public function menu() {
        add_management_page(
            'Opinikoe Recovery & Media Suite',
            'Opinikoe Recovery Suite',
            'manage_options',
            'opinikoe-recovery-suite',
            [$this, 'page']
        );
    }

    public function enqueue_assets($hook) {
        if ($hook !== 'tools_page_opinikoe-recovery-suite') {
            return;
        }
        wp_enqueue_style('odr-admin', ORMS_URL . 'assets/css/admin.css', [], ORMS_VERSION);
        wp_enqueue_script('odr-admin', ORMS_URL . 'assets/js/admin.js', ['jquery'], ORMS_VERSION, true);
        wp_localize_script(
            'odr-admin',
            'opinikoeMM',
            [
                'ajaxUrl' => admin_url('admin-ajax.php'),
                'nonce'   => wp_create_nonce('opinikoe_mm_nonce'),
                'i18n'    => [
                    'scanningIndex'  => __('Membangun indeks referensi database...', 'opinikoe-recovery-media-suite'),
                    'scanningBatch'  => __('Memindai media...', 'opinikoe-recovery-media-suite'),
                    'scanDone'       => __('Audit selesai.', 'opinikoe-recovery-media-suite'),
                    'confirmDelete'  => __('Yakin ingin menghapus permanen gambar ini dari server dan Media Library? Disarankan buat Backup ZIP terlebih dahulu.', 'opinikoe-recovery-media-suite'),
                    'confirmRestore' => __('Mulai proses Restore dari file ZIP backup?', 'opinikoe-recovery-media-suite'),
                    'regenRunning'   => __('Me-regenerate thumbnail...', 'opinikoe-recovery-media-suite'),
                    'regenDone'      => __('Regenerate Thumbnails selesai.', 'opinikoe-recovery-media-suite'),
                    'noSelection'    => __('Pilih minimal satu gambar terlebih dahulu.', 'opinikoe-recovery-media-suite'),
                    'errorGeneric'   => __('Terjadi kesalahan saat memproses permintaan.', 'opinikoe-recovery-media-suite'),
                ],
            ]
        );
    }

    public function notice() {
        if (!isset($_GET['page']) || $_GET['page'] !== 'opinikoe-recovery-suite') {
            return;
        }
        if (!empty($_GET['message'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(wp_unslash($_GET['message'])) . '</p></div>';
        }
        if (!empty($_GET['error'])) {
            echo '<div class="notice notice-error is-dismissible"><p>' . esc_html(wp_unslash($_GET['error'])) . '</p></div>';
        }

        $legacy = ODR_Storage_Local::detect_legacy_webroot_dirs();
        if (!empty($legacy)) {
            $names = implode(', ', array_map(static function ($k) { return 'uploads/' . $k; }, array_keys($legacy)));
            ?>
            <div class="notice notice-error">
                <p>
                    <strong>PERINGATAN KEAMANAN KRITIS:</strong> Folder backup lama di dalam webroot masih ditemukan (<code><?php echo esc_html($names); ?></code>).
                    Pada server LiteSpeed/Nginx, <code>.htaccess</code> bisa diabaikan sehingga file <code>.wbr</code>/<code>.zip</code> dapat diunduh publik (HTTP 200).
                </p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-bottom:8px;">
                    <?php wp_nonce_field('odr_migrate_legacy_dirs'); ?>
                    <input type="hidden" name="action" value="odr_migrate_legacy_dirs">
                    <button class="button button-primary">Pindahkan Backup ke Luar Webroot &amp; Hapus Folder Lama</button>
                </form>
            </div>
            <?php
        }

        $probe = ODR_Storage_Local::probe_public_exposure();
        if (!empty($probe['exposed'])) {
            ?>
            <div class="notice notice-error">
                <p>
                    <strong>PERINGATAN KEAMANAN:</strong> Direktori backup aktif (<code><?php echo esc_html(odr_backup_dir()); ?></code>) masih berada di dalam webroot dan merespons <strong>HTTP 200</strong> (<code>.htaccess</code> tidak memblokir akses).
                    Pastikan parent folder webroot (<code><?php echo esc_html(dirname(rtrim(ABSPATH, '/\\'))); ?></code>) writable atau definisikan <code>ODR_BACKUP_DIR</code> di luar webroot pada <code>wp-config.php</code>, serta blokir akses lewat konfigurasi vhost LiteSpeed/Nginx.
                </p>
            </div>
            <?php
        }
    }

    public function page() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $tab = sanitize_key($_GET['tab'] ?? 'backups');
        if (!in_array($tab, ['backups', 'media', 'cloud', 'schedule', 'logs', 'diagnostics'], true)) {
            $tab = 'backups';
        }

        $subtab = sanitize_key($_GET['subtab'] ?? 'audit');

        $tabs = [
            'backups'     => 'Disaster Recovery (.wbr)',
            'media'       => 'Media Auditor & Backup',
            'cloud'       => 'Cloud & Storage',
            'schedule'    => 'Schedule & Exclusions',
            'logs'        => 'Activity Log',
            'diagnostics' => 'Diagnostics',
        ];
        ?>
        <div class="wrap odr-wrap">
            <div class="odr-header">
                <div>
                    <h1>Opinikoe Recovery &amp; Media Suite <span class="odr-badge">v<?php echo esc_html(ORMS_VERSION); ?></span></h1>
                    <p class="description">Unified WordPress Disaster Recovery (.wbr full/DB/files backup, Google Drive sync, protected restore) &amp; Media Auditor, Thumbnail Regenerator, and Partial Media Backup.</p>
                </div>
            </div>

            <nav class="nav-tab-wrapper odr-tabs">
                <?php foreach ($tabs as $slug => $label): ?>
                    <a href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite&tab=' . $slug)); ?>"
                       class="nav-tab <?php echo $tab === $slug ? 'nav-tab-active' : ''; ?>">
                        <?php echo esc_html($label); ?>
                    </a>
                <?php endforeach; ?>
            </nav>

            <div class="odr-tab-body">
                <?php
                switch ($tab) {
                    case 'media':
                        Opinikoe_MM_View::render($subtab);
                        break;
                    case 'cloud':
                        $this->render_cloud_tab();
                        break;
                    case 'schedule':
                        $this->render_schedule_tab();
                        break;
                    case 'logs':
                        $this->render_logs_tab();
                        break;
                    case 'diagnostics':
                        $this->render_diagnostics_tab();
                        break;
                    default:
                        $this->render_backups_tab();
                        break;
                }
                ?>
            </div>
        </div>
        <?php
    }

    private function render_backups_tab() {
        $files   = ODR_Storage_Local::list_backups();
        $storage = get_option('odr_storage', 'local');
        $b_cfg   = ODR_Backup::get_settings();
        ?>
        <div class="odr-alert odr-alert-info" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <div>
                <strong>Pre-Backup Tip:</strong> Media Library saat ini memiliki <strong><?php echo esc_html(number_format_i18n(Opinikoe_MM_Scanner::count_image_attachments())); ?></strong> gambar.
                Audit media tak terpakai terlebih dahulu agar ukuran Full Backup <code>.wbr</code> lebih hemat, atau gunakan restore media secara parsial.
            </div>
            <div style="display:flex;gap:8px;">
                <a class="button" href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite&tab=media&subtab=audit')); ?>">Audit Media</a>
                <a class="button" href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite&tab=media&subtab=backup')); ?>">Restore Media Parsial</a>
            </div>
        </div>
        <div class="odr-grid">
            <div class="odr-card">
                <h2>Create Backup</h2>
                <p>Destination: <strong><?php echo esc_html(strtoupper($storage)); ?></strong></p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('odr_backup'); ?>
                    <input type="hidden" name="action" value="odr_backup">
                    <p>
                        <label for="odr-backup-mode"><strong>Backup Scope:</strong></label><br>
                        <select id="odr-backup-mode" name="mode">
                            <option value="full" <?php selected($b_cfg['mode'], 'full'); ?>>Full (Database + wp-content)</option>
                            <option value="db" <?php selected($b_cfg['mode'], 'db'); ?>>Database Only</option>
                            <option value="files" <?php selected($b_cfg['mode'], 'files'); ?>>Files Only (wp-content)</option>
                        </select>
                    </p>
                    <p><button class="button button-primary button-large">Create Backup Now</button></p>
                </form>
            </div>

            <div class="odr-card">
                <h2>Upload Backup (.wbr)</h2>
                <p>Upload a <code>.wbr</code> package from your computer. It is validated for ZIP integrity and path safety before storage.</p>
                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('odr_upload'); ?>
                    <input type="hidden" name="action" value="odr_upload">
                    <p><input type="file" name="odr_file" accept=".wbr" required></p>
                    <p><button class="button">Upload &amp; Validate .wbr</button></p>
                </form>
            </div>
        </div>

        <div class="odr-card">
            <h2>Local Backup History</h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th>Backup</th>
                        <th>Type</th>
                        <th>Size</th>
                        <th>Integrity</th>
                        <th>Modified</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($files as $f): ?>
                    <tr>
                        <td><code><?php echo esc_html($f['name']); ?></code></td>
                        <td>
                            <?php if (!empty($f['is_snapshot'])): ?>
                                <span class="odr-pill odr-pill-warn">Pre-Restore Snapshot</span>
                            <?php else: ?>
                                <span class="odr-pill odr-pill-ok">Backup</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html(size_format($f['size'])); ?></td>
                        <td><?php echo !empty($f['has_sha256']) ? '✓ SHA-256' : '—'; ?></td>
                        <td><?php echo esc_html(date_i18n(get_option('date_format') . ' ' . get_option('time_format'), $f['mtime'])); ?></td>
                        <td>
                            <a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=odr_download&file=' . rawurlencode($f['name'])), 'odr_download_' . $f['name'])); ?>">Download</a>
                            <a class="button button-small button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=odr_restore&file=' . rawurlencode($f['name'])), 'odr_restore_' . $f['name'])); ?>">Restore</a>
                            <a class="button button-small" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=odr_delete&file=' . rawurlencode($f['name'])), 'odr_delete_' . $f['name'])); ?>" onclick="return confirm('Delete this backup and its checksum file?');">Delete</a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$files): ?>
                    <tr><td colspan="6">No local backups found.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="odr-card">
            <h2>☁ Cloud Backups (Google Drive)</h2>
            <?php
            if (!ODR_Google_Drive::is_connected()):
                ?>
                <p>Google Drive is not connected. <a href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite&tab=cloud')); ?>">Configure Google Drive</a> to sync and restore cloud backups.</p>
            <?php else:
                $cloud = ODR_Google_Drive::list_backups();
                if (is_wp_error($cloud)):
                    ?>
                    <p class="odr-error-text"><?php echo esc_html($cloud->get_error_message()); ?></p>
                <?php elseif (empty($cloud)): ?>
                    <p>No cloud <code>.wbr</code> backups found in Google Drive yet.</p>
                <?php else: ?>
                    <table class="widefat striped">
                        <thead><tr><th>Cloud Backup</th><th>Size</th><th>Created</th><th>Action</th></tr></thead>
                        <tbody>
                        <?php foreach ($cloud as $cf):
                            if (strtolower(pathinfo($cf['name'] ?? '', PATHINFO_EXTENSION)) !== 'wbr') {
                                continue;
                            }
                            ?>
                            <tr>
                                <td><code><?php echo esc_html($cf['name']); ?></code></td>
                                <td><?php echo esc_html(size_format((int) ($cf['size'] ?? 0))); ?></td>
                                <td><?php echo esc_html($cf['createdTime'] ?? ''); ?></td>
                                <td>
                                    <a class="button button-small button-primary" href="<?php echo esc_url(wp_nonce_url(
                                        admin_url('admin-post.php?action=odr_cloud_restore&file_id=' . rawurlencode($cf['id']) . '&file=' . rawurlencode($cf['name'])),
                                        'odr_cloud_restore_' . $cf['id']
                                    )); ?>">Prepare Restore</a>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif;
            endif;
            ?>
        </div>
        <?php
    }

    private function render_cloud_tab() {
        $storage    = get_option('odr_storage', 'local');
        $gd         = ODR_Google_Drive::status();
        $configured = ODR_Google_Drive::configured();
        ?>
        <div class="odr-card">
            <h2>Backup Destination</h2>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <?php wp_nonce_field('odr_settings'); ?>
                <input type="hidden" name="action" value="odr_settings">
                <p>
                    <select name="storage">
                        <option value="local" <?php selected($storage, 'local'); ?>>Local Hosting Only</option>
                        <option value="google_drive" <?php selected($storage, 'google_drive'); ?>>Google Drive Only</option>
                        <option value="both" <?php selected($storage, 'both'); ?>>Local + Google Drive</option>
                    </select>
                    <button class="button button-primary">Save Destination</button>
                </p>
            </form>
        </div>

        <div class="odr-card">
            <h2>☁ Google Drive OAuth2</h2>
            <p>Uses least-privilege <code>drive.file</code> scope. OAuth secrets and refresh tokens are encrypted at rest using WordPress salts.</p>
            <p><strong>Target Folder di Google Drive:</strong> <code>Opinikoe Disaster Recovery / <?php echo esc_html(ODR_Google_Drive::get_site_folder_name()); ?></code> <em>(otomatis dipisah per domain agar multi-web tidak tercampur)</em></p>

            <?php if (!$configured):
                $redirect_uri = ODR_Google_Drive::redirect_uri();
                ?>
                <div class="odr-alert odr-alert-info">
                    <strong>Guided 3-Step Setup (or use a Managed OAuth Gateway)</strong>
                    <ol style="margin:8px 0 0 18px;">
                        <li>
                            Enable API &amp; create a Google OAuth <strong>Web application</strong>:
                            <a class="button button-small" href="https://console.cloud.google.com/apis/library/drive.googleapis.com" target="_blank" rel="noopener noreferrer">1. Enable Drive API ↗</a>
                            <a class="button button-small" href="https://console.cloud.google.com/apis/credentials/oauthclient" target="_blank" rel="noopener noreferrer">2. Create OAuth Client ↗</a>
                        </li>
                        <li style="margin-top:6px;">
                            Add this <strong>Authorized redirect URI</strong>:
                            <code id="odr-redirect-uri-text"><?php echo esc_html($redirect_uri); ?></code>
                            <button type="button" class="button button-small" id="odr-copy-redirect-uri" data-uri="<?php echo esc_attr($redirect_uri); ?>">Copy URI</button>
                        </li>
                        <li style="margin-top:6px;">Copy <strong>Client ID</strong> &amp; <strong>Client Secret</strong> (or download JSON from <em>APIs &amp; Services → Credentials</em>) and paste below.</li>
                    </ol>
                </div>

                <form method="post" enctype="multipart/form-data" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:14px;max-width:760px;">
                    <?php wp_nonce_field('odr_google_save_config'); ?>
                    <input type="hidden" name="action" value="odr_google_save_config">

                    <p><label for="odr-google-client-id"><strong>Google Client ID</strong></label><br>
                        <input type="text" id="odr-google-client-id" name="client_id" class="regular-text" placeholder="xxxx.apps.googleusercontent.com" autocomplete="off"></p>
                    <p><label for="odr-google-client-secret"><strong>Google Client Secret</strong></label><br>
                        <input type="password" id="odr-google-client-secret" name="client_secret" class="regular-text" placeholder="GOCSPX-..." autocomplete="new-password"></p>

                    <details id="odr-google-oauth-details" style="margin:10px 0;">
                        <summary style="cursor:pointer;font-weight:600;">Alternative: Auto-Import JSON or Managed OAuth Gateway</summary>
                        <div style="padding:10px 0 0 12px;border-left:2px solid #dcdcde;margin-top:8px;">
                            <p>
                                <label for="odr-json-file"><strong>Upload Google <code>client_secret_*.json</code></strong></label><br>
                                <input type="file" id="odr-json-file" name="client_secret_json" accept=".json,application/json">
                            </p>
                            <p>
                                <label for="odr-json-text"><strong>Or Paste JSON Content</strong></label><br>
                                <textarea id="odr-json-text" name="client_secret_json_text" rows="3" class="large-text code" placeholder='{"web":{"client_id":"...","client_secret":"..."}}'></textarea>
                            </p>
                            <p><label><strong>Managed OAuth Gateway URL (1-Click Broker)</strong></label><br>
                                <input type="url" name="gateway_url" class="regular-text" placeholder="https://auth.opinikoe.id/google">
                                <span class="description">Leave blank for self-hosted OAuth.</span></p>
                        </div>
                    </details>

                    <p>
                        <label><input type="checkbox" name="auto_connect" value="1" checked> <strong>Save &amp; immediately open Google Login</strong></label>
                    </p>
                    <p>
                        <button class="button button-primary button-large" type="submit">Save &amp; Connect Google Drive</button>
                    </p>
                </form>
            <?php elseif (!$gd['connected']): ?>
                <p><strong>Status:</strong> <span style="color:#b32d2e;">● Not Connected</span></p>
                <a class="button button-primary" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=odr_google_connect'), 'odr_google_connect')); ?>">Connect Google Drive</a>
            <?php else: ?>
                <p><strong>Status:</strong> <span style="color:#008a20;">● Connected</span></p>
                <p><strong>Google Account:</strong> <?php echo esc_html($gd['email'] ?: 'Connected Google account'); ?></p>
                <p><strong>Backup Folder:</strong> <code>Opinikoe Disaster Recovery / <?php echo esc_html(wp_parse_url(home_url('/'), PHP_URL_HOST)); ?></code></p>
                <p>
                    <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=odr_google_test'), 'odr_google_test')); ?>">Test Connection</a>
                    <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=odr_google_test_upload'), 'odr_google_test_upload')); ?>">Test Upload to Cloud</a>
                    <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=odr_google_disconnect'), 'odr_google_disconnect')); ?>" onclick="return confirm('Disconnect Google Drive from this site?');">Disconnect</a>
                </p>

                <hr style="margin:18px 0;">
                <h3 style="margin-top:0;">Manual Backup to Cloud</h3>
                <p>Run an immediate backup and upload it directly to your connected Google Drive folder.</p>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('odr_backup'); ?>
                    <input type="hidden" name="action" value="odr_backup">
                    <input type="hidden" name="redirect_tab" value="cloud">
                    <input type="hidden" name="force_cloud" value="1">
                    <?php $b_cfg = ODR_Backup::get_settings(); ?>
                    <p>
                        <select name="mode">
                            <option value="full" <?php selected($b_cfg['mode'], 'full'); ?>>Full (Database + wp-content)</option>
                            <option value="db" <?php selected($b_cfg['mode'], 'db'); ?>>Database Only</option>
                            <option value="files" <?php selected($b_cfg['mode'], 'files'); ?>>Files Only (wp-content)</option>
                        </select>
                        <button class="button button-primary" type="submit">Backup to Cloud Now</button>
                    </p>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_schedule_tab() {
        $sched = ODR_Scheduler::get_settings();
        $b_cfg = ODR_Backup::get_settings();
        $next  = wp_next_scheduled(ODR_Scheduler::HOOK);
        ?>
        <div class="odr-alert odr-alert-info" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
            <div>
                <strong>Pre-Backup Tip:</strong> Media Library saat ini memiliki <strong><?php echo esc_html(number_format_i18n(Opinikoe_MM_Scanner::count_image_attachments())); ?></strong> gambar.
                Audit media tak terpakai terlebih dahulu agar ukuran Full Backup <code>.wbr</code> lebih hemat, atau gunakan restore media secara parsial.
            </div>
            <div style="display:flex;gap:8px;">
                <a class="button" href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite&tab=media&subtab=audit')); ?>">Audit Media</a>
                <a class="button" href="<?php echo esc_url(admin_url('tools.php?page=opinikoe-recovery-suite&tab=media&subtab=backup')); ?>">Restore Media Parsial</a>
            </div>
        </div>
        <div class="odr-grid">
            <div class="odr-card">
                <h2>Automatic Schedule &amp; Retention</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('odr_schedule_save'); ?>
                    <input type="hidden" name="action" value="odr_schedule_save">
                    <p>
                        <label><input type="checkbox" name="enabled" value="1" <?php checked($sched['enabled']); ?>> <strong>Enable Scheduled Backups</strong></label>
                    </p>
                    <p>
                        <label><strong>Frequency:</strong></label><br>
                        <select name="frequency">
                            <option value="hourly" <?php selected($sched['frequency'], 'hourly'); ?>>Hourly</option>
                            <option value="twicedaily" <?php selected($sched['frequency'], 'twicedaily'); ?>>Twice Daily</option>
                            <option value="daily" <?php selected($sched['frequency'], 'daily'); ?>>Daily</option>
                            <option value="weekly" <?php selected($sched['frequency'], 'weekly'); ?>>Weekly</option>
                        </select>
                    </p>
                    <p>
                        <label><strong>Keep Local Backups (0 = unlimited):</strong></label><br>
                        <input type="number" name="keep_local" min="0" max="100" value="<?php echo esc_attr($sched['keep_local']); ?>" class="small-text">
                    </p>
                    <p>
                        <label><strong>Keep Cloud Backups (0 = unlimited):</strong></label><br>
                        <input type="number" name="keep_cloud" min="0" max="100" value="<?php echo esc_attr($sched['keep_cloud']); ?>" class="small-text">
                    </p>
                    <?php if ($next): ?>
                        <p class="description">Next scheduled run: <code><?php echo esc_html(gmdate('Y-m-d H:i:s', $next) . ' UTC'); ?></code></p>
                    <?php endif; ?>
                    <p><button class="button button-primary">Save Schedule</button></p>
                </form>
            </div>

            <div class="odr-card">
                <h2>Default Scope &amp; Exclusions</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('odr_backup_settings_save'); ?>
                    <input type="hidden" name="action" value="odr_backup_settings_save">
                    <p>
                        <label><strong>Default Backup Mode:</strong></label><br>
                        <select name="mode">
                            <option value="full" <?php selected($b_cfg['mode'], 'full'); ?>>Full (Database + wp-content)</option>
                            <option value="db" <?php selected($b_cfg['mode'], 'db'); ?>>Database Only</option>
                            <option value="files" <?php selected($b_cfg['mode'], 'files'); ?>>Files Only (wp-content)</option>
                        </select>
                    </p>
                    <p>
                        <label><strong>Excluded Directories / Patterns (one per line):</strong></label><br>
                        <textarea name="exclusions" rows="7" class="large-text code"><?php echo esc_textarea(implode("\n", $b_cfg['exclusions'])); ?></textarea>
                    </p>
                    <p><button class="button button-primary">Save Exclusions</button></p>
                </form>
            </div>
        </div>
        <?php
    }

    private function render_logs_tab() {
        $logs = ODR_Logger::get_logs();
        ?>
        <div class="odr-card">
            <div style="display:flex;justify-content:space-between;align-items:center;">
                <h2 style="margin:0;">Activity &amp; Audit Log</h2>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                    <?php wp_nonce_field('odr_clear_logs'); ?>
                    <input type="hidden" name="action" value="odr_clear_logs">
                    <button class="button" onclick="return confirm('Clear all activity logs?');">Clear Log</button>
                </form>
            </div>
            <table class="widefat striped" style="margin-top:12px;">
                <thead><tr><th>Time (UTC)</th><th>Level</th><th>Context</th><th>Actor</th><th>Message</th></tr></thead>
                <tbody>
                <?php foreach ($logs as $entry): ?>
                    <tr>
                        <td><code><?php echo esc_html($entry['time_utc'] ?? ''); ?></code></td>
                        <td><span class="odr-pill odr-pill-<?php echo esc_attr($entry['level'] ?? 'info'); ?>"><?php echo esc_html(strtoupper($entry['level'] ?? 'info')); ?></span></td>
                        <td><?php echo esc_html($entry['context'] ?? ''); ?></td>
                        <td><?php echo esc_html($entry['actor'] ?? ''); ?></td>
                        <td><?php echo esc_html($entry['message'] ?? ''); ?></td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$logs): ?>
                    <tr><td colspan="5">No activity recorded yet.</td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function render_diagnostics_tab() {
        $diag    = ODR_Google_Drive::diagnostics();
        $dir     = odr_backup_dir();
        $last    = get_option('odr_last_restore', []);
        $outside = ODR_Storage_Local::is_outside_webroot();
        $probe   = ODR_Storage_Local::probe_public_exposure();
        $legacy  = ODR_Storage_Local::detect_legacy_webroot_dirs();
        ?>
        <div class="odr-card">
            <h2>Environment &amp; Security Diagnostics</h2>
            <table class="widefat striped">
                <tbody>
                    <tr><th>PHP Version</th><td><?php echo esc_html(PHP_VERSION); ?></td></tr>
                    <tr><th>ZipArchive</th><td><?php echo $diag['zip'] ? '✓ Available' : '✗ Missing'; ?></td></tr>
                    <tr><th>cURL</th><td><?php echo $diag['curl'] ? '✓ Available' : '✗ Missing'; ?></td></tr>
                    <tr><th>OpenSSL (Credential Encryption)</th><td><?php echo $diag['openssl'] ? '✓ AES-256-CBC Active' : '⚠ Unavailable (plaintext fallback)'; ?></td></tr>
                    <tr><th>Backup Repository</th><td><code><?php echo esc_html($dir); ?></code> — <?php echo is_writable($dir) ? '✓ Writable' : '✗ Not writable'; ?></td></tr>
                    <tr><th>Storage Isolation</th><td><?php
                        if ($outside) {
                            echo '<span class="odr-pill odr-pill-ok">✓ Outside Webroot (Aman dari akses HTTP publik)</span>';
                        } elseif (!empty($probe['exposed'])) {
                            echo '<span class="odr-pill odr-pill-error">✗ Inside Webroot &amp; HTTP 200 Exposed</span>';
                        } else {
                            echo '<span class="odr-pill odr-pill-warn">⚠ Inside Webroot (Unguessable suffix, HTTP ' . esc_html((string) ($probe['status'] ?? 0)) . ')</span>';
                        }
                    ?></td></tr>
                    <tr><th>Legacy Webroot Folders</th><td><?php
                        if (empty($legacy)) {
                            echo '<span class="odr-pill odr-pill-ok">✓ Clean (tidak ada folder backup terbuka di uploads/)</span>';
                        } else {
                            foreach ($legacy as $slug => $info) {
                                echo '<div><code>uploads/' . esc_html($slug) . '</code> (' . esc_html((string) $info['files']) . ' files, ' . esc_html(size_format($info['size'])) . ')</div>';
                            }
                        }
                    ?></td></tr>
                    <tr><th>Google Drive Site Folder</th><td><code>Opinikoe Disaster Recovery / <?php echo esc_html(ODR_Google_Drive::get_site_folder_name()); ?></code></td></tr>
                    <tr><th>Media Image Engine</th><td><?php echo (extension_loaded('imagick') || extension_loaded('gd')) ? '✓ ' . (extension_loaded('imagick') ? 'Imagick' : 'GD') . ' Active' : '✗ Neither GD nor Imagick available'; ?></td></tr>
                    <tr><th>Media Library Images</th><td><?php echo esc_html(number_format_i18n(Opinikoe_MM_Scanner::count_image_attachments())); ?> images (<?php echo esc_html(count(Opinikoe_MM_Regenerator::get_registered_sizes())); ?> registered thumbnail sizes)</td></tr>
                    <tr><th>WP-CLI</th><td><code>wp odr backup|list|verify|restore|prune</code></td></tr>
                </tbody>
            </table>

            <?php if (!empty($legacy)): ?>
                <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin-top:14px;">
                    <?php wp_nonce_field('odr_migrate_legacy_dirs'); ?>
                    <input type="hidden" name="action" value="odr_migrate_legacy_dirs">
                    <button class="button button-primary">Pindahkan Backup ke Luar Webroot &amp; Hapus Folder Lama</button>
                </form>
            <?php endif; ?>

            <?php if (!empty($last)): ?>
                <h3 style="margin-top:18px;">Last Restore</h3>
                <p>
                    <strong>Source:</strong> <code><?php echo esc_html($last['source'] ?? ''); ?></code> |
                    <strong>Snapshot:</strong> <code><?php echo esc_html($last['snapshot'] ?? ''); ?></code> |
                    <strong>Completed:</strong> <code><?php echo esc_html($last['completed_at_utc'] ?? ''); ?></code>
                </p>
            <?php endif; ?>
        </div>
        <?php
    }

    public function save_settings() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_settings');

        $storage = sanitize_key(wp_unslash($_POST['storage'] ?? 'local'));
        if (!in_array($storage, ['local', 'google_drive', 'both'], true)) {
            $storage = 'local';
        }
        update_option('odr_storage', $storage, false);

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'cloud',
            'message' => 'Backup destination saved.',
        ], admin_url('tools.php')));
        exit;
    }

    public function save_schedule() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_schedule_save');

        $freq = sanitize_key(wp_unslash($_POST['frequency'] ?? 'daily'));
        if (!in_array($freq, ['hourly', 'twicedaily', 'daily', 'weekly'], true)) {
            $freq = 'daily';
        }

        $settings = [
            'enabled'    => !empty($_POST['enabled']),
            'frequency'  => $freq,
            'keep_local' => max(0, (int) ($_POST['keep_local'] ?? 5)),
            'keep_cloud' => max(0, (int) ($_POST['keep_cloud'] ?? 5)),
        ];

        update_option('odr_schedule_settings', $settings, false);
        ODR_Scheduler::sync_cron($settings);
        ODR_Logger::log('info', 'schedule', 'Schedule settings updated.');

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'schedule',
            'message' => 'Schedule & retention settings saved.',
        ], admin_url('tools.php')));
        exit;
    }

    public function save_backup_settings() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_backup_settings_save');

        $mode = sanitize_key(wp_unslash($_POST['mode'] ?? 'full'));
        if (!in_array($mode, ['full', 'db', 'files'], true)) {
            $mode = 'full';
        }

        $raw_lines  = explode("\n", str_replace("\r", '', wp_unslash($_POST['exclusions'] ?? '')));
        $exclusions = array_values(array_filter(array_map('sanitize_text_field', array_map('trim', $raw_lines))));

        update_option('odr_backup_settings', [
            'mode'       => $mode,
            'exclusions' => $exclusions,
        ], false);

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'schedule',
            'message' => 'Backup scope & exclusions saved.',
        ], admin_url('tools.php')));
        exit;
    }

    public function backup() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_backup');

        $mode         = sanitize_key(wp_unslash($_POST['mode'] ?? 'full'));
        $redirect_tab = sanitize_key(wp_unslash($_POST['redirect_tab'] ?? 'backups'));
        if (!in_array($redirect_tab, ['backups', 'cloud'], true)) {
            $redirect_tab = 'backups';
        }
        $force_cloud = !empty($_POST['force_cloud']);

        $storage = get_option('odr_storage', 'local');
        if (!in_array($storage, ['local', 'google_drive', 'both'], true)) {
            $storage = 'local';
        }

        if (get_transient('odr_backup_lock')) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'tab'   => $redirect_tab,
                'error' => 'Another backup is currently running. Please wait and try again.',
            ], admin_url('tools.php')));
            exit;
        }
        set_transient('odr_backup_lock', 1, 30 * MINUTE_IN_SECONDS);

        $redirect_args = [
            'page' => 'opinikoe-recovery-suite',
            'tab'  => $redirect_tab,
        ];

        try {
            $result = ODR_Backup::create(['mode' => $mode]);
            if (is_wp_error($result)) {
                $redirect_args['error'] = $result->get_error_message();
            } else {
                $name     = basename($result);
                $messages = ['Backup created: ' . $name];
                $cloud_ok = false;

                if ($force_cloud || $storage === 'google_drive' || $storage === 'both') {
                    if (!ODR_Google_Drive::is_connected()) {
                        $messages[] = 'Google Drive is not connected; local backup kept.';
                    } else {
                        $cloud = ODR_Google_Drive::upload_file($result);
                        if (is_wp_error($cloud)) {
                            $messages[] = 'Cloud upload failed: ' . $cloud->get_error_message();
                        } else {
                            $cloud_ok   = true;
                            $messages[] = 'Uploaded to Google Drive.';
                        }
                    }
                }

                if ($storage === 'google_drive' && $cloud_ok) {
                    @unlink($result);
                    $sidecar = $result . '.sha256';
                    if (is_file($sidecar)) {
                        @unlink($sidecar);
                    }
                    $messages[] = 'Local temporary copy removed (Google Drive only mode).';
                }

                $redirect_args['message'] = implode(' ', $messages);
            }
        } finally {
            delete_transient('odr_backup_lock');
        }

        wp_safe_redirect(add_query_arg($redirect_args, admin_url('tools.php')));
        exit;
    }

    public function upload() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_upload');

        $res = ODR_Storage_Local::store_upload($_FILES['odr_file'] ?? []);
        if (is_wp_error($res)) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'error' => $res->get_error_message(),
            ], admin_url('tools.php')));
            exit;
        }

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'message' => 'Backup uploaded and verified: ' . $res,
        ], admin_url('tools.php')));
        exit;
    }

    public function delete() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        $file = sanitize_file_name(wp_unslash($_GET['file'] ?? ''));
        check_admin_referer('odr_delete_' . $file);

        ODR_Storage_Local::delete_backup($file);

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'message' => 'Deleted backup: ' . $file,
        ], admin_url('tools.php')));
        exit;
    }

    public function cloud_restore() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        $id   = sanitize_text_field(wp_unslash($_GET['file_id'] ?? ''));
        $file = sanitize_file_name(wp_unslash($_GET['file'] ?? ''));
        check_admin_referer('odr_cloud_restore_' . $id);

        if (!$id || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'wbr') {
            wp_die('Invalid cloud backup.');
        }

        $validation = ODR_Google_Drive::prepare_cloud_restore($id, $file);
        if (is_wp_error($validation)) {
            wp_safe_redirect(add_query_arg([
                'page' => 'opinikoe-recovery-suite',
                'error' => $validation->get_error_message(),
            ], admin_url('tools.php')));
            exit;
        }

        ODR_Restore::confirmation_page($file, $validation, [
            'id'            => $id,
            'staging_token' => $validation['staging_token'] ?? '',
        ]);
    }

    public function clear_logs() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_clear_logs');
        ODR_Logger::clear();

        wp_safe_redirect(add_query_arg([
            'page' => 'opinikoe-recovery-suite',
            'tab'     => 'logs',
            'message' => 'Activity log cleared.',
        ], admin_url('tools.php')));
        exit;
    }

    public function migrate_legacy_dirs() {
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }
        check_admin_referer('odr_migrate_legacy_dirs');

        $res = ODR_Storage_Local::migrate_and_clean_legacy_dirs();
        ODR_Logger::log(
            'success',
            'security',
            sprintf('Migrated %d legacy backup(s) and removed %d exposed webroot directory(ies).', $res['moved'], $res['removed_dirs'])
        );

        wp_safe_redirect(add_query_arg([
            'page'    => 'opinikoe-recovery-suite',
            'tab'     => 'diagnostics',
            'message' => sprintf('Selesai: %d backup dipindahkan ke penyimpanan aman dan %d folder lama di webroot dihapus.', $res['moved'], $res['removed_dirs']),
        ], admin_url('tools.php')));
        exit;
    }
}
