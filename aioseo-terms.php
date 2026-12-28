<?php
/**
 * SEO title and meta description of category, tag and attribute archives with All in One SEO
 * (2.29.0). The free AIOSEO has no per-term fields, so the values are kept as term meta and
 * passed to AIOSEO through its own filters. Written by safeshield/v1/term-seo. Without a meta
 * description of its own, a term keeps AIOSEO's default (normally the term description).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_TERM_SEO_META = array(
    'seo_title'        => '_safeshield_seo_title',
    'meta_description' => '_safeshield_meta_description',
);

function safeshield_aioseo_term_read( $term_id ) {
    $out = array();
    foreach ( SAFESHIELD_TERM_SEO_META as $field => $key ) {
        $out[ $field ] = (string) get_term_meta( $term_id, $key, true );
    }
    return $out;
}

/** Store the given fields; an empty string clears a field. */
function safeshield_aioseo_term_write( $term_id, $values ) {
    foreach ( SAFESHIELD_TERM_SEO_META as $field => $key ) {
        if ( ! array_key_exists( $field, $values ) ) {
            continue;
        }
        if ( '' === $values[ $field ] ) {
            delete_term_meta( $term_id, $key );
        } else {
            update_term_meta( $term_id, $key, wp_slash( $values[ $field ] ) );
        }
    }
}

/** The stored value for the term archive being viewed, or the fallback. */
function safeshield_aioseo_term_value( $field, $fallback ) {
    if ( is_admin() || ! ( is_category() || is_tag() || is_tax() ) ) {
        return $fallback;
    }
    $term = get_queried_object();
    if ( ! $term instanceof WP_Term ) {
        return $fallback;
    }
    $value = (string) get_term_meta( $term->term_id, SAFESHIELD_TERM_SEO_META[ $field ], true );
    return '' !== $value ? $value : $fallback;
}

add_filter( 'aioseo_title', function ( $title ) {
    return safeshield_aioseo_term_value( 'seo_title', $title );
} );

add_filter( 'aioseo_description', function ( $description ) {
    return safeshield_aioseo_term_value( 'meta_description', $description );
} );

foreach ( array( 'aioseo_facebook_tags' => 'og', 'aioseo_twitter_tags' => 'twitter' ) as $safeshield_hook => $safeshield_prefix ) {
    add_filter( $safeshield_hook, function ( $tags ) use ( $safeshield_prefix ) {
        if ( ! is_array( $tags ) ) {
            return $tags;
        }
        foreach ( array( 'title' => 'seo_title', 'description' => 'meta_description' ) as $tag => $field ) {
            $name  = $safeshield_prefix . ':' . $tag;
            $value = safeshield_aioseo_term_value( $field, '' );
            if ( '' !== $value ) {
                $tags[ $name ] = $value;
            }
        }
        return $tags;
    } );
}
unset( $safeshield_hook, $safeshield_prefix );
