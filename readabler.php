<?php
/**
 * Readabler settings and per-language accessibility statement link (2.13.0).
 *
 * Readabler keeps its settings in one option per settings tab (mdp_readabler_<tab>_settings),
 * shared by every language. This module:
 *
 * - GET safeshield/v1/readabler lists those options (long text values are reported by length);
 * - POST changes existing keys only (no new keys, scalar values), keeps the previous values in
 *   safeshield_readabler_backup, and honours dry_run;
 * - statement_links {lang: url} replaces Readabler's single "statement_link" with the URL of the
 *   visitor's WPML language on the front end, so the "link" statement type can point to a page
 *   in each language.
 *
 * All routes need manage_options.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_READABLER_OPTION = 'safeshield_readabler';
const SAFESHIELD_READABLER_BACKUP = 'safeshield_readabler_backup';

function safeshield_readabler_state() {
    $value = get_option( SAFESHIELD_READABLER_OPTION );
    $value = is_array( $value ) ? $value : array();
    $links = isset( $value['statement_links'] ) && is_array( $value['statement_links'] ) ? $value['statement_links'] : array();
    return array( 'statement_links' => $links );
}

function safeshield_readabler_option_names() {
    global $wpdb;
    $names = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",
            $wpdb->esc_like( 'mdp_readabler_' ) . '%' . $wpdb->esc_like( '_settings' )
        )
    );
    return array_values( array_filter( (array) $names, function ( $name ) {
        return (bool) preg_match( '/^mdp_readabler_[a-z0-9_]+_settings$/', $name );
    } ) );
}

function safeshield_readabler_summary() {
    $out = array();
    foreach ( safeshield_readabler_option_names() as $name ) {
        $raw = get_option( $name );
        if ( ! is_array( $raw ) ) {
            continue;
        }
        $row = array();
        foreach ( $raw as $key => $value ) {
            if ( is_scalar( $value ) || null === $value ) {
                $text = (string) $value;
                $row[ $key ] = strlen( $text ) > 200 ? array( 'length' => strlen( $text ) ) : $value;
            } else {
                $row[ $key ] = array( 'type' => gettype( $value ), 'length' => strlen( wp_json_encode( $value ) ) );
            }
        }
        $out[ $name ] = $row;
    }
    return $out;
}

function safeshield_readabler_route( $request ) {
    $state = safeshield_readabler_state();
    if ( 'GET' === $request->get_method() ) {
        return array( 'settings' => safeshield_readabler_summary(), 'statement_links' => $state['statement_links'] );
    }
    $params  = (array) $request->get_json_params();
    $dry_run = ! isset( $params['dry_run'] ) || (bool) $params['dry_run'];
    $changes = isset( $params['changes'] ) && is_array( $params['changes'] ) ? $params['changes'] : array();
    $names   = safeshield_readabler_option_names();
    $planned = array();
    $errors  = array();
    $options = array();

    foreach ( $changes as $change ) {
        $option = isset( $change['option'] ) ? (string) $change['option'] : '';
        $key    = isset( $change['key'] ) ? (string) $change['key'] : '';
        $value  = isset( $change['value'] ) ? $change['value'] : null;
        if ( ! in_array( $option, $names, true ) ) {
            $errors[] = "Unknown Readabler option: $option";
            continue;
        }
        if ( ! isset( $options[ $option ] ) ) {
            $options[ $option ] = get_option( $option );
        }
        if ( ! is_array( $options[ $option ] ) || ! array_key_exists( $key, $options[ $option ] ) ) {
            $errors[] = "Unknown key $key in $option";
            continue;
        }
        if ( ! is_string( $value ) && ! is_int( $value ) ) {
            $errors[] = "Value for $option.$key must be given as Readabler stores it (a string such as on/off)";
            continue;
        }
        $old = $options[ $option ][ $key ];
        if ( ! is_scalar( $old ) && null !== $old ) {
            $errors[] = "$option.$key is not a simple value";
            continue;
        }
        $planned[] = array( 'option' => $option, 'key' => $key, 'old' => $old, 'new' => $value );
        $options[ $option ][ $key ] = (string) $value;
    }

    $links = null;
    if ( isset( $params['statement_links'] ) && is_array( $params['statement_links'] ) ) {
        $links = array();
        foreach ( $params['statement_links'] as $lang => $url ) {
            $lang = sanitize_key( $lang );
            $url  = esc_url_raw( (string) $url );
            if ( '' === $lang ) {
                continue;
            }
            if ( '' === $url ) {
                continue;
            }
            if ( ! function_exists( 'safeshield_wpml_language' ) || safeshield_wpml_language( $lang ) ) {
                $links[ $lang ] = $url;
            } else {
                $errors[] = "Unknown language: $lang";
            }
        }
    }

    if ( $errors ) {
        return new WP_Error( 'safeshield_readabler_invalid', implode( '; ', $errors ), array( 'status' => 400 ) );
    }
    $response = array( 'dry_run' => $dry_run, 'changes' => $planned, 'statement_links' => null === $links ? $state['statement_links'] : $links );
    if ( $dry_run ) {
        return $response;
    }

    if ( $planned ) {
        $backup   = get_option( SAFESHIELD_READABLER_BACKUP );
        $backup   = is_array( $backup ) ? $backup : array();
        $backup[] = array( 'time' => current_time( 'mysql' ), 'changes' => $planned );
        update_option( SAFESHIELD_READABLER_BACKUP, array_slice( $backup, -20 ), false );
        foreach ( $options as $option => $value ) {
            update_option( $option, $value );
        }
    }
    if ( null !== $links ) {
        update_option( SAFESHIELD_READABLER_OPTION, array( 'statement_links' => $links ), false );
    }
    $response['saved']    = true;
    $response['settings'] = safeshield_readabler_summary();
    return $response;
}

add_filter( 'option_mdp_readabler_accessibility_statement_settings', function ( $value ) {
    if ( is_admin() || ! is_array( $value ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        return $value;
    }
    $links = safeshield_readabler_state()['statement_links'];
    if ( ! $links ) {
        return $value;
    }
    $lang = apply_filters( 'wpml_current_language', null );
    if ( $lang && isset( $links[ $lang ] ) ) {
        $value['statement_link'] = $links[ $lang ];
    }
    return $value;
} );

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/readabler', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_readabler_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );
