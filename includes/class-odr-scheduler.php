<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * WP-Cron backup scheduler and local/cloud retention manager.
 */
class ODR_Scheduler {
    const HOOK = 'odr_scheduled_backup_event';

    public function __construct() {
        add_filter('cron_schedules', [$this, 'add_schedules']);
        add_action(self::HOOK, [$this, 'run_scheduled_backup']);
    }

    public function add_schedules($schedules) {
        if (!isset($schedules['weekly'])) {
            $schedules['weekly'] = [
                'interval' => 7 * DAY_IN_SECONDS,
                'display'  => 'Once Weekly',
            ];
        }
        return $schedules;
    }

    public static function get_settings() {
        $defaults = [
            'enabled'        => false,
            'frequency'      => 'daily',
            'keep_local'     => 5,
            'keep_cloud'     => 5,
        ];
        $saved = get_option('odr_schedule_settings', []);
        if (!is_array($saved)) {
            return $defaults;
        }
        return [
            'enabled'    => !empty($saved['enabled']),
            'frequency'  => in_array($saved['frequency'] ?? 'daily', ['hourly', 'twicedaily', 'daily', 'weekly'], true)
                ? $saved['frequency']
                : 'daily',
            'keep_local' => max(0, (int) ($saved['keep_local'] ?? 5)),
            'keep_cloud' => max(0, (int) ($saved['keep_cloud'] ?? 5)),
        ];
    }

    public static function sync_cron($settings) {
        wp_clear_scheduled_hook(self::HOOK);
        if (!empty($settings['enabled'])) {
            wp_schedule_event(time() + 60, $settings['frequency'], self::HOOK);
        }
    }

    public static function deactivate() {
        wp_clear_scheduled_hook(self::HOOK);
    }

    public function run_scheduled_backup() {
        $settings = self::get_settings();
        if (empty($settings['enabled'])) {
            return;
        }

        if (get_transient('odr_backup_lock')) {
            ODR_Logger::log('warning', 'schedule', 'Skipped scheduled backup because another backup is currently running.');
            return;
        }
        set_transient('odr_backup_lock', 1, 30 * MINUTE_IN_SECONDS);

        try {
            ODR_Logger::log('info', 'schedule', 'Starting scheduled backup (' . $settings['frequency'] . ').');
            $result = ODR_Backup::create();
            if (is_wp_error($result)) {
                ODR_Logger::log('error', 'schedule', 'Scheduled backup failed: ' . $result->get_error_message());
                return;
            }

            $storage  = get_option('odr_storage', 'local');
            $cloud_ok = false;

            if ($storage === 'google_drive' || $storage === 'both') {
                if (ODR_Google_Drive::is_connected()) {
                    $up = ODR_Google_Drive::upload_file($result);
                    if (is_wp_error($up)) {
                        ODR_Logger::log('error', 'schedule', 'Scheduled cloud upload failed: ' . $up->get_error_message());
                    } else {
                        $cloud_ok = true;
                    }
                }
            }

            if ($storage === 'google_drive' && $cloud_ok) {
                @unlink($result);
                $sidecar = $result . '.sha256';
                if (is_file($sidecar)) {
                    @unlink($sidecar);
                }
            }

            if ($settings['keep_local'] > 0) {
                ODR_Storage_Local::prune($settings['keep_local']);
            }
            if ($settings['keep_cloud'] > 0 && ($storage === 'google_drive' || $storage === 'both')) {
                ODR_Google_Drive::prune_cloud_backups($settings['keep_cloud']);
            }
        } finally {
            delete_transient('odr_backup_lock');
        }
    }
}
