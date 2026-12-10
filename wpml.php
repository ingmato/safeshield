<?php
/** Authenticated WPML operations. Never expose raw WPML options or credentials. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function safeshield_wpml_error( $message, $status = 400 ) {
    return new WP_Error( 'wpml_bridge_error', $message, array( 'status' => $status ) );
}
function safeshield_wpml_permission() {
    return current_user_can( 'manage_options' );
}
function safeshield_wpml_languages() {
    global $sitepress;
    return $sitepress->get_languages( $sitepress->get_default_language(), true, true );
}
function safeshield_wpml_language( $code ) {
    $languages = safeshield_wpml_languages();
    return is_string( $code ) && isset( $languages[ $code ] );
}
function safeshield_wpml_element( $id, $taxonomy = '' ) {
    if ( $taxonomy ) {
        if ( ! taxonomy_exists( $taxonomy ) ) { return safeshield_wpml_error( 'Unknown taxonomy.' ); }
        $term = get_term( $id, $taxonomy );
        if ( ! $term || is_wp_error( $term ) ) { return safeshield_wpml_error( 'Term not found.', 404 ); }
        return array( 'id' => (int) $id, 'element_id' => (int) $term->term_taxonomy_id, 'type' => 'tax_' . $taxonomy, 'taxonomy' => $taxonomy, 'name' => $term->name, 'slug' => $term->slug, 'description' => $term->description );
    }
    $post = get_post( $id );
    if ( ! $post || ! current_user_can( 'edit_post', $id ) ) { return safeshield_wpml_error( 'Content missing or not editable.', 403 ); }
    return array( 'id' => (int) $id, 'element_id' => (int) $id, 'type' => 'post_' . $post->post_type, 'post_type' => $post->post_type, 'status' => $post->post_status, 'modified' => $post->post_modified_gmt, 'title' => $post->post_title, 'content' => $post->post_content, 'excerpt' => $post->post_excerpt, 'slug' => $post->post_name, 'duplicate_of' => (int) get_post_meta( $id, '_icl_lang_duplicate_of', true ) );
}
function safeshield_wpml_document( $id, $taxonomy = '' ) {
    $element = safeshield_wpml_element( $id, $taxonomy );
    if ( is_wp_error( $element ) ) { return $element; }
    $details = apply_filters( 'wpml_element_language_details', null, array( 'element_id' => $element['element_id'], 'element_type' => $element['type'] ) );
    $element['language'] = $details ? $details->language_code : null;
    $element['source_language'] = $details ? $details->source_language_code : null;
    $element['trid'] = $details ? (int) $details->trid : null;
    $translations = $details ? (array) apply_filters( 'wpml_get_element_translations', array(), $details->trid, $element['type'] ) : array();
    $element['translations'] = array();
    foreach ( $translations as $code => $translation ) {
        $element['translations'][ $code ] = array( 'element_id' => (int) $translation->element_id, 'language' => $code, 'original' => (bool) $translation->original, 'source_language' => $translation->source_language_code );
    }
    return $element;
}
function safeshield_wpml_guard_published( $element, $request ) {
    if ( isset( $element['status'] ) && in_array( $element['status'], array( 'publish', 'private', 'future' ), true ) && ! $request->get_param( 'allow_published_updates' ) ) {
        return safeshield_wpml_error( 'Profile blocks changes to published, private or scheduled content.', 403 );
    }
    if ( $request->get_param( 'expected_modified' ) && isset( $element['modified'] ) && $element['modified'] !== $request->get_param( 'expected_modified' ) ) {
        return safeshield_wpml_error( 'Content changed since inspection. Read it again.', 409 );
    }
    return true;
}
function safeshield_wpml_settings_keys() {
    return array( 'default_language', 'hidden_languages', 'sync_page_ordering', 'sync_page_parent', 'sync_page_template', 'sync_ping_status', 'sync_comment_status', 'sync_sticky_flag', 'sync_password', 'sync_private_flag', 'sync_post_format', 'sync_delete', 'sync_delete_tax', 'translated_document_page_url', 'seo', 'custom_posts_sync_option', 'taxonomies_sync_option', 'translation-management' );
}
function safeshield_wpml_settings_read() {
    global $sitepress;
    $settings = array();
    foreach ( safeshield_wpml_settings_keys() as $key ) { $settings[ $key ] = $sitepress->get_setting( $key ); }
    // Only expose custom-field translation modes, not jobs, translators or service credentials.
    $tm = $settings['translation-management'];
    $settings['translation-management'] = array( 'custom_fields_translation' => isset( $tm['custom_fields_translation'] ) ? $tm['custom_fields_translation'] : array() );
    return array( 'settings' => $settings, 'writable_keys' => safeshield_wpml_settings_keys(), 'default_language' => apply_filters( 'wpml_default_language', null ) );
}
function safeshield_wpml_route( $request ) {
    global $sitepress, $wpdb;
    if ( ! is_object( $sitepress ) || ! defined( 'ICL_SITEPRESS_VERSION' ) ) { return safeshield_wpml_error( 'WPML Multilingual CMS is not active.', 501 ); }
    $op = $request->get_param( 'operation' );
    if ( 'capabilities' === $op ) {
        return array( 'version' => ICL_SITEPRESS_VERSION, 'languages' => safeshield_wpml_languages(), 'default_language' => apply_filters( 'wpml_default_language', null ), 'post_types' => get_post_types( array(), 'names' ), 'taxonomies' => get_taxonomies( array(), 'names' ), 'string_translation' => function_exists( 'icl_add_string_translation' ), 'wcml' => defined( 'WCML_VERSION' ), 'operations' => array( 'list_content', 'get_translation', 'copy_translation', 'update_translation', 'link_translation', 'detach_duplicate', 'get_term', 'save_term_translation', 'settings', 'update_settings', 'list_strings', 'save_string_translation' ), 'excluded' => array( 'billing', 'license', 'automatic_translation_credits', 'external_translation_jobs', 'destructive_troubleshooting' ) );
    }
    if ( 'get_translation' === $op || 'get_term' === $op ) { return safeshield_wpml_document( absint( $request['id'] ), (string) $request['taxonomy'] ); }
    if ( 'list_content' === $op ) {
        $language = $request['language'];
        if ( 'all' !== $language && ! safeshield_wpml_language( $language ) ) { return safeshield_wpml_error( 'Unknown active language.' ); }
        $type = $request['post_type'];
        if ( ! post_type_exists( $type ) ) { return safeshield_wpml_error( 'Unknown post type.' ); }
        $query = new WP_Query( array( 'post_type' => $type, 'post_status' => array( 'publish', 'draft', 'pending', 'private', 'future' ), 'posts_per_page' => min( 100, max( 1, (int) $request['per_page'] ) ), 'paged' => max( 1, (int) $request['page'] ), 's' => (string) $request['search'], 'lang' => $language, 'suppress_filters' => false ) );
        $items = array();
        foreach ( $query->posts as $post ) { $item = safeshield_wpml_document( $post->ID ); if ( ! is_wp_error( $item ) ) { unset( $item['content'] ); $items[] = $item; } }
        return array( 'items' => $items, 'total' => $query->found_posts, 'pages' => $query->max_num_pages );
    }
    if ( 'settings' === $op ) { return safeshield_wpml_settings_read(); }
    if ( 'update_settings' === $op ) {
        $changes = $request['changes'];
        if ( ! is_array( $changes ) || ! $changes ) { return safeshield_wpml_error( 'Provide settings changes.' ); }
        foreach ( $changes as $key => $value ) {
            if ( ! in_array( $key, safeshield_wpml_settings_keys(), true ) ) { return safeshield_wpml_error( 'Unsupported setting: ' . $key ); }
            if ( 'default_language' === $key ) {
                if ( ! safeshield_wpml_language( $value ) || in_array( $value, (array) $sitepress->get_setting( 'hidden_languages' ), true ) ) { return safeshield_wpml_error( 'Choose an active visible default language.' ); }
            } elseif ( 'hidden_languages' === $key ) {
                if ( ! is_array( $value ) ) { return safeshield_wpml_error( 'hidden_languages must be an array.' ); }
                foreach ( $value as $code ) { if ( ! safeshield_wpml_language( $code ) || $code === apply_filters( 'wpml_default_language', null ) ) { return safeshield_wpml_error( 'Only active secondary languages can be hidden.' ); } }
            } elseif ( in_array( $key, array( 'custom_posts_sync_option', 'taxonomies_sync_option', 'translation-management', 'seo' ), true ) ) {
                if ( ! is_array( $value ) ) { return safeshield_wpml_error( 'Expected a settings object.' ); }
                if ( 'translation-management' === $key ) {
                    if ( array_diff( array_keys( $value ), array( 'custom_fields_translation' ) ) ) { return safeshield_wpml_error( 'Only custom_fields_translation is writable.' ); }
                    $modes = isset( $value['custom_fields_translation'] ) ? $value['custom_fields_translation'] : array();
                    foreach ( $modes as $field => $mode ) { if ( ! is_int( $mode ) || ! in_array( $mode, array( 0, 1, 2, 3 ), true ) ) { return safeshield_wpml_error( 'Custom field modes must be 0, 1, 2 or 3.' ); } }
                } elseif ( 'seo' === $key ) {
                    if ( array_diff( array_keys( $value ), array( 'head_langs', 'canonicalization_duplicates' ) ) ) { return safeshield_wpml_error( 'Unsupported SEO setting.' ); }
                    foreach ( $value as $v ) { if ( ! is_bool( $v ) && ! in_array( $v, array( 0, 1 ), true ) ) { return safeshield_wpml_error( 'SEO values must be boolean.' ); } }
                } else {
                    foreach ( $value as $name => $mode ) {
                        if ( ( 'custom_posts_sync_option' === $key ? ! post_type_exists( $name ) : ! taxonomy_exists( $name ) ) || ! is_int( $mode ) || ! in_array( $mode, array( 0, 1, 2 ), true ) ) { return safeshield_wpml_error( 'Invalid translation mode or content type.' ); }
                    }
                }
            } elseif ( 'translated_document_page_url' === $key ) {
                if ( ! in_array( $value, array( 'auto-generate', 'translate', 'copy-encoded' ), true ) ) { return safeshield_wpml_error( 'Invalid translated slug mode.' ); }
            } elseif ( ! is_bool( $value ) && ! in_array( $value, array( 0, 1 ), true ) ) { return safeshield_wpml_error( 'Synchronization settings must be boolean.' ); }
        }
        $before = safeshield_wpml_settings_read();
        foreach ( $changes as $key => $value ) {
            if ( is_array( $value ) && 'hidden_languages' !== $key ) { $value = array_replace_recursive( (array) $sitepress->get_setting( $key ), $value ); }
            if ( 'default_language' === $key ) { $sitepress->set_default_language( $value ); } else { $sitepress->set_setting( $key, $value ); }
        }
        $sitepress->save_settings();
        return array( 'before' => $before, 'after' => safeshield_wpml_settings_read() );
    }
    if ( 'list_strings' === $op || 'save_string_translation' === $op ) {
        if ( ! function_exists( 'icl_add_string_translation' ) ) { return safeshield_wpml_error( 'WPML String Translation is not active.', 501 ); }
        $table = $wpdb->prefix . 'icl_strings';
        if ( 'list_strings' === $op ) {
            $where = '1=1'; $values = array();
            if ( $request['context'] ) { $where .= ' AND context=%s'; $values[] = $request['context']; }
            if ( $request['search'] ) { $where .= ' AND (name LIKE %s OR value LIKE %s)'; $like = '%' . $wpdb->esc_like( $request['search'] ) . '%'; $values[] = $like; $values[] = $like; }
            $limit = min( 100, max( 1, (int) $request['per_page'] ) ); $offset = ( max( 1, (int) $request['page'] ) - 1 ) * $limit;
            $sql = "SELECT id,language,context,name,value,status FROM $table WHERE $where ORDER BY id LIMIT %d OFFSET %d"; $values[] = $limit; $values[] = $offset;
            $items = $wpdb->get_results( $wpdb->prepare( $sql, $values ), ARRAY_A );
            foreach ( $items as &$item ) { $item['translations'] = $wpdb->get_results( $wpdb->prepare( "SELECT language,value,status FROM {$wpdb->prefix}icl_string_translations WHERE string_id=%d", $item['id'] ), ARRAY_A ); }
            return array( 'items' => $items, 'page' => max( 1, (int) $request['page'] ) );
        }
        $id = absint( $request['string_id'] ); $code = $request['language'];
        $string = $wpdb->get_row( $wpdb->prepare( "SELECT id,language,context,name,value FROM $table WHERE id=%d", $id ), ARRAY_A );
        if ( ! $string || ! safeshield_wpml_language( $code ) || $code === $string['language'] ) { return safeshield_wpml_error( 'Invalid string or target language.' ); }
        if ( ! is_string( $request['value'] ) ) { return safeshield_wpml_error( 'Translation must be text.' ); }
        $before = $wpdb->get_row( $wpdb->prepare( "SELECT value,status FROM {$wpdb->prefix}icl_string_translations WHERE string_id=%d AND language=%s", $id, $code ), ARRAY_A );
        icl_add_string_translation( $id, $code, $request['value'], ICL_STRING_TRANSLATION_COMPLETE );
        $after = $wpdb->get_row( $wpdb->prepare( "SELECT value,status FROM {$wpdb->prefix}icl_string_translations WHERE string_id=%d AND language=%s", $id, $code ), ARRAY_A );
        if ( ! $after || $after['value'] !== $request['value'] ) { return safeshield_wpml_error( 'String translation did not persist.', 500 ); }
        return array( 'string' => $string, 'language' => $code, 'before' => $before, 'after' => $after );
    }
    $id = absint( $request['id'] ); $taxonomy = (string) $request['taxonomy'];
    if ( in_array( $op, array( 'copy_translation', 'update_translation', 'detach_duplicate' ), true ) && $taxonomy ) { return safeshield_wpml_error( 'This operation expects post content, not taxonomy.' ); }
    $source = safeshield_wpml_document( $id, $taxonomy );
    if ( is_wp_error( $source ) ) { return $source; }
    if ( 'copy_translation' === $op ) {
        $language = $request['language'];
        if ( ! $source['language'] || ! safeshield_wpml_language( $language ) || $language === $source['language'] ) { return safeshield_wpml_error( 'Invalid source or target language.' ); }
        if ( isset( $source['translations'][ $language ] ) ) { return safeshield_wpml_error( 'Translation already exists. Update it explicitly; copying never overwrites.', 409 ); }
        if ( ! apply_filters( 'wpml_is_translated_post_type', false, $source['post_type'] ) ) { return safeshield_wpml_error( 'Post type is not translatable in WPML.' ); }
        $type = get_post_type_object( $source['post_type'] );
        if ( ! current_user_can( $type->cap->create_posts ) ) { return safeshield_wpml_error( 'Cannot create this content type.', 403 ); }
        if ( in_array( $source['post_type'], array( 'product', 'product_variation' ), true ) && ! defined( 'WCML_VERSION' ) ) { return safeshield_wpml_error( 'Product duplication requires WooCommerce Multilingual.', 501 ); }
        // WPML copies the original status. Force draft during every insert/update in this scope.
        $force_draft = function( $data ) { if ( ! in_array( $data['post_type'], array( 'attachment', 'revision' ), true ) ) { $data['post_status'] = 'draft'; } return $data; };
        add_filter( 'wp_insert_post_data', $force_draft, PHP_INT_MAX );
        try { $new_id = apply_filters( 'wpml_copy_post_to_language', $id, $language, (bool) $request['duplicate'] ); }
        finally { remove_filter( 'wp_insert_post_data', $force_draft, PHP_INT_MAX ); }
        if ( ! $new_id || (int) $new_id === $id ) { return safeshield_wpml_error( 'WPML copy failed.', 500 ); }
        $result = safeshield_wpml_document( $new_id );
        if ( is_wp_error( $result ) || $result['status'] !== 'draft' || $result['language'] !== $language ) { return safeshield_wpml_error( 'Copy verification failed. Inspect created content ID ' . (int) $new_id, 500 ); }
        return array( 'created' => $result, 'source_id' => $id );
    }
    $guard = safeshield_wpml_guard_published( $source, $request ); if ( is_wp_error( $guard ) ) { return $guard; }
    if ( 'update_translation' === $op ) {
        if ( $taxonomy ) { return safeshield_wpml_error( 'Use the term translation operation.' ); }
        if ( $source['duplicate_of'] ) { return safeshield_wpml_error( 'Detach the synchronized duplicate before translating it independently.', 409 ); }
        $changes = $request['changes']; $map = array( 'title' => 'post_title', 'content' => 'post_content', 'excerpt' => 'post_excerpt', 'slug' => 'post_name' );
        if ( ! is_array( $changes ) || ! $changes || array_diff( array_keys( $changes ), array_keys( $map ) ) ) { return safeshield_wpml_error( 'Supported fields: title, content, excerpt, slug.' ); }
        $data = array( 'ID' => $id ); foreach ( $changes as $key => $value ) { if ( ! is_string( $value ) ) { return safeshield_wpml_error( 'Content fields must be strings.' ); } $data[ $map[ $key ] ] = $value; }
        $saved = wp_update_post( wp_slash( $data ), true ); if ( is_wp_error( $saved ) ) { return $saved; }
        return array( 'before' => $source, 'after' => safeshield_wpml_document( $id ) );
    }
    if ( 'detach_duplicate' === $op ) {
        if ( $taxonomy ) { return safeshield_wpml_error( 'Only posts can be duplicates.' ); }
        delete_post_meta( $id, '_icl_lang_duplicate_of' );
        return array( 'before' => $source, 'after' => safeshield_wpml_document( $id ) );
    }
    if ( 'link_translation' === $op || 'save_term_translation' === $op ) {
        $language = $request['language'];
        if ( ! $source['trid'] || ! safeshield_wpml_language( $language ) || $language === $source['language'] ) { return safeshield_wpml_error( 'Invalid source or target language.' ); }
        $target_id = absint( $request['target_id'] );
        $creating = 'save_term_translation' === $op && ! $target_id;
        $target_element = $target_id ? safeshield_wpml_element( $target_id, $taxonomy ) : null;
        if ( is_wp_error( $target_element ) ) { return $target_element; }
        if ( isset( $source['translations'][ $language ] ) && ( $creating || ! $target_element || $source['translations'][ $language ]['element_id'] !== $target_element['element_id'] ) ) { return safeshield_wpml_error( 'This language already has a translation.', 409 ); }
        if ( $taxonomy && ! apply_filters( 'wpml_is_translated_taxonomy', false, $taxonomy ) ) { return safeshield_wpml_error( 'Taxonomy is not translatable in WPML.' ); }
        if ( $creating ) {
            if ( ! $taxonomy ) { return safeshield_wpml_error( 'Specify taxonomy.' ); }
            $changes = $request['changes'];
            if ( ! is_array( $changes ) || empty( $changes['name'] ) || array_diff( array_keys( $changes ), array( 'name', 'slug', 'description' ) ) ) { return safeshield_wpml_error( 'Provide name, optionally slug and description.' ); }
            $previous_language = $sitepress->get_current_language();
            do_action( 'wpml_switch_language', $language );
            try { $created = wp_insert_term( $changes['name'], $taxonomy, array_diff_key( $changes, array( 'name' => true ) ) ); }
            finally { do_action( 'wpml_switch_language', $previous_language ); }
            if ( is_wp_error( $created ) ) { return $created; } $target_id = $created['term_id'];
        }
        $target = safeshield_wpml_document( $target_id, $taxonomy ); if ( is_wp_error( $target ) ) { return $target; }
        if ( $target['type'] !== $source['type'] || $target_id === $id ) { return safeshield_wpml_error( 'Source and target must be distinct elements of the same type.' ); }
        $guard = safeshield_wpml_guard_published( $target, $request ); if ( is_wp_error( $guard ) ) { return $guard; }
        if ( ! $creating && count( $target['translations'] ) > 1 && $target['trid'] !== $source['trid'] ) { return safeshield_wpml_error( 'Target belongs to another translation group. Reassociation would break it.', 409 ); }
        if ( $taxonomy && ! $creating && 'save_term_translation' === $op ) {
            if ( $target['trid'] !== $source['trid'] || $target['language'] !== $language ) { return safeshield_wpml_error( 'Target is not the requested translation.', 409 ); }
            $changes = $request['changes']; if ( ! is_array( $changes ) || array_diff( array_keys( $changes ), array( 'name', 'slug', 'description' ) ) ) { return safeshield_wpml_error( 'Unsupported term fields.' ); }
            $previous_language = $sitepress->get_current_language();
            do_action( 'wpml_switch_language', $language );
            try { $saved = wp_update_term( $target_id, $taxonomy, $changes ); }
            finally { do_action( 'wpml_switch_language', $previous_language ); }
            if ( is_wp_error( $saved ) ) { return $saved; }
        }
        $source_language = $source['source_language'] ? $source['source_language'] : $source['language'];
        do_action( 'wpml_set_element_language_details', array( 'element_id' => $target['element_id'], 'element_type' => $target['type'], 'trid' => $source['trid'], 'language_code' => $language, 'source_language_code' => $source_language, 'check_duplicates' => true ) );
        $after = safeshield_wpml_document( $target_id, $taxonomy );
        if ( $after['language'] !== $language || $after['trid'] !== $source['trid'] ) { return safeshield_wpml_error( 'Language association did not persist.', 500 ); }
        return array( 'before' => $target, 'after' => $after );
    }
    return safeshield_wpml_error( 'Unknown WPML operation.' );
}
add_action( 'rest_api_init', function() {
    register_rest_route( 'safeshield/v1', '/wpml', array( 'methods' => WP_REST_Server::READABLE, 'callback' => 'safeshield_wpml_route', 'permission_callback' => 'safeshield_wpml_permission', 'args' => array( 'operation' => array( 'required' => true, 'enum' => array( 'capabilities', 'get_translation', 'get_term', 'list_content', 'settings', 'list_strings' ) ) ) ) );
    register_rest_route( 'safeshield/v1', '/wpml', array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => 'safeshield_wpml_route', 'permission_callback' => 'safeshield_wpml_permission', 'args' => array( 'operation' => array( 'required' => true, 'enum' => array( 'copy_translation', 'update_translation', 'detach_duplicate', 'link_translation', 'save_term_translation', 'update_settings', 'save_string_translation' ) ), 'allow_published_updates' => array( 'type' => 'boolean', 'default' => false ), 'duplicate' => array( 'type' => 'boolean', 'default' => false ) ) ) );
} );
