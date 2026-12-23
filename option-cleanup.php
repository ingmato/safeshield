<?php
/**
 * Removes a script injected into a known plugin option, keeping an inert copy.
 *
 * POST safeshield/v1/security/injected-option {"option":"litespeed.cdn_setup._summary"}
 *      dry run (default): shows the stored value and its sha256, changes nothing.
 * POST ... {"option":"...","dry_run":false,"sha256":"<from the dry run>"}
 *      copies the value to `safeshield_removed_options` and deletes the option.
 *
 * Only options listed below can be removed, only while they contain a <script> tag, and only
 * if the value is still the one seen in the dry run. The plugin rebuilds the option by itself.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Status data LiteSpeed Cache rebuilds on demand; abused through CVE-2023-40000. */
function safeshield_oc_allowed() {
    return array( 'litespeed.cdn_setup._summary' );
}

/** The value as stored, bypassing filters and object cache. Null when the row is missing. */
function safeshield_oc_raw( $option ) {
    global $wpdb;
    $value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
    return null === $value ? null : (string) $value;
}

function safeshield_oc_error( $message, $status ) {
    return new WP_Error( 'safeshield_option_cleanup', $message, array( 'status' => $status ) );
}

function safeshield_oc_remove( $request ) {
    $option = (string) $request->get_param( 'option' );
    if ( ! in_array( $option, safeshield_oc_allowed(), true ) ) {
        return safeshield_oc_error( 'This option cannot be removed. Allowed: ' . implode( ', ', safeshield_oc_allowed() ), 400 );
    }
    $value = safeshield_oc_raw( $option );
    if ( null === $value ) {
        return safeshield_oc_error( 'The option does not exist.', 404 );
    }
    if ( ! preg_match( '/<\s*script\b/i', $value ) ) {
        return safeshield_oc_error( 'The option contains no script tag: nothing to remove.', 409 );
    }
    $sha = hash( 'sha256', $value );
    if ( false !== $request->get_param( 'dry_run' ) ) {
        return rest_ensure_response( array( 'dry_run' => true, 'option' => $option, 'value' => $value, 'sha256' => $sha ) );
    }
    if ( ! hash_equals( $sha, (string) $request->get_param( 'sha256' ) ) ) {
        return safeshield_oc_error( 'sha256 does not match the stored value: run the dry run again.', 409 );
    }

    // Base64 keeps the copy inert wherever it may be printed.
    $copies   = get_option( 'safeshield_removed_options', array() );
    $copies   = is_array( $copies ) ? $copies : array();
    $copies[] = array( 'option' => $option, 'removed' => gmdate( 'c' ), 'sha256' => $sha, 'base64' => base64_encode( $value ) ); // phpcs:ignore
    update_option( 'safeshield_removed_options', $copies, false );
    $saved = get_option( 'safeshield_removed_options' );
    $last  = is_array( $saved ) ? end( $saved ) : array();
    if ( ! isset( $last['base64'] ) || base64_decode( $last['base64'] ) !== $value ) { // phpcs:ignore
        return safeshield_oc_error( 'The copy could not be saved: nothing was removed.', 500 );
    }

    delete_option( $option );
    $after = safeshield_oc_raw( $option );
    if ( null !== $after && preg_match( '/<\s*script\b/i', $after ) ) {
        return safeshield_oc_error( 'The option is still there after the removal.', 500 );
    }
    return rest_ensure_response( array( 'dry_run' => false, 'option' => $option, 'removed' => true, 'sha256' => $sha, 'copy_in' => 'safeshield_removed_options' ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/security/injected-option', array(
        'methods'             => 'POST',
        'callback'            => 'safeshield_oc_remove',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
        'args'                => array(
            'option'  => array( 'type' => 'string', 'required' => true ),
            'dry_run' => array( 'type' => 'boolean', 'default' => true ),
            'sha256'  => array( 'type' => 'string', 'default' => '' ),
        ),
    ) );
} );
