<?php
/**
 * Image alt texts per language (2.8.0).
 *
 * Without WPML Media Translation an attachment has one alt text for every language. The
 * safeshield_image_alts option maps attachment ids to one text per WPML language code and
 * the module fills the alt attribute of the matching <img> tags in the current language:
 *
 * - wp_get_attachment_image_attributes, when WordPress builds the tag itself;
 * - an output buffer on front-end pages for tags built by themes, page builders and sliders,
 *   matched by the wp-image-ID class or by the uploaded file (any generated size).
 *
 * Only empty or missing alts, or alts that just repeat the file name (Slider Revolution
 * writes "slide1-2"), are filled: alts written by hand stay as they are.
 *
 * Edited through GET/POST safeshield/v1/image-alts (manage_options). With write_library_alt
 * the text is also saved as the Media Library alt of attachments that have none, in each
 * attachment's WPML language (WPML duplicates that share the file get their own language).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_ALTS_OPTION = 'safeshield_image_alts';

function safeshield_alts_error( $message, $status = 400 ) {
    return new WP_Error( 'safeshield_image_alts', $message, array( 'status' => $status ) );
}

/** "2025/07/rev1" for 2025/07/rev1.jpg, rev1-300x240.jpg or rev1-scaled.jpg. */
function safeshield_alts_file_key( $path ) {
    $path = (string) $path;
    $path = preg_replace( '#\?.*$#', '', $path );
    $pos  = strpos( $path, '/uploads/' );
    if ( false !== $pos ) {
        $path = substr( $path, $pos + 9 );
    }
    $path = ltrim( rawurldecode( $path ), '/' );
    $path = preg_replace( '#\.[A-Za-z0-9]+$#', '', $path );
    $path = preg_replace( '#-(\d+x\d+|scaled|rotated)$#', '', $path );
    $path = preg_replace( '#-(\d+x\d+|scaled|rotated)$#', '', $path );
    return strtolower( $path );
}

/** Stored map: attachment id => array( lang => text ). */
function safeshield_alts_map() {
    $value = get_option( SAFESHIELD_ALTS_OPTION );
    return is_array( $value ) ? $value : array();
}

/** File key => texts, built once per request from the stored map. */
function safeshield_alts_index() {
    static $index = null;
    if ( null !== $index ) {
        return $index;
    }
    $index = array();
    foreach ( safeshield_alts_map() as $id => $texts ) {
        $file = get_post_meta( (int) $id, '_wp_attached_file', true );
        if ( $file ) {
            $index[ safeshield_alts_file_key( $file ) ] = $texts;
        }
    }
    return $index;
}

/** Pick the text for the current language, then the default language, then the first one. */
function safeshield_alts_pick( $texts ) {
    if ( ! is_array( $texts ) || ! $texts ) {
        return '';
    }
    $lang    = apply_filters( 'wpml_current_language', null );
    $default = apply_filters( 'wpml_default_language', null );
    foreach ( array( $lang, $default ) as $code ) {
        if ( is_string( $code ) && isset( $texts[ strtolower( $code ) ] ) ) {
            return $texts[ strtolower( $code ) ];
        }
    }
    return (string) reset( $texts );
}

/** Texts for an attachment id (directly or through its file, which WPML duplicates share). */
function safeshield_alts_for_attachment( $id ) {
    $map = safeshield_alts_map();
    if ( isset( $map[ $id ] ) ) {
        return $map[ $id ];
    }
    $file = get_post_meta( (int) $id, '_wp_attached_file', true );
    if ( ! $file ) {
        return null;
    }
    $index = safeshield_alts_index();
    $key   = safeshield_alts_file_key( $file );
    return isset( $index[ $key ] ) ? $index[ $key ] : null;
}

/** True when an alt is empty or only repeats the file name. */
function safeshield_alts_is_placeholder( $alt, $src ) {
    $alt = trim( html_entity_decode( (string) $alt, ENT_QUOTES, 'UTF-8' ) );
    if ( '' === $alt ) {
        return true;
    }
    $stem = basename( safeshield_alts_file_key( $src ) );
    return strtolower( $alt ) === $stem || strtolower( str_replace( ' ', '-', $alt ) ) === $stem;
}

add_filter( 'wp_get_attachment_image_attributes', function ( $attr, $attachment ) {
    if ( ! is_array( $attr ) || ! is_object( $attachment ) ) {
        return $attr;
    }
    $texts = safeshield_alts_for_attachment( (int) $attachment->ID );
    if ( $texts && safeshield_alts_is_placeholder( isset( $attr['alt'] ) ? $attr['alt'] : '', isset( $attr['src'] ) ? $attr['src'] : '' ) ) {
        $text = safeshield_alts_pick( $texts );
        if ( '' !== $text ) {
            $attr['alt'] = $text;
        }
    }
    return $attr;
}, 20, 2 );

