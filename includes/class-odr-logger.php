<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Persistent ring-buffer activity and audit logger.
 */
class ODR_Logger {
    const OPTION_KEY  = 'odr_activity_log';
    const MAX_ENTRIES = 150;

    /**
     * Record an event.
     *
     * @param string $level   info|success|warning|error
     * @param string $context backup|restore|cloud|schedule|storage|security
     * @param string $message Human-readable message
     * @param array  $meta    Optional structured metadata
     */
    public static function log($level, $context, $message, $meta = []) {
        $entries = get_option(self::OPTION_KEY, []);
        if (!is_array($entries)) {
            $entries = [];
        }

        $user = function_exists('wp_get_current_user') ? wp_get_current_user() : null;
        $actor = ($user && !empty($user->user_login)) ? $user->user_login : (defined('WP_CLI') && WP_CLI ? 'wp-cli' : 'system');

        array_unshift($entries, [
            'time_utc' => gmdate('Y-m-d H:i:s'),
            'level'    => sanitize_key($level),
            'context'  => sanitize_key($context),
            'actor'    => sanitize_text_field($actor),
            'message'  => sanitize_text_field((string) $message),
            'meta'     => is_array($meta) ? $meta : [],
        ]);

        if (count($entries) > self::MAX_ENTRIES) {
            $entries = array_slice($entries, 0, self::MAX_ENTRIES);
        }

        update_option(self::OPTION_KEY, $entries, false);
    }

    /**
     * Return all logged entries (newest first).
     *
     * @return array
     */
    public static function get_logs() {
        $entries = get_option(self::OPTION_KEY, []);
        return is_array($entries) ? $entries : [];
    }

    /**
     * Clear all logged entries.
     */
    public static function clear() {
        update_option(self::OPTION_KEY, [], false);
    }
}
