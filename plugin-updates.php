<?php
/**
 * Guarded updates of WordPress.org plugins, one at a time, with automatic rollback.
 *
 * GET  safeshield/v1/plugin-updates            what WordPress offers, with compatibility
 * POST safeshield/v1/plugin-updates {"plugin":"contact-form-7/wp-contact-form-7.php","dry_run":true}
 *
 * A POST updates one plugin only if its package comes from downloads.wordpress.org and the
 * new version declares itself compatible with the installed WordPress and PHP. Before the
 * update the plugin folder is copied to wp-content/safeshield-rollback/; after it, the home
 * page is loaded: on an HTTP 5xx or a "critical error" page the old folder is put back.
 * The plugin keeps its active state (the upgrade runs like WordPress' background updates).
 * Premium plugins, themes and core are out of scope.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_pu_load_admin() {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    require_once ABSPATH . 'wp-admin/includes/update.php';
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
}

/** One entry per plugin WordPress offers an update for. */
function safeshield_pu_list( $refresh ) {
    safeshield_pu_load_admin();
    if ( $refresh ) {
        delete_site_transient( 'update_plugins' );
        wp_update_plugins();
    }
    $cache   = get_site_transient( 'update_plugins' );
    $plugins = get_plugins();
    $wp      = get_bloginfo( 'version' );
    $out     = array();
    foreach ( ( is_object( $cache ) && ! empty( $cache->response ) ) ? $cache->response : array() as $file => $item ) {
        $item     = (object) $item;
        $package  = isset( $item->package ) ? (string) $item->package : '';
        $requires = isset( $item->requires ) ? (string) $item->requires : '';
        $req_php  = isset( $item->requires_php ) ? (string) $item->requires_php : '';
        $reasons  = array();
        if ( 0 !== strpos( $package, 'https://downloads.wordpress.org/' ) ) {
            $reasons[] = 'not a WordPress.org package';
        }
        if ( '' !== $requires && version_compare( $wp, $requires, '<' ) ) {
            $reasons[] = "needs WordPress $requires";
        }
        if ( '' !== $req_php && version_compare( PHP_VERSION, $req_php, '<' ) ) {
            $reasons[] = "needs PHP $req_php";
        }
        if ( SAFESHIELD_PLUGIN_BASENAME === $file ) {
            $reasons[] = 'use update-now for Safeshield';
        }
        $out[] = array(
            'plugin'       => $file,
            'name'         => isset( $plugins[ $file ]['Name'] ) ? $plugins[ $file ]['Name'] : $file,
            'active'       => is_plugin_active( $file ),
            'installed'    => isset( $plugins[ $file ]['Version'] ) ? $plugins[ $file ]['Version'] : null,
            'new_version'  => isset( $item->new_version ) ? $item->new_version : null,
            'requires'     => $requires,
            'requires_php' => $req_php,
            'updatable'    => empty( $reasons ),
            'blocked_by'   => $reasons,
        );
    }
    return $out;
}

/** PHP's OPcache settings: with timestamp checks every N seconds, old code can run for N seconds after an update. */
function safeshield_pu_opcache() {
    if ( ! function_exists( 'opcache_get_status' ) || ! ini_get( 'opcache.enable' ) ) {
        return array( 'enabled' => false );
    }
    return array(
        'enabled'             => true,
        'validate_timestamps' => (bool) ini_get( 'opcache.validate_timestamps' ),
        'revalidate_freq'     => (int) ini_get( 'opcache.revalidate_freq' ),
        'restrict_api'        => (string) ini_get( 'opcache.restrict_api' ),
    );
}

/** Drops the cached code of every PHP file under a folder (only in this PHP process). */
function safeshield_pu_invalidate( $dir ) {
    if ( ! function_exists( 'opcache_invalidate' ) || ! is_dir( $dir ) ) {
        return 0;
    }
    $count = 0;
    $files = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
    foreach ( $files as $file ) {
        if ( 'php' === strtolower( $file->getExtension() ) && @opcache_invalidate( $file->getPathname(), true ) ) { // phpcs:ignore
            $count++;
        }
    }
    return $count;
}

/**
 * Checks the home page after a change, giving other PHP processes time to notice the new
 * files: retries until it works or the OPcache revalidation window (max 70 s) has passed.
 */
function safeshield_pu_health_after_change() {
    $op    = safeshield_pu_opcache();
    $limit = ( $op['enabled'] && $op['validate_timestamps'] ) ? min( 70, max( 6, $op['revalidate_freq'] + 6 ) ) : 10;
    $start = time();
    $tries = array();
    do {
        $health  = safeshield_pu_health();
        $tries[] = $health['detail'];
        if ( $health['ok'] ) {
            break;
        }
        sleep( 3 );
    } while ( time() - $start < $limit );
    $health['tries'] = $tries;
    return $health;
}

