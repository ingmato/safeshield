<?php
/** Halstein portfolio support. Does not alter theme files or shared options. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function safeshield_halstein_type_args( $args, $type ) {
    if ( 'portfolio-item' === $type ) {
        $args['show_in_rest'] = true;
        $args['rest_base'] = 'portfolio-item';
        $args['rest_namespace'] = 'wp/v2';
    }
    return $args;
}
add_filter( 'register_post_type_args', 'safeshield_halstein_type_args', 100, 2 );

function safeshield_halstein_tax_args( $args, $taxonomy ) {
    if ( in_array( $taxonomy, array( 'portfolio-category', 'portfolio-tag' ), true ) ) {
        $args['show_in_rest'] = true;
        $args['rest_base'] = $taxonomy;
        $args['rest_namespace'] = 'wp/v2';
    }
    return $args;
}
add_filter( 'register_taxonomy_args', 'safeshield_halstein_tax_args', 100, 2 );

/** Choices verified against the installed Halstein portfolio editor. */
function safeshield_halstein_fields() {
    return array(
        'qodef_portfolio_single_layout' => array( '', 'custom', 'gallery-big', 'gallery-small', 'images-big', 'images-small', 'masonry-big', 'masonry-small', 'slider-big', 'slider-small' ),
        'qodef_portfolio_columns_number' => array( '', '1', '2', '3', '4', '5', '6' ),
        'qodef_portfolio_space_between_items' => array( '', 'enormous', 'huge', 'large', 'medium', 'normal', 'small', 'tiny', 'no' ),
        'qodef_portfolio_single_back_to_link' => 'page_id',
        'qodef_portfolio_list_image' => 'image_id',
        'qodef_masonry_image_dimension_portfolio_item' => array( '', 'halstein_core_image_size_square', 'halstein_core_image_size_landscape', 'halstein_core_image_size_portrait', 'halstein_core_image_size_huge-square' ),
        'qodef_portfolio_item_padding' => 'spacing',
        'qodef_portfolio_single_external_link' => 'url',
        'qodef_portfolio_single_external_link_target' => array( '', '_self', '_blank' ),
    );
}

function safeshield_halstein_error( $message, $status = 400 ) {
    return new WP_Error( 'halstein_portfolio', $message, array( 'status' => $status ) );
}

function safeshield_halstein_permission( $request ) {
    $post = get_post( (int) $request['id'] );
    if ( ! $post || 'portfolio-item' !== $post->post_type ) {
        return safeshield_halstein_error( 'Halstein portfolio item not found.', 404 );
    }
    return current_user_can( 'edit_post', $post->ID );
}

function safeshield_halstein_snapshot( $id ) {
    $post = get_post( $id );
    $meta = array();
    foreach ( get_post_meta( $id ) as $key => $values ) {
        if ( 0 === strpos( $key, 'qodef_' ) ) {
            $meta[$key] = array_map( 'maybe_unserialize', $values );
        }
    }
    ksort( $meta );
    return array( 'id' => $id, 'type' => $post->post_type, 'status' => $post->post_status, 'modified_gmt' => $post->post_modified_gmt, 'settings' => $meta );
}

function safeshield_halstein_hash( $snapshot ) { return hash( 'sha256', serialize( $snapshot ) ); }

function safeshield_halstein_value( $key, $value ) {
    $fields = safeshield_halstein_fields();
    if ( ! array_key_exists( $key, $fields ) || ! is_string( $value ) ) {
        return safeshield_halstein_error( 'Only supported scalar portfolio settings can be changed. Complex media/info repeaters and shared theme options are not writable here.' );
    }
    $rule = $fields[$key];
    if ( is_array( $rule ) ) {
        return in_array( $value, $rule, true ) ? $value : safeshield_halstein_error( 'Invalid choice for ' . $key );
    }
    if ( '' === $value ) { return ''; }
    if ( 'url' === $rule ) {
        return preg_match( '#^https?://#i', $value ) && esc_url_raw( $value, array( 'http', 'https' ) ) === $value ? $value : safeshield_halstein_error( 'Use an absolute HTTP(S) URL.' );
    }
    if ( 'spacing' === $rule ) {
        return preg_match( '/^\s*(?:0|\d+(?:\.\d+)?(?:px|em|rem|%))(?:\s+(?:0|\d+(?:\.\d+)?(?:px|em|rem|%))){0,3}\s*$/', $value ) ? $value : safeshield_halstein_error( 'Use one to four nonnegative CSS spacing values.' );
    }
    if ( ! ctype_digit( $value ) || (int) $value < 1 ) { return safeshield_halstein_error( 'Invalid referenced ID.' ); }
    if ( 'page_id' === $rule && 'page' !== get_post_type( (int) $value ) ) { return safeshield_halstein_error( 'Back link must reference an existing page.' ); }
    if ( 'image_id' === $rule && ! wp_attachment_is_image( (int) $value ) ) { return safeshield_halstein_error( 'List image must reference an existing image.' ); }
    return $value;
}

