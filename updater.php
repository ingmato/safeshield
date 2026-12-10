<?php
/**
 * Self-update from GitHub releases.
 *
 * WordPress asks for plugin updates through the `update_plugins` transient. This file
 * answers for Safeshield with the latest release of the public GitHub repository below:
 * the release tag is the version (v2.20.0 or 2.20.0) and the release must carry an asset
 * named safeshield-<version>.zip whose top folder is `safeshield/`.
 *
 * Automatic background updates are switched on for this plugin only. To stop them on one
 * site, define SAFESHIELD_AUTO_UPDATE as false in wp-config.php (the update is then only
 * offered in Plugins). To point a site elsewhere, define SAFESHIELD_UPDATE_REPO.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

if ( ! defined( 'SAFESHIELD_UPDATE_REPO' ) ) {
    define( 'SAFESHIELD_UPDATE_REPO', 'ingmato/safeshield' );
}

define( 'SAFESHIELD_PLUGIN_BASENAME', 'safeshield/safeshield.php' );

function safeshield_current_version() {
    if ( ! function_exists( 'get_plugin_data' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $data = get_plugin_data( WP_PLUGIN_DIR . '/' . SAFESHIELD_PLUGIN_BASENAME, false, false );
    return isset( $data['Version'] ) ? $data['Version'] : '0';
}

/** Latest release as array( version, package, url, body, published ), cached for 6 hours. */
function safeshield_latest_release( $force = false ) {
    $cached = get_site_transient( 'safeshield_latest_release' );
    if ( ! $force && is_array( $cached ) ) {
        return $cached;
    }
    $response = wp_remote_get(
        'https://api.github.com/repos/' . SAFESHIELD_UPDATE_REPO . '/releases/latest',
        array(
            'timeout' => 10,
            'headers' => array(
                'Accept'     => 'application/vnd.github+json',
                'User-Agent' => 'Safeshield-Updater',
            ),
        )
    );
    if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
        // Remember the failure briefly so a GitHub outage does not slow every admin page.
        set_site_transient( 'safeshield_latest_release', array(), 30 * MINUTE_IN_SECONDS );
        return array();
    }
    $json    = json_decode( wp_remote_retrieve_body( $response ), true );
    $version = isset( $json['tag_name'] ) ? ltrim( (string) $json['tag_name'], 'vV' ) : '';
    $package = '';
    foreach ( isset( $json['assets'] ) ? (array) $json['assets'] : array() as $asset ) {
        if ( isset( $asset['name'], $asset['browser_download_url'] ) && 'safeshield-' . $version . '.zip' === $asset['name'] ) {
            $package = $asset['browser_download_url'];
            break;
        }
    }
    $release = array();
    if ( '' !== $version && '' !== $package && 0 === strpos( $package, 'https://github.com/' ) ) {
        $release = array(
            'version'   => $version,
            'package'   => $package,
            'url'       => isset( $json['html_url'] ) ? $json['html_url'] : 'https://github.com/' . SAFESHIELD_UPDATE_REPO,
            'body'      => isset( $json['body'] ) ? (string) $json['body'] : '',
            'published' => isset( $json['published_at'] ) ? $json['published_at'] : '',
        );
    }
    set_site_transient( 'safeshield_latest_release', $release, 6 * HOUR_IN_SECONDS );
    return $release;
}

add_filter( 'pre_set_site_transient_update_plugins', function ( $transient ) {
    if ( ! is_object( $transient ) ) {
        return $transient;
    }
    $release = safeshield_latest_release();
    if ( empty( $release ) ) {
        return $transient;
    }
    $item = (object) array(
        'id'          => SAFESHIELD_UPDATE_REPO,
        'slug'        => 'safeshield',
        'plugin'      => SAFESHIELD_PLUGIN_BASENAME,
        'new_version' => $release['version'],
        'url'         => $release['url'],
        'package'     => $release['package'],
        'tested'      => get_bloginfo( 'version' ),
    );
    if ( version_compare( $release['version'], safeshield_current_version(), '>' ) ) {
        $transient->response[ SAFESHIELD_PLUGIN_BASENAME ] = $item;
    } else {
        // Also drops a same-named WordPress.org plugin that could otherwise replace ours.
        unset( $transient->response[ SAFESHIELD_PLUGIN_BASENAME ] );
        $item->package = '';
        $transient->no_update[ SAFESHIELD_PLUGIN_BASENAME ] = $item;
    }
    return $transient;
} );

