<?php
/**
 * All in One SEO: "Show in search results" per post type and taxonomy.
 *
 * Reads and writes AIOSEO's own Search Appearance setting, the same switch as in
 * AIOSEO > Search Appearance > Content Types / Taxonomies. Switched off, AIOSEO prints
 * noindex on those pages and leaves them out of its sitemap (unless a single item is
 * explicitly set to index).
 *
 * GET  safeshield/v1/aioseo/visibility
 * POST safeshield/v1/aioseo/visibility  {"type":"postTypes|taxonomies","name":"portfolio","show":false,"dry_run":true}
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_aioseo_visibility_list() {
    $out = array( 'postTypes' => array(), 'taxonomies' => array() );
    foreach ( array_keys( $out ) as $type ) {
        foreach ( aioseo()->dynamicOptions->searchAppearance->$type->all() as $name => $object ) {
            $out[ $type ][] = array(
                'name'    => $name,
                'show'    => (bool) $object['show'],
                'indexed' => ! ( 'postTypes' === $type ? aioseo()->helpers->isPostTypeNoindexed( $name ) : aioseo()->helpers->isTaxonomyNoindexed( $name ) ),
            );
        }
    }
    return $out;
}

add_action( 'rest_api_init', function () {
    $permission = function () {
        return current_user_can( 'manage_options' );
    };
    $available = function () {
        return function_exists( 'aioseo' ) && isset( aioseo()->dynamicOptions );
    };

    register_rest_route( 'safeshield/v1', '/aioseo/visibility', array(
        array(
            'methods'             => 'GET',
            'permission_callback' => $permission,
            'callback'            => function () use ( $available ) {
                if ( ! $available() ) {
                    return new WP_Error( 'safeshield_aioseo_inactive', 'All in One SEO is not active.', array( 'status' => 409 ) );
                }
                return rest_ensure_response( safeshield_aioseo_visibility_list() );
            },
        ),
        array(
            'methods'             => 'POST',
            'permission_callback' => $permission,
            'args'                => array(
                'type'    => array( 'type' => 'string', 'enum' => array( 'postTypes', 'taxonomies' ), 'required' => true ),
                'name'    => array( 'type' => 'string', 'required' => true ),
                'show'    => array( 'type' => 'boolean', 'required' => true ),
                'dry_run' => array( 'type' => 'boolean', 'default' => true ),
            ),
            'callback'            => function ( $request ) use ( $available ) {
                if ( ! $available() ) {
                    return new WP_Error( 'safeshield_aioseo_inactive', 'All in One SEO is not active.', array( 'status' => 409 ) );
                }
                $type = $request['type'];
                $name = sanitize_key( $request['name'] );
                $show = (bool) $request['show'];
                // AIOSEO's options object keeps the path of the current chain internally, so
                // every access is written as one full chain instead of reusing a sub-object.
                if ( ! aioseo()->dynamicOptions->searchAppearance->$type->has( $name ) ) {
                    return new WP_Error( 'safeshield_aioseo_unknown', "AIOSEO has no $type entry named $name.", array( 'status' => 404 ) );
                }
                $before = (bool) aioseo()->dynamicOptions->searchAppearance->$type->$name->show;
                if ( ! $request['dry_run'] && $before !== $show ) {
                    aioseo()->dynamicOptions->searchAppearance->$type->$name->show = $show;
                    if ( isset( aioseo()->sitemap->cache ) && method_exists( aioseo()->sitemap->cache, 'clear' ) ) {
                        aioseo()->sitemap->cache->clear();
                    }
                }
                $after = (bool) aioseo()->dynamicOptions->searchAppearance->$type->$name->show;
                if ( ! $request['dry_run'] && $after !== $show ) {
                    return new WP_Error( 'safeshield_aioseo_not_saved', 'AIOSEO did not store the new value.', array( 'status' => 500 ) );
                }
                return rest_ensure_response( array(
                    'type'    => $type,
                    'name'    => $name,
                    'before'  => $before,
                    'after'   => $request['dry_run'] ? $before : $after,
                    'dry_run' => (bool) $request['dry_run'],
                ) );
            },
        ),
    ) );
} );