function safeshield_halstein_settings( $request ) {
    $id = (int) $request['id'];
    $before = safeshield_halstein_snapshot( $id );
    $hash = safeshield_halstein_hash( $before );
    if ( 'GET' === $request->get_method() ) {
        return array( 'document' => $before, 'hash' => $hash, 'writable_fields' => safeshield_halstein_fields(), 'settings_values_are_arrays' => true );
    }
    $input = $request->get_json_params();
    if ( ! is_array( $input ) || empty( $input['expected_hash'] ) || ! is_string( $input['expected_hash'] ) || ! hash_equals( $hash, $input['expected_hash'] ) ) { return safeshield_halstein_error( 'Stale or missing hash. Inspect again.', 409 ); }
    if ( ! isset( $input['settings'] ) || ! is_array( $input['settings'] ) || ! count( $input['settings'] ) ) { return safeshield_halstein_error( 'Supply settings to update.' ); }
    $dry = ! isset( $input['dry_run'] ) || true === $input['dry_run'];
    if ( isset( $input['dry_run'] ) && ! is_bool( $input['dry_run'] ) ) { return safeshield_halstein_error( 'dry_run must be boolean.' ); }
    if ( ! $dry && 'publish' === $before['status'] && empty( $input['allow_published_updates'] ) ) { return safeshield_halstein_error( 'Published updates are blocked.', 403 ); }
    $next = $before;
    $changed = array();
    foreach ( $input['settings'] as $key => $value ) {
        $valid = safeshield_halstein_value( $key, $value );
        if ( is_wp_error( $valid ) ) { return $valid; }
        if ( isset( $before['settings'][$key] ) && count( $before['settings'][$key] ) !== 1 ) { return safeshield_halstein_error( 'Multiple meta rows found; inspect before editing.' ); }
        if ( ! isset( $before['settings'][$key] ) || array( $valid ) !== $before['settings'][$key] ) {
            $next['settings'][$key] = array( $valid );
            $changed[] = $key;
        }
    }
    ksort( $next['settings'] );
    if ( $dry || ! count( $changed ) ) { return array( 'dry_run' => $dry, 'changed_fields' => $changed, 'document' => $next, 'hash' => $hash ); }
    $backup = 'safeshield_halstein_backup_' . wp_generate_uuid4();
    if ( ! add_option( $backup, array( 'created' => gmdate( 'c' ), 'document' => $before ), '', false ) ) { return safeshield_halstein_error( 'Backup failed; update cancelled.', 500 ); }
    if ( ! hash_equals( $hash, safeshield_halstein_hash( safeshield_halstein_snapshot( $id ) ) ) ) { return safeshield_halstein_error( 'Concurrent change; update cancelled.', 409 ); }
    foreach ( $changed as $key ) { update_post_meta( $id, $key, wp_slash( $input['settings'][$key] ) ); }
    clean_post_cache( $id );
    $after = safeshield_halstein_snapshot( $id );
    if ( $after['settings'] !== $next['settings'] ) {
        foreach ( $changed as $key ) {
            delete_post_meta( $id, $key );
            if ( isset( $before['settings'][$key] ) ) { foreach ( $before['settings'][$key] as $old ) { add_post_meta( $id, $key, wp_slash( $old ) ); } }
        }
        clean_post_cache( $id );
        return safeshield_halstein_error( 'Readback mismatch; restoration attempted. Inspect before retrying. Backup: ' . $backup, 500 );
    }
    return array( 'backup_id' => $backup, 'changed_fields' => $changed, 'document' => $after, 'hash' => safeshield_halstein_hash( $after ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/halstein-portfolio/(?P<id>\d+)/settings', array(
        'methods' => array( 'GET', 'POST' ),
        'callback' => 'safeshield_halstein_settings',
        'permission_callback' => 'safeshield_halstein_permission',
    ) );
} );