/** Loads the home page and tells whether it is broken. */
function safeshield_pu_health() {
    $url      = add_query_arg( 'safeshield_check', wp_generate_password( 8, false ), home_url( '/' ) );
    $response = wp_remote_get( $url, array( 'timeout' => 30, 'sslverify' => false, 'redirection' => 3 ) );
    if ( is_wp_error( $response ) ) {
        return array( 'ok' => false, 'detail' => $response->get_error_message() );
    }
    $code = (int) wp_remote_retrieve_response_code( $response );
    $body = (string) wp_remote_retrieve_body( $response );
    $bad  = $code >= 500 || false !== stripos( $body, 'critical error' ) || false !== stripos( $body, 'errore critico' ) || false !== stripos( $body, 'Fatal error' );
    return array( 'ok' => ! $bad, 'detail' => 'HTTP ' . $code );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/plugin-updates', array(
        array(
            'methods'             => 'GET',
            'permission_callback' => function () {
                return current_user_can( 'update_plugins' );
            },
            'args'                => array( 'refresh' => array( 'type' => 'boolean', 'default' => false ) ),
            'callback'            => function ( $request ) {
                return rest_ensure_response( array(
                    'wordpress' => get_bloginfo( 'version' ),
                    'php'       => PHP_VERSION,
                    'opcache'   => safeshield_pu_opcache(),
                    'updates'   => safeshield_pu_list( (bool) $request['refresh'] ),
                ) );
            },
        ),
        array(
            'methods'             => 'POST',
            'permission_callback' => function () {
                return current_user_can( 'update_plugins' );
            },
            'args'                => array(
                'plugin'  => array( 'type' => 'string', 'required' => true ),
                'dry_run' => array( 'type' => 'boolean', 'default' => true ),
            ),
            'callback'            => function ( $request ) {
                $file  = (string) $request['plugin'];
                $entry = null;
                foreach ( safeshield_pu_list( true ) as $candidate ) {
                    if ( $candidate['plugin'] === $file ) {
                        $entry = $candidate;
                    }
                }
                if ( ! $entry ) {
                    return new WP_Error( 'safeshield_pu_none', 'WordPress offers no update for this plugin.', array( 'status' => 404 ) );
                }
                if ( ! $entry['updatable'] ) {
                    return new WP_Error( 'safeshield_pu_blocked', 'Not updated: ' . implode( '; ', $entry['blocked_by'] ), array( 'status' => 409 ) );
                }
                if ( $request['dry_run'] ) {
                    return rest_ensure_response( array( 'dry_run' => true ) + $entry );
                }

                // Without a working check before, a failed check after would mean nothing.
                $baseline = safeshield_pu_health();
                if ( ! $baseline['ok'] ) {
                    return new WP_Error( 'safeshield_pu_baseline', 'The home page check fails before updating (' . $baseline['detail'] . '): nothing changed.', array( 'status' => 409 ) );
                }
                if ( ! WP_Filesystem() ) {
                    return new WP_Error( 'safeshield_pu_fs', 'WordPress cannot write files directly on this server.', array( 'status' => 500 ) );
                }
                global $wp_filesystem;
                $slug   = dirname( $file );
                $source = WP_PLUGIN_DIR . '/' . $slug;
                if ( '.' === $slug || ! is_dir( $source ) ) {
                    return new WP_Error( 'safeshield_pu_single', 'Single-file plugins are not handled.', array( 'status' => 409 ) );
                }

                // Copy of the current version, outside the plugins folder.
                $root = WP_CONTENT_DIR . '/safeshield-rollback';
                if ( ! is_dir( $root ) ) {
                    wp_mkdir_p( $root );
                    file_put_contents( $root . '/.htaccess', "Require all denied\nDeny from all\n" );
                    file_put_contents( $root . '/index.php', "<?php\n" );
                }
                $backup = $root . '/' . $slug . '-' . $entry['installed'];
                if ( is_dir( $backup ) ) {
                    $wp_filesystem->delete( $backup, true );
                }
                wp_mkdir_p( $backup );
                $copied = copy_dir( $source, $backup );
                if ( is_wp_error( $copied ) ) {
                    return new WP_Error( 'safeshield_pu_backup', 'Backup copy failed: ' . $copied->get_error_message(), array( 'status' => 500 ) );
                }

                // Run like a background update: WordPress then leaves the plugin active.
                add_filter( 'wp_doing_cron', '__return_true' );
                $skin   = new Automatic_Upgrader_Skin();
                $result = ( new Plugin_Upgrader( $skin ) )->upgrade( $file );
                remove_filter( 'wp_doing_cron', '__return_true' );
                wp_clean_plugins_cache();
                safeshield_pu_invalidate( $source );
                @set_time_limit( 180 ); // phpcs:ignore

                $data    = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
                $health  = safeshield_pu_health_after_change();
                $restore = null;
                if ( is_wp_error( $result ) || ! $result || ! $health['ok'] ) {
                    $wp_filesystem->delete( $source, true );
                    wp_mkdir_p( $source );
                    $back    = copy_dir( $backup, $source );
                    safeshield_pu_invalidate( $source );
                    $restore = array(
                        'restored' => ! is_wp_error( $back ),
                        'health'   => safeshield_pu_health_after_change(),
                    );
                    $data = get_plugin_data( WP_PLUGIN_DIR . '/' . $file, false, false );
                }
                return rest_ensure_response( array(
                    'plugin'    => $file,
                    'from'      => $entry['installed'],
                    'installed' => isset( $data['Version'] ) ? $data['Version'] : null,
                    'active'    => is_plugin_active( $file ),
                    'upgrader'  => is_wp_error( $result ) ? $result->get_error_message() : (bool) $result,
                    'messages'  => array_slice( $skin->get_upgrade_messages(), -6 ),
                    'health'    => $health,
                    'rollback'  => $restore,
                    'backup'    => str_replace( ABSPATH, '', $backup ),
                ) );
            },
        ),
    ) );
} );
