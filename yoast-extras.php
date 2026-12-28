<?php
/**
 * Yoast SEO settings that Yoast keeps out of the REST API:
 * - safeshield/v1/term-seo/{taxonomy}/{id}: SEO title and meta description of a term of any
 *   public taxonomy. Since 2.29.0 it also works with All in One SEO (see aioseo-terms.php).
 * - safeshield/v1/llms-txt: page selection for Yoast's llms.txt (wpseo_llmstxt option).
 * Both require manage_options; llms-txt requires Yoast SEO.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_yoast_error( $message, $status = 400 ) {
    return new WP_Error( 'safeshield_yoast', $message, array( 'status' => $status ) );
}

function safeshield_term_seo_route( $request ) {
    $yoast = class_exists( 'WPSEO_Taxonomy_Meta' );
    if ( ! $yoast && ! safeshield_seo_aioseo_active() ) {
        return safeshield_yoast_error( 'Neither Yoast SEO nor All in One SEO is active.', 409 );
    }
    $taxonomy = $request['taxonomy'];
    if ( ! taxonomy_exists( $taxonomy ) || ! is_taxonomy_viewable( $taxonomy ) ) {
        return safeshield_yoast_error( 'Not a public taxonomy.', 404 );
    }
    $term     = get_term( (int) $request['id'], $taxonomy );
    if ( ! $term || is_wp_error( $term ) ) {
        return safeshield_yoast_error( 'Term not found.', 404 );
    }
    $read = function () use ( $term, $taxonomy, $yoast ) {
        if ( ! $yoast ) {
            return array(
                'id'         => $term->term_id,
                'taxonomy'   => $taxonomy,
                'name'       => $term->name,
                'link'       => get_term_link( $term ),
                'seo_plugin' => 'aioseo',
            ) + safeshield_aioseo_term_read( $term->term_id );
        }
        return array(
            'id'               => $term->term_id,
            'taxonomy'         => $taxonomy,
            'name'             => $term->name,
            'link'             => get_term_link( $term ),
            'seo_title'        => (string) WPSEO_Taxonomy_Meta::get_term_meta( $term->term_id, $taxonomy, 'title' ),
            'meta_description' => (string) WPSEO_Taxonomy_Meta::get_term_meta( $term->term_id, $taxonomy, 'desc' ),
        );
    };
    if ( 'GET' === $request->get_method() ) {
        return rest_ensure_response( $read() );
    }
    $body    = $request->get_json_params();
    $body    = is_array( $body ) ? $body : array();
    $unknown = array_diff( array_keys( $body ), array( 'seo_title', 'meta_description' ) );
    if ( $unknown || ! $body ) {
        return safeshield_yoast_error( 'Send seo_title and/or meta_description.' );
    }
    if ( ! $yoast ) {
        safeshield_aioseo_term_write( $term->term_id, array_map( 'sanitize_text_field', array_map( 'strval', $body ) ) );
        return rest_ensure_response( $read() + array( 'saved' => true ) );
    }
    $values = array();
    if ( isset( $body['seo_title'] ) ) {
        $values['wpseo_title'] = sanitize_text_field( (string) $body['seo_title'] );
    }
    if ( isset( $body['meta_description'] ) ) {
        $values['wpseo_desc'] = sanitize_text_field( (string) $body['meta_description'] );
    }
    WPSEO_Taxonomy_Meta::set_values( $term->term_id, $taxonomy, $values );
    // Fire the term update hooks so Yoast rebuilds the term's indexable.
    wp_update_term( $term->term_id, $taxonomy, array() );
    return rest_ensure_response( $read() + array( 'saved' => true ) );
}

const SAFESHIELD_LLMS_KEYS = array( 'about_us_page', 'contact_page', 'terms_page', 'privacy_policy_page', 'shop_page' );

function safeshield_llms_txt_route( $request ) {
    if ( ! defined( 'WPSEO_VERSION' ) ) {
        return safeshield_yoast_error( 'Yoast SEO is not active.', 409 );
    }
    $current = get_option( 'wpseo_llmstxt' );
    $current = is_array( $current ) ? $current : array();
    $wpseo   = get_option( 'wpseo' );
    $enabled = is_array( $wpseo ) && ! empty( $wpseo['enable_llms_txt'] );
    if ( 'GET' === $request->get_method() ) {
        return rest_ensure_response( array( 'enabled' => $enabled, 'settings' => $current ) );
    }
    $body    = $request->get_json_params();
    $body    = is_array( $body ) ? $body : array();
    $unknown = array_diff( array_keys( $body ), array_merge( SAFESHIELD_LLMS_KEYS, array( 'selection_mode', 'other_included_pages', 'dry_run' ) ) );
    if ( $unknown ) {
        return safeshield_yoast_error( 'Unknown fields: ' . implode( ', ', $unknown ) );
    }
    $next = $current;
    if ( isset( $body['selection_mode'] ) ) {
        if ( ! in_array( $body['selection_mode'], array( 'auto', 'manual' ), true ) ) {
            return safeshield_yoast_error( 'selection_mode must be auto or manual.' );
        }
        $next['llms_txt_selection_mode'] = $body['selection_mode'];
    }
    $check_page = function ( $id ) {
        $id = (int) $id;
        return 0 === $id || ( 'page' === get_post_type( $id ) && 'publish' === get_post_status( $id ) );
    };
    foreach ( SAFESHIELD_LLMS_KEYS as $key ) {
        if ( array_key_exists( $key, $body ) ) {
            if ( ! $check_page( $body[ $key ] ) ) {
                return safeshield_yoast_error( $key . ' must be a published page id or 0.' );
            }
            $next[ $key ] = (int) $body[ $key ];
        }
    }
    if ( array_key_exists( 'other_included_pages', $body ) ) {
        if ( ! is_array( $body['other_included_pages'] ) ) {
            return safeshield_yoast_error( 'other_included_pages must be a list of page ids.' );
        }
        $ids = array();
        foreach ( $body['other_included_pages'] as $id ) {
            if ( ! $check_page( $id ) || 0 === (int) $id ) {
                return safeshield_yoast_error( 'Not a published page: ' . $id );
            }
            $ids[] = (int) $id;
        }
        $next['other_included_pages'] = array_values( array_unique( $ids ) );
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( array( 'enabled' => $enabled, 'settings' => $next, 'dry_run' => true ) );
    }
    update_option( 'wpseo_llmstxt', $next );
    $regenerated = false;
    $handler     = 'Yoast\WP\SEO\Llms_Txt\Application\File\Commands\Populate_File_Command_Handler';
    if ( $enabled && function_exists( 'YoastSEO' ) && class_exists( $handler ) ) {
        try {
            YoastSEO()->classes->get( $handler )->handle();
            $regenerated = true;
            if ( ! empty( $GLOBALS['safeshield_llms_marked'] ) ) {
                $GLOBALS['safeshield_llms_marked'] = false;
                safeshield_llms_clean_file();
            }
        } catch ( Throwable $e ) {
            $regenerated = false;
        }
    }
    return rest_ensure_response( array(
        'enabled'     => $enabled,
        'settings'    => get_option( 'wpseo_llmstxt' ),
        'saved'       => true,
        'regenerated' => $regenerated,
    ) );
}

add_action( 'rest_api_init', function () {
    $admin = function () {
        return current_user_can( 'manage_options' );
    };
    register_rest_route( 'safeshield/v1', '/term-seo/(?P<taxonomy>[a-z0-9_-]+)/(?P<id>\d+)', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_term_seo_route',
        'permission_callback' => $admin,
    ) );
    register_rest_route( 'safeshield/v1', '/llms-txt', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_llms_txt_route',
        'permission_callback' => $admin,
    ) );
} );

/*
 * llms.txt and WPML (Safeshield 2.6.1).
 *
 * Yoast lists the five most recent items of each post type from its indexables, in every
 * language and with the default-language URL, so EN/DE titles end up pointing at the Italian
 * page. Yoast has no filter to drop items, but it passes each one through
 * wpseo_llmstxt_link_description: items not in the default language get an invisible marker
 * there, and at the end of the request the marked lines are removed from the file. Yoast's
 * stored content hash is updated so the file is still recognised as Yoast's own.
 */