// "View details" popup in Plugins.
add_filter( 'plugins_api', function ( $result, $action, $args ) {
    if ( 'plugin_information' !== $action || ! isset( $args->slug ) || 'safeshield' !== $args->slug ) {
        return $result;
    }
    $release = safeshield_latest_release();
    if ( empty( $release ) ) {
        return $result;
    }
    return (object) array(
        'name'          => 'Safeshield',
        'slug'          => 'safeshield',
        'version'       => $release['version'],
        'author'        => 'Safeshield',
        'homepage'      => $release['url'],
        'download_link' => $release['package'],
        'last_updated'  => $release['published'],
        'sections'      => array( 'changelog' => wpautop( esc_html( $release['body'] ) ) ),
    );
}, 10, 3 );

// Keep the folder name `safeshield` whatever the ZIP's top folder is called.
add_filter( 'upgrader_source_selection', function ( $source, $remote_source, $upgrader, $hook_extra = array() ) {
    if ( empty( $hook_extra['plugin'] ) || SAFESHIELD_PLUGIN_BASENAME !== $hook_extra['plugin'] ) {
        return $source;
    }
    $wanted = trailingslashit( $remote_source ) . 'safeshield/';
    if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
        return $source;
    }
    global $wp_filesystem;
    if ( $wp_filesystem && $wp_filesystem->move( $source, $wanted, true ) ) {
        return $wanted;
    }
    return new WP_Error( 'safeshield_update', 'Could not rename the update folder to safeshield.' );
}, 10, 4 );

// Background auto-updates for Safeshield only.
add_filter( 'auto_update_plugin', function ( $update, $item ) {
    if ( isset( $item->plugin ) && SAFESHIELD_PLUGIN_BASENAME === $item->plugin ) {
        return ! ( defined( 'SAFESHIELD_AUTO_UPDATE' ) && false === SAFESHIELD_AUTO_UPDATE );
    }
    return $update;
}, 10, 2 );

// Clear the cached release after an update so the new version is compared at once.
add_action( 'upgrader_process_complete', function ( $upgrader, $options ) {
    if ( isset( $options['type'], $options['plugins'] ) && 'plugin' === $options['type'] && in_array( SAFESHIELD_PLUGIN_BASENAME, (array) $options['plugins'], true ) ) {
        delete_site_transient( 'safeshield_latest_release' );
    }
}, 10, 2 );

// REST: let the MCP check the update state and force a new check.
add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/update-status', array(
        'methods'             => 'GET',
        'callback'            => function ( $request ) {
            $force   = rest_sanitize_boolean( $request->get_param( 'refresh' ) );
            $release = safeshield_latest_release( $force );
            if ( $force ) {
                delete_site_transient( 'update_plugins' );
                wp_update_plugins();
            }
            $current = safeshield_current_version();
            // What WordPress itself holds: the Plugins page and auto-updates read only this.
            $wp_cache = get_site_transient( 'update_plugins' );
            $wp_entry = null;
            if ( is_object( $wp_cache ) ) {
                $in_response = isset( $wp_cache->response[ SAFESHIELD_PLUGIN_BASENAME ] );
                $item        = $in_response ? $wp_cache->response[ SAFESHIELD_PLUGIN_BASENAME ] : ( isset( $wp_cache->no_update[ SAFESHIELD_PLUGIN_BASENAME ] ) ? $wp_cache->no_update[ SAFESHIELD_PLUGIN_BASENAME ] : null );
                $wp_entry    = array(
                    'listed_as'    => $in_response ? 'update' : ( $item ? 'no_update' : 'missing' ),
                    'new_version'  => ( $item && isset( $item->new_version ) ) ? $item->new_version : null,
                    'package'      => ( $item && ! empty( $item->package ) ) ? $item->package : null,
                    'last_checked' => isset( $wp_cache->last_checked ) ? gmdate( 'c', (int) $wp_cache->last_checked ) : null,
                );
            }
            $hooked = array();
            global $wp_filter;
            if ( isset( $wp_filter['pre_set_site_transient_update_plugins'] ) ) {
                foreach ( $wp_filter['pre_set_site_transient_update_plugins']->callbacks as $priority => $callbacks ) {
                    $hooked[] = $priority . ':' . count( $callbacks );
                }
            }
            return rest_ensure_response( array(
                'wp_update_cache'  => $wp_entry,
                'transient_hooks'  => $hooked,
                'can_update'       => current_user_can( 'update_plugins' ) && ! ( defined( 'DISALLOW_FILE_MODS' ) && DISALLOW_FILE_MODS ),
                'repo'             => SAFESHIELD_UPDATE_REPO,
                'installed'        => $current,
                'latest'           => isset( $release['version'] ) ? $release['version'] : null,
                'update_available' => ! empty( $release ) && version_compare( $release['version'], $current, '>' ),
                'auto_update'      => ! ( defined( 'SAFESHIELD_AUTO_UPDATE' ) && false === SAFESHIELD_AUTO_UPDATE ),
                'next_wp_check'    => ( $next = wp_next_scheduled( 'wp_update_plugins' ) ) ? gmdate( 'c', $next ) : null,
            ) );
        },
        'permission_callback' => function () {
            return current_user_can( 'update_plugins' );
        },
        'args'                => array(
            'refresh' => array( 'type' => 'boolean', 'default' => false ),
        ),
    ) );

    // REST: install the latest release now instead of waiting for WordPress' background run.
    register_rest_route( 'safeshield/v1', '/update-now', array(
        'methods'             => 'POST',
        'callback'            => function () {
            $before  = safeshield_current_version();
            $release = safeshield_latest_release( true );
            if ( empty( $release ) || ! version_compare( $release['version'], $before, '>' ) ) {
                return rest_ensure_response( array( 'updated' => false, 'installed' => $before, 'latest' => isset( $release['version'] ) ? $release['version'] : null ) );
            }
            delete_site_transient( 'update_plugins' );
            wp_update_plugins();
            require_once ABSPATH . 'wp-admin/includes/file.php';
            require_once ABSPATH . 'wp-admin/includes/misc.php';
            require_once ABSPATH . 'wp-admin/includes/plugin.php';
            require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
            $was_active = is_plugin_active( SAFESHIELD_PLUGIN_BASENAME );
            $skin       = new Automatic_Upgrader_Skin();
            $result     = ( new Plugin_Upgrader( $skin ) )->upgrade( SAFESHIELD_PLUGIN_BASENAME );
            // Plugin_Upgrader deactivates an active plugin outside cron. Re-add it to the active
            // list directly: activate_plugin() would load the new files next to the old ones.
            if ( $was_active && ! is_plugin_active( SAFESHIELD_PLUGIN_BASENAME ) ) {
                $active   = (array) get_option( 'active_plugins', array() );
                $active[] = SAFESHIELD_PLUGIN_BASENAME;
                update_option( 'active_plugins', array_values( array_unique( $active ) ) );
            }
            if ( is_wp_error( $result ) || ! $result ) {
                $messages = $skin->get_upgrade_messages();
                return new WP_Error( 'safeshield_update_failed', is_wp_error( $result ) ? $result->get_error_message() : implode( ' | ', $messages ), array( 'status' => 500 ) );
            }
            $data = get_plugin_data( WP_PLUGIN_DIR . '/' . SAFESHIELD_PLUGIN_BASENAME, false, false );
            return rest_ensure_response( array(
                'updated'   => true,
                'from'      => $before,
                'installed' => isset( $data['Version'] ) ? $data['Version'] : null,
                'active'    => is_plugin_active( SAFESHIELD_PLUGIN_BASENAME ),
            ) );
        },
        'permission_callback' => function () {
            return current_user_can( 'update_plugins' );
        },
    ) );
} );
