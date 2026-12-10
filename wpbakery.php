<?php
/** Authenticated WPBakery document reads and guarded updates. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function safeshield_wpb_document( $id ) {
    $post = get_post( $id );
    if ( ! $post || in_array( $post->post_type, array( 'revision', 'attachment' ), true ) ) {
        return new WP_Error( 'wpb_missing', 'Content not found.', array( 'status' => 404 ) );
    }
    if ( ! current_user_can( 'edit_post', $id ) ) {
        return new WP_Error( 'wpb_forbidden', 'Cannot edit this content.', array( 'status' => 403 ) );
    }
    return array(
        'id' => $post->ID, 'type' => $post->post_type, 'status' => $post->post_status,
        'title' => $post->post_title, 'modified_gmt' => $post->post_modified_gmt,
        'content' => $post->post_content,
        'builder_enabled' => get_post_meta( $id, '_wpb_vc_js_status', true ),
        'custom_css' => get_post_meta( $id, '_wpb_post_custom_css', true ),
        'shortcodes_custom_css' => get_post_meta( $id, '_wpb_shortcodes_custom_css', true ),
    );
}

function safeshield_wpb_hash( $document ) { return hash( 'sha256', serialize( $document ) ); }

function safeshield_wpb_route( $request ) {
    $id = absint( $request['id'] );
    $before = safeshield_wpb_document( $id );
    if ( is_wp_error( $before ) ) { return $before; }
    if ( 'GET' === $request->get_method() ) {
        return array( 'document' => $before, 'hash' => safeshield_wpb_hash( $before ), 'wpbakery_active' => defined( 'WPB_VC_VERSION' ) );
    }
    if ( ! defined( 'WPB_VC_VERSION' ) ) {
        return new WP_Error( 'wpb_inactive', 'WPBakery is not active.', array( 'status' => 501 ) );
    }
    if ( ! is_string( $request['expected_hash'] ) || ! hash_equals( safeshield_wpb_hash( $before ), $request['expected_hash'] ) ) {
        return new WP_Error( 'wpb_conflict', 'Document changed. Read it again before updating.', array( 'status' => 409 ) );
    }
    $input = $request->get_json_params();
    $has_content = array_key_exists( 'content', $input );
    $replacements = isset( $input['replacements'] ) ? $input['replacements'] : array();
    if ( ( $has_content && $replacements ) || ( ! $has_content && ! $replacements && ! array_key_exists( 'custom_css', $input ) && ! array_key_exists( 'shortcodes_custom_css', $input ) ) ) {
        return new WP_Error( 'wpb_invalid', 'Provide content or exact replacements, and/or CSS.', array( 'status' => 400 ) );
    }
    $next = $before;
    if ( $has_content ) {
        if ( ! is_string( $input['content'] ) ) { return new WP_Error( 'wpb_invalid', 'Content must be a string.', array( 'status' => 400 ) ); }
        $next['content'] = $input['content'];
    }
    if ( ! is_array( $replacements ) || count( $replacements ) > 100 ) { return new WP_Error( 'wpb_invalid', 'At most 100 replacements are allowed.', array( 'status' => 400 ) ); }
    foreach ( $replacements as $replacement ) {
        if ( ! is_array( $replacement ) || ! isset( $replacement['old'], $replacement['new'], $replacement['expected_count'] ) || ! is_string( $replacement['old'] ) || '' === $replacement['old'] || ! is_string( $replacement['new'] ) || ! is_int( $replacement['expected_count'] ) || $replacement['expected_count'] < 1 ) {
            return new WP_Error( 'wpb_invalid', 'Each replacement requires old, new and positive expected_count.', array( 'status' => 400 ) );
        }
        if ( substr_count( $next['content'], $replacement['old'] ) !== $replacement['expected_count'] ) {
            return new WP_Error( 'wpb_match_conflict', 'Replacement occurrence count does not match.', array( 'status' => 409 ) );
        }
        $next['content'] = str_replace( $replacement['old'], $replacement['new'], $next['content'] );
    }
    $meta_keys = array( 'custom_css' => '_wpb_post_custom_css', 'shortcodes_custom_css' => '_wpb_shortcodes_custom_css' );
    foreach ( $meta_keys as $key => $meta_key ) {
        if ( array_key_exists( $key, $input ) ) {
            if ( ! is_string( $input[$key] ) ) { return new WP_Error( 'wpb_invalid', 'CSS must be a string.', array( 'status' => 400 ) ); }
            $next[$key] = $input[$key];
        }
    }
    foreach ( array( 'content', 'custom_css', 'shortcodes_custom_css' ) as $key ) {
        if ( strlen( $next[$key] ) > 2 * 1024 * 1024 ) { return new WP_Error( 'wpb_size', 'Document field exceeds 2 MiB.', array( 'status' => 413 ) ); }
    }
    // Refuse silent KSES filtering. Raw builder HTML/CSS needs the normal WP capability.
    if ( ! current_user_can( 'unfiltered_html' ) ) { return new WP_Error( 'wpb_html_permission', 'Unfiltered HTML capability is required.', array( 'status' => 403 ) ); }
    $changed = array();
    foreach ( array( 'content', 'custom_css', 'shortcodes_custom_css' ) as $key ) { if ( $next[$key] !== $before[$key] ) { $changed[] = $key; } }
    if ( ! empty( $input['dry_run'] ) || ! $changed ) {
        return array( 'dry_run' => ! empty( $input['dry_run'] ), 'changed_fields' => $changed, 'document' => $next, 'hash' => safeshield_wpb_hash( $before ) );
    }
    if ( 'publish' === $before['status'] && empty( $input['allow_published_updates'] ) ) {
        return new WP_Error( 'wpb_live_blocked', 'Published updates are disabled.', array( 'status' => 403 ) );
    }
    $backup = 'safeshield_wpb_backup_' . wp_generate_uuid4();
    if ( ! add_option( $backup, array( 'created' => gmdate( 'c' ), 'document' => $before ), '', false ) ) {
        return new WP_Error( 'wpb_backup', 'Backup could not be saved; update cancelled.', array( 'status' => 500 ) );
    }
    if ( in_array( 'content', $changed, true ) ) {
        $result = wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $next['content'] ) ), true );
        if ( is_wp_error( $result ) ) { return $result; }
    }
    foreach ( $meta_keys as $key => $meta_key ) { if ( in_array( $key, $changed, true ) ) { update_post_meta( $id, $meta_key, wp_slash( $next[$key] ) ); } }
    clean_post_cache( $id );
    $after = safeshield_wpb_document( $id );
    $ok = ! is_wp_error( $after );
    foreach ( array( 'content', 'custom_css', 'shortcodes_custom_css', 'builder_enabled', 'status', 'title' ) as $key ) {
        if ( ! $ok || $after[$key] !== $next[$key] ) { $ok = false; break; }
    }
    if ( ! $ok ) {
        // Keep the backup even if a third-party save hook also prevents restoration.
        wp_update_post( wp_slash( array( 'ID' => $id, 'post_content' => $before['content'] ) ) );
        foreach ( $meta_keys as $key => $meta_key ) { update_post_meta( $id, $meta_key, wp_slash( $before[$key] ) ); }
        return new WP_Error( 'wpb_readback', 'Readback mismatch; restoration attempted. Inspect document before retrying. Backup: ' . $backup, array( 'status' => 500 ) );
    }
    return array( 'backup_id' => $backup, 'changed_fields' => $changed, 'document' => $after, 'hash' => safeshield_wpb_hash( $after ) );
}

add_action( 'rest_api_init', function() {
    register_rest_route( 'safeshield/v1', '/wpbakery/(?P<id>\d+)', array(
        'methods' => array( 'GET', 'POST' ), 'callback' => 'safeshield_wpb_route',
        'permission_callback' => function() { return current_user_can( 'manage_options' ); },
    ) );
} );