const SAFESHIELD_LLMS_MARK = "\xE2\x81\xA0\xE2\x80\x8B\xE2\x81\xA0";

function safeshield_llms_mark_other_languages( $description, $post_id = 0, $post_type = '' ) {
    $default = apply_filters( 'wpml_default_language', null );
    if ( ! is_string( $default ) || '' === $default || ! $post_id ) {
        return $description;
    }
    $lang = apply_filters( 'wpml_element_language_code', null, array( 'element_id' => (int) $post_id, 'element_type' => (string) $post_type ) );
    if ( is_string( $lang ) && '' !== $lang && $lang !== $default ) {
        $GLOBALS['safeshield_llms_marked'] = true;
        return (string) $description . SAFESHIELD_LLMS_MARK;
    }
    return $description;
}
add_filter( 'wpseo_llmstxt_link_description', 'safeshield_llms_mark_other_languages', 999, 3 );

/*
 * llms.txt descriptions as plain text (Safeshield 2.12.1).
 *
 * Yoast copies product excerpts as they are stored, so <p>, <ul><li> and <strong> end up
 * in llms.txt, escaped and spread over several lines. Tags (raw or markdown-escaped) are
 * removed, entities decoded and whitespace collapsed to one line. The words are unchanged.
 * Runs before the language marker above (priority 999), which must stay at the end.
 */
