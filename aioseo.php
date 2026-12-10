<?php
/**
 * All in One SEO (AIOSEO 4.x) support for the guarded /seo endpoint.
 *
 * The /seo route reads and writes Yoast when Yoast is active. On sites that run
 * AIOSEO instead, these helpers expose the same fields (seo_title,
 * meta_description, focus_keyword, indexing) through AIOSEO's own Post model,
 * which stores them in the {prefix}aioseo_posts table.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** True when Yoast SEO is loaded. */
function safeshield_seo_yoast_active() {
    return defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Meta' );
}

/** True when AIOSEO 4.x and its Post model are loaded. */
function safeshield_seo_aioseo_active() {
    return ( defined( 'AIOSEO_VERSION' ) || function_exists( 'aioseo' ) )
        && class_exists( 'AIOSEO\\Plugin\\Common\\Models\\Post' );
}

/** The SEO plugin the /seo endpoint works with: yoast, aioseo or null. Yoast wins if both run. */
function safeshield_seo_provider() {
    if ( safeshield_seo_yoast_active() ) {
        return 'yoast';
    }
    if ( safeshield_seo_aioseo_active() ) {
        return 'aioseo';
    }
    return null;
}

/** Load the AIOSEO Post model for one post (a new, unsaved model when none exists yet). */
function safeshield_aioseo_model( $post_id ) {
    $class = 'AIOSEO\\Plugin\\Common\\Models\\Post';
    return $class::getPost( $post_id );
}

/** AIOSEO keeps keyphrases as JSON; return them as a decoded object. */
function safeshield_aioseo_keyphrases( $model ) {
    $value = isset( $model->keyphrases ) ? $model->keyphrases : null;
    if ( is_string( $value ) ) {
        $value = json_decode( $value );
    }
    if ( is_array( $value ) ) {
        $value = json_decode( wp_json_encode( $value ) );
    }
    if ( ! is_object( $value ) ) {
        $value = new stdClass();
    }
    if ( ! isset( $value->focus ) || ! is_object( $value->focus ) ) {
        $value->focus = new stdClass();
    }
    if ( ! isset( $value->additional ) || ! is_array( $value->additional ) ) {
        $value->additional = array();
    }
    return $value;
}

/** Read the AIOSEO fields in the same shape as the Yoast fields. */
function safeshield_aioseo_read_fields( $post_id ) {
    $model = safeshield_aioseo_model( $post_id );
    $keyphrases = safeshield_aioseo_keyphrases( $model );
    $use_default = ! isset( $model->robots_default ) || (bool) $model->robots_default;
    $noindex = ! empty( $model->robots_noindex );
    $indexing = $use_default ? 'default' : ( $noindex ? 'noindex' : 'index' );
    return array(
        'seo_title'        => isset( $model->title ) ? (string) $model->title : '',
        'meta_description' => isset( $model->description ) ? (string) $model->description : '',
        'focus_keyword'    => isset( $keyphrases->focus->keyphrase ) ? (string) $keyphrases->focus->keyphrase : '',
        'indexing'         => $indexing,
    );
}

/**
 * Write validated fields through the AIOSEO Post model.
 *
 * @param int         $post_id   Post ID.
 * @param array       $validated Sanitized seo_title / meta_description / focus_keyword values.
 * @param string|null $indexing  default, index, noindex or null to leave robots unchanged.
 * @return true|WP_Error
 */
function safeshield_aioseo_write_fields( $post_id, $validated, $indexing ) {
    $model = safeshield_aioseo_model( $post_id );
    if ( empty( $model->post_id ) ) {
        $model->post_id = $post_id;
    }
    if ( array_key_exists( 'seo_title', $validated ) ) {
        $model->title = $validated['seo_title'];
    }
    if ( array_key_exists( 'meta_description', $validated ) ) {
        $model->description = $validated['meta_description'];
    }
    if ( array_key_exists( 'focus_keyword', $validated ) ) {
        $keyphrases = safeshield_aioseo_keyphrases( $model );
        $keyphrases->focus->keyphrase = $validated['focus_keyword'];
        // AIOSEO recomputes the score and analysis the next time the editor opens.
        $keyphrases->focus->score = 0;
        $keyphrases->focus->analysis = new stdClass();
        $model->keyphrases = $keyphrases;
    }
    if ( null !== $indexing ) {
        $model->robots_default = 'default' === $indexing;
        $model->robots_noindex = 'noindex' === $indexing;
    }
    $model->updated = gmdate( 'Y-m-d H:i:s' );
    $model->save();

    // Read back and confirm every requested value was stored.
    $saved = safeshield_aioseo_read_fields( $post_id );
    foreach ( $validated as $name => $value ) {
        if ( $saved[ $name ] !== $value ) {
            return new WP_Error(
                'aioseo_write_not_verified',
                sprintf( 'AIOSEO did not store the %s value.', sanitize_key( $name ) ),
                array( 'status' => 500 )
            );
        }
    }
    if ( null !== $indexing && $saved['indexing'] !== $indexing ) {
        return new WP_Error( 'aioseo_write_not_verified', 'AIOSEO did not store the indexing value.', array( 'status' => 500 ) );
    }
    return true;
}
