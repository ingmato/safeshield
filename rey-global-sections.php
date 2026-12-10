<?php
/** Authenticated inspection and heading edits for existing Rey global sections. */
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_rey_error( $message, $status = 400 ) {
    return new WP_Error( 'safeshield_rey_global_section', $message, array( 'status' => $status ) );
}

function safeshield_rey_section_permission( $request ) {
    if ( ! is_user_logged_in() ) {
        return safeshield_rey_error( 'Authentication required.', 401 );
    }
    if ( ! post_type_exists( 'rey-global-sections' ) ) {
        return safeshield_rey_error( 'Rey global sections are unavailable.', 404 );
    }
    if ( ! isset( $request['id'] ) ) {
        $type = get_post_type_object( 'rey-global-sections' );
        return current_user_can( $type->cap->edit_posts );
    }
    $post = get_post( (int) $request['id'] );
    if ( ! $post || 'rey-global-sections' !== $post->post_type || in_array( $post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
        return safeshield_rey_error( 'Rey global section not found.', 404 );
    }
    return current_user_can( 'edit_post', $post->ID );
}

function safeshield_rey_section_info( $post ) {
    return array(
        'id' => (int) $post->ID,
        'title' => $post->post_title,
        'slug' => $post->post_name,
        'status' => $post->post_status,
        'modified_gmt' => $post->post_modified_gmt,
    );
}

function safeshield_rey_sections_list( $request ) {
    $page = (int) $request['page'];
    $per_page = (int) $request['per_page'];
    $sections = get_posts( array(
        'post_type' => 'rey-global-sections',
        'post_status' => array( 'publish', 'private', 'draft', 'pending', 'future' ),
        'posts_per_page' => $per_page,
        'paged' => $page,
        'orderby' => 'ID',
        'order' => 'ASC',
    ) );
    $items = array();
    foreach ( $sections as $section ) {
        if ( current_user_can( 'edit_post', $section->ID ) ) {
            $items[] = safeshield_rey_section_info( $section );
        }
    }
    return array( 'items' => $items, 'page' => $page, 'per_page' => $per_page, 'has_more' => count( $sections ) === $per_page );
}

function safeshield_rey_section_snapshot( $id ) {
    $rows = get_post_meta( $id, '_elementor_data', false );
    if ( 1 !== count( $rows ) || ! is_string( $rows[0] ) ) {
        return safeshield_rey_error( 'Expected one Elementor document for this section.', 409 );
    }
    $elements = json_decode( $rows[0] );
    if ( ! is_array( $elements ) ) {
        return safeshield_rey_error( 'The section contains invalid Elementor data.', 409 );
    }
    $document = safeshield_rey_section_info( get_post( $id ) );
    $document['page_settings'] = get_post_meta( $id, '_elementor_page_settings', true );
    $hash = hash( 'sha256', serialize( array( $document, $rows[0] ) ) );
    $document['elements'] = $elements;
    return array( 'document' => $document, 'hash' => $hash, 'raw' => $rows[0] );
}

function safeshield_rey_section_read( $request ) {
    $snapshot = safeshield_rey_section_snapshot( (int) $request['id'] );
    if ( is_wp_error( $snapshot ) ) {
        return $snapshot;
    }
    return array( 'document' => $snapshot['document'], 'hash' => $snapshot['hash'] );
}

function safeshield_rey_find_elements( $elements, $element_id ) {
    $matches = array();
    foreach ( $elements as $element ) {
        if ( ! is_object( $element ) ) {
            continue;
        }
        if ( isset( $element->id ) && $element_id === $element->id ) {
            $matches[] = $element;
        }
        if ( isset( $element->elements ) && is_array( $element->elements ) ) {
            $matches = array_merge( $matches, safeshield_rey_find_elements( $element->elements, $element_id ) );
        }
    }
    return $matches;
}

function safeshield_rey_section_update_heading( $request ) {
    $id = (int) $request['id'];
    $input = $request->get_json_params();
    if ( ! is_array( $input ) || array_diff( array_keys( $input ), array( 'element_id', 'title', 'expected_hash', 'dry_run', 'allow_published_updates' ) ) ) {
        return safeshield_rey_error( 'Only the selected heading title can be updated.' );
    }
    $element_id = $input['element_id'] ?? '';
    $title = $input['title'] ?? '';
    $expected_hash = $input['expected_hash'] ?? '';
    $dry_run = $input['dry_run'] ?? true;
    $allow_published = $input['allow_published_updates'] ?? false;
    if ( ! is_string( $element_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{1,64}$/D', $element_id )
        || ! is_string( $title ) || '' === $title || strlen( $title ) > 1000 || sanitize_text_field( $title ) !== $title
        || ! is_string( $expected_hash ) || ! is_bool( $dry_run ) || ! is_bool( $allow_published ) ) {
        return safeshield_rey_error( 'Supply a valid element ID, plain-text title and inspection hash.' );
    }
    $before = safeshield_rey_section_snapshot( $id );
    if ( is_wp_error( $before ) ) {
        return $before;
    }
    if ( ! hash_equals( $before['hash'], $expected_hash ) ) {
        return safeshield_rey_error( 'Stale inspection hash. Read the section again.', 409 );
    }
    if ( ! $dry_run && 'publish' === $before['document']['status'] && ! $allow_published ) {
        return safeshield_rey_error( 'Published updates are blocked for this profile.', 403 );
    }

    $elements = json_decode( $before['raw'] );
    $matches = safeshield_rey_find_elements( $elements, $element_id );
    if ( 1 !== count( $matches ) || ( $matches[0]->elType ?? '' ) !== 'widget'
        || ( $matches[0]->widgetType ?? '' ) !== 'heading' || ! is_string( $matches[0]->settings->title ?? null ) ) {
        return safeshield_rey_error( 'The ID must identify one Elementor Heading widget with a saved title.', 409 );
    }
    $old_title = $matches[0]->settings->title;
    $change = array( 'element_id' => $element_id, 'before' => $old_title, 'after' => $title );
    if ( $dry_run || $old_title === $title ) {
        return array( 'dry_run' => $dry_run, 'changed' => false, 'change' => $change, 'hash' => $before['hash'] );
    }
    $matches[0]->settings->title = $title;
    $encoded = wp_json_encode( $elements );
    if ( false === $encoded ) {
        return safeshield_rey_error( 'The updated Elementor data could not be encoded.', 500 );
    }

    $backup = 'safeshield_rey_backup_' . wp_generate_uuid4();
    if ( ! add_option( $backup, array( 'section_id' => $id, 'created' => gmdate( 'c' ), 'raw' => $before['raw'] ), '', false ) ) {
        return safeshield_rey_error( 'Backup failed. The section was not saved.', 500 );
    }
    $current = safeshield_rey_section_snapshot( $id );
    if ( is_wp_error( $current ) || ! hash_equals( $before['hash'], $current['hash'] )
        || ! update_post_meta( $id, '_elementor_data', wp_slash( $encoded ), $before['raw'] ) ) {
        return safeshield_rey_error( 'Concurrent change or save failure. Read the section before retrying.', 409 );
    }
    clean_post_cache( $id );
    $after = safeshield_rey_section_snapshot( $id );
    if ( is_wp_error( $after ) || $after['raw'] !== $encoded ) {
        return safeshield_rey_error( 'Readback mismatch. Inspect before retrying. Backup: ' . $backup, 500 );
    }
    delete_post_meta( $id, '_elementor_element_cache' );
    if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
        \Elementor\Core\Files\CSS\Post::create( $id )->delete();
    }
    return array( 'dry_run' => false, 'changed' => true, 'change' => $change, 'document' => $after['document'], 'hash' => $after['hash'], 'backup_id' => $backup );
}

add_action( 'rest_api_init', function () {
    $base = '/rey-global-sections';
    $permission = 'safeshield_rey_section_permission';
    register_rest_route( 'safeshield/v1', $base, array(
        'methods' => 'GET',
        'permission_callback' => $permission,
        'callback' => 'safeshield_rey_sections_list',
        'args' => array(
            'page' => array( 'type' => 'integer', 'minimum' => 1, 'default' => 1 ),
            'per_page' => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'default' => 20 ),
        ),
    ) );
    register_rest_route( 'safeshield/v1', $base . '/(?P<id>\d+)', array(
        'methods' => 'GET',
        'permission_callback' => $permission,
        'callback' => 'safeshield_rey_section_read',
    ) );
    register_rest_route( 'safeshield/v1', $base . '/(?P<id>\d+)/heading', array(
        'methods' => 'POST',
        'permission_callback' => $permission,
        'callback' => 'safeshield_rey_section_update_heading',
    ) );
} );