function safeshield_llms_plain_description( $description ) {
    if ( ! is_string( $description ) || '' === $description ) {
        return $description;
    }
    $text = preg_replace( '/\\\\?<[^>]*?\\\\?>/', ' ', $description );
    $text = html_entity_decode( (string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
    $text = preg_replace( '/\s+/u', ' ', (string) $text );
    return trim( (string) $text );
}
add_filter( 'wpseo_llmstxt_link_description', 'safeshield_llms_plain_description', 5 );

/** The llms.txt path, worked out as Yoast does. */
function safeshield_llms_file_path() {
    if ( ! function_exists( 'get_home_path' ) ) {
        require_once ABSPATH . 'wp-admin/includes/file.php';
    }
    $path = get_home_path();
    if ( ! is_writable( $path ) && ! empty( $_SERVER['DOCUMENT_ROOT'] ) ) {
        $path = $_SERVER['DOCUMENT_ROOT'];
    }
    $path = apply_filters( 'wpseo_llmstxt_filesystem_path', $path );
    return trailingslashit( $path ) . 'llms.txt';
}

/** Remove the marked lines (and sections left empty) from a Yoast-owned llms.txt. */
function safeshield_llms_clean_file() {
    $file = safeshield_llms_file_path();
    if ( ! is_readable( $file ) || ! is_writable( $file ) ) {
        return false;
    }
    $content = file_get_contents( $file );
    if ( false === $content || false === strpos( $content, SAFESHIELD_LLMS_MARK ) ) {
        return false;
    }
    // Only touch the file Yoast wrote: its stored hash must match the current content.
    if ( md5( $content ) !== get_option( 'wpseo_llms_txt_content_hash', '' ) ) {
        return false;
    }
    $lines = array();
    foreach ( preg_split( "/\r\n|\n/", $content ) as $line ) {
        if ( false === strpos( $line, SAFESHIELD_LLMS_MARK ) ) {
            $lines[] = $line;
        }
    }
    // Split into blocks at each "## " heading and drop heading blocks left without list items.
    $blocks = array( array() );
    foreach ( $lines as $line ) {
        if ( 0 === strpos( $line, '## ' ) ) {
            $blocks[] = array();
        }
        $blocks[ count( $blocks ) - 1 ][] = $line;
    }
    $out = array();
    foreach ( $blocks as $index => $block ) {
        if ( $index > 0 && ! preg_grep( '/^- /', $block ) ) {
            continue;
        }
        $out = array_merge( $out, $block );
    }
    $clean = preg_replace( "/\n{3,}/", "\n\n", implode( "\n", $out ) );
    if ( false === file_put_contents( $file, $clean ) ) {
        return false;
    }
    update_option( 'wpseo_llms_txt_content_hash', md5( $clean ) );
    return true;
}

add_action( 'shutdown', function () {
    if ( ! empty( $GLOBALS['safeshield_llms_marked'] ) ) {
        $GLOBALS['safeshield_llms_marked'] = false;
        safeshield_llms_clean_file();
    }
}, 1 );