/** Fill the alt of every matching <img> tag in a page. */
function safeshield_alts_filter_html( $html ) {
    if ( ! is_string( $html ) || false === stripos( $html, '<img' ) ) {
        return $html;
    }
    $index = safeshield_alts_index();
    $map   = safeshield_alts_map();
    if ( ! $index && ! $map ) {
        return $html;
    }
    return preg_replace_callback( '#<img\b[^>]*>#i', function ( $match ) use ( $index, $map ) {
        $tag   = $match[0];
        $texts = null;
        if ( preg_match( '#\bwp-image-(\d+)\b#', $tag, $id ) && isset( $map[ (int) $id[1] ] ) ) {
            $texts = $map[ (int) $id[1] ];
        }
        $src = '';
        if ( preg_match( '#\s(?:data-src|src)\s*=\s*(["\'])([^"\']+)\1#i', $tag, $s ) ) {
            $src = $s[2];
        }
        if ( ! $texts && $src && false !== strpos( $src, '/uploads/' ) ) {
            $key = safeshield_alts_file_key( $src );
            if ( isset( $index[ $key ] ) ) {
                $texts = $index[ $key ];
            }
        }
        if ( ! $texts ) {
            return $tag;
        }
        $has_alt = preg_match( '#\salt\s*=\s*(["\'])(.*?)\1#is', $tag, $alt );
        if ( $has_alt && ! safeshield_alts_is_placeholder( $alt[2], $src ) ) {
            return $tag;
        }
        $text = safeshield_alts_pick( $texts );
        if ( '' === $text ) {
            return $tag;
        }
        $attr = ' alt="' . esc_attr( $text ) . '"';
        if ( $has_alt ) {
            return str_replace( $alt[0], $attr, $tag );
        }
        return preg_replace( '#^<img\b#i', '<img' . $attr, $tag );
    }, $html );
}

add_action( 'template_redirect', function () {
    if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        return;
    }
    if ( safeshield_alts_map() ) {
        ob_start( 'safeshield_alts_filter_html' );
    }
}, 1 );

/** Validate a submitted map; returns array( id => array( lang => text ) ) or WP_Error. */
function safeshield_alts_clean( $in ) {
    if ( ! is_array( $in ) ) {
        return safeshield_alts_error( 'alts must map attachment ids to { language: text } objects.' );
    }
    $out = array();
    foreach ( $in as $id => $texts ) {
        $id = absint( $id );
        if ( ! $id || 'attachment' !== get_post_type( $id ) || ! wp_attachment_is_image( $id ) ) {
            return safeshield_alts_error( 'Attachment ' . $id . ' is not an image in the Media Library.' );
        }
        if ( ! is_array( $texts ) || ! $texts ) {
            return safeshield_alts_error( 'Attachment ' . $id . ' needs at least one { language: text } pair.' );
        }
        $clean = array();
        foreach ( $texts as $lang => $text ) {
            $lang = strtolower( sanitize_key( (string) $lang ) );
            $text = trim( sanitize_text_field( (string) $text ) );
            if ( '' === $lang || strlen( $lang ) > 7 || '' === $text ) {
                return safeshield_alts_error( 'Attachment ' . $id . ': language codes and texts must not be empty.' );
            }
            if ( mb_strlen( $text ) > 250 ) {
                return safeshield_alts_error( 'Attachment ' . $id . ': alt texts must be 250 characters or less.' );
            }
            $clean[ $lang ] = $text;
        }
        $out[ $id ] = $clean;
    }
    return $out;
}

/** Save the texts as Media Library alts where none is set; returns the attachments changed. */
function safeshield_alts_write_library( $map, $fallback_lang ) {
    global $wpdb;
    $changed = array();
    foreach ( $map as $id => $texts ) {
        $file = get_post_meta( $id, '_wp_attached_file', true );
        $ids  = array( $id );
        if ( $file ) {
            $ids = array_unique( array_merge( $ids, array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
                "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND meta_value = %s",
                $file
            ) ) ) ) );
        }
        foreach ( $ids as $attachment_id ) {
            if ( '' !== trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) ) ) {
                continue;
            }
            $lang = apply_filters( 'wpml_element_language_code', null, array( 'element_id' => $attachment_id, 'element_type' => 'attachment' ) );
            $lang = is_string( $lang ) && isset( $texts[ $lang ] ) ? $lang : $fallback_lang;
            if ( ! isset( $texts[ $lang ] ) ) {
                continue;
            }
            update_post_meta( $attachment_id, '_wp_attachment_image_alt', $texts[ $lang ] );
            $changed[] = array( 'id' => $attachment_id, 'language' => $lang );
        }
    }
    return $changed;
}

function safeshield_alts_route( $request ) {
    if ( 'GET' === $request->get_method() ) {
        $map = safeshield_alts_map();
        return rest_ensure_response( array( 'alts' => (object) $map, 'count' => count( $map ) ) );
    }
    $body    = $request->get_json_params();
    $body    = is_array( $body ) ? $body : array();
    $unknown = array_diff( array_keys( $body ), array( 'alts', 'replace', 'write_library_alt', 'dry_run' ) );
    if ( $unknown ) {
        return safeshield_alts_error( 'Unknown fields: ' . implode( ', ', $unknown ) );
    }
    if ( ! isset( $body['alts'] ) ) {
        return safeshield_alts_error( 'Send alts.' );
    }
    $clean = safeshield_alts_clean( $body['alts'] );
    if ( is_wp_error( $clean ) ) {
        return $clean;
    }
    $next = empty( $body['replace'] ) ? array_replace( safeshield_alts_map(), $clean ) : $clean;
    $library_lang = isset( $body['write_library_alt'] ) && is_string( $body['write_library_alt'] ) ? strtolower( sanitize_key( $body['write_library_alt'] ) ) : '';
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( array( 'alts' => (object) $next, 'count' => count( $next ), 'dry_run' => true ) );
    }
    if ( $next ) {
        update_option( SAFESHIELD_ALTS_OPTION, $next, true );
    } else {
        delete_option( SAFESHIELD_ALTS_OPTION );
    }
    $library = $library_lang ? safeshield_alts_write_library( $clean, $library_lang ) : array();
    return rest_ensure_response( array(
        'alts'            => (object) safeshield_alts_map(),
        'count'           => count( safeshield_alts_map() ),
        'saved'           => true,
        'library_updated' => $library,
    ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/image-alts', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_alts_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );
