<?php
/**
 * One-time migration from the former "Eurofoam Elementor REST Bridge" plugin.
 *
 * Copies (never moves) the data the old plugin stored under the eurofoam prefix, so
 * rolling back to the old plugin still finds its own data. Short-lived locks are not
 * copied. Then the old plugin is deactivated, because both would otherwise apply the
 * same managed redirects and frontend hooks.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_LEGACY_PLUGIN = 'eurofoam-elementor-rest/eurofoam-elementor-rest.php';

function safeshield_migrate_legacy_data() {
    global $wpdb;
    if ( get_option( 'safeshield_legacy_migration' ) ) {
        return;
    }
    $old = $wpdb->esc_like( 'eurofoam_' ) . '%';
    $lock = '%' . $wpdb->esc_like( '_lock_' ) . '%';
    // Options: copy each eurofoam_* row to safeshield_*; option_name is unique, so
    // INSERT IGNORE keeps any safeshield_* value that already exists.
    $wpdb->query( $wpdb->prepare(
        "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload)
         SELECT CONCAT('safeshield_', SUBSTRING(option_name, 10)), option_value, autoload
         FROM {$wpdb->options}
         WHERE option_name LIKE %s AND option_name NOT LIKE %s",
        $old,
        $lock
    ) );
    // Media backup history (absolute file paths, which stay valid).
    $wpdb->query(
        "INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value)
         SELECT m.post_id, '_safeshield_media_backups', m.meta_value
         FROM {$wpdb->postmeta} m
         WHERE m.meta_key = '_eurofoam_media_backups'
           AND NOT EXISTS (
             SELECT 1 FROM (SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_safeshield_media_backups') n
             WHERE n.post_id = m.post_id
           )"
    );
    wp_cache_flush();
    update_option( 'safeshield_legacy_migration', gmdate( 'c' ), true );
}

function safeshield_deactivate_legacy_plugin() {
    if ( ! function_exists( 'is_plugin_active' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    if ( is_plugin_active( SAFESHIELD_LEGACY_PLUGIN ) ) {
        deactivate_plugins( SAFESHIELD_LEGACY_PLUGIN, true );
    }
}

function safeshield_activate() {
    safeshield_migrate_legacy_data();
    safeshield_deactivate_legacy_plugin();
}
register_activation_hook( dirname( __FILE__ ) . '/safeshield.php', 'safeshield_activate' );

// Also covers activation through the REST plugins endpoint or a file replacement.
add_action( 'admin_init', 'safeshield_activate' );
add_action( 'rest_api_init', 'safeshield_migrate_legacy_data', 0 );
