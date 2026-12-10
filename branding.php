<?php
/**
 * Site icon (favicon) and All in One SEO brand images.
 *
 * GET  safeshield/v1/branding
 * POST safeshield/v1/branding {"site_icon": 123, "social_image": 456, "organization_logo": 789, "dry_run": true}
 *
 * site_icon sets the WordPress site icon (not in the REST settings before WordPress 5.9).
 * social_image becomes AIOSEO's default Facebook/X image for pages and posts without a
 * featured image (posts with one keep using it). organization_logo goes to AIOSEO's
 * Organization schema. Each value is an image attachment id; 0 clears it.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_branding_aioseo() {
    return function_exists( 'aioseo' ) && isset( aioseo()->options );
}

function safeshield_branding_state() {
    $state = array(
        'site_icon'     => (int) get_option( 'site_icon' ),
        'site_icon_url' => get_site_icon_url( 512 ),
        'aioseo'        => safeshield_branding_aioseo(),
    );
    if ( $state['aioseo'] ) {
        $o = aioseo()->options;
        $state['facebook_source']   = $o->social->facebook->general->defaultImageSourcePosts;
        $state['facebook_default']  = $o->social->facebook->general->defaultImagePosts;
        $state['twitter_source']    = $o->social->twitter->general->defaultImageSourcePosts;
        $state['twitter_default']   = $o->social->twitter->general->defaultImagePosts;
        $state['organization_logo'] = $o->searchAppearance->global->schema->organizationLogo;
    }
    return $state;
}

function safeshield_branding_image( $value, $name ) {
    if ( ! is_numeric( $value ) || (int) $value < 0 || ( (int) $value > 0 && ! wp_attachment_is_image( (int) $value ) ) ) {
        return new WP_Error( 'safeshield_branding_image', "$name must be an image attachment id, or 0.", array( 'status' => 400 ) );
    }
    return (int) $value;
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/branding', array(
        array(
            'methods'             => 'GET',
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
            'callback'            => function () {
                return rest_ensure_response( safeshield_branding_state() );
            },
        ),
        array(
            'methods'             => 'POST',
            'permission_callback' => function () {
                return current_user_can( 'manage_options' );
            },
            'callback'            => function ( $request ) {
                $body    = (array) $request->get_json_params();
                $dry     = ! isset( $body['dry_run'] ) || (bool) $body['dry_run'];
                $changes = array();
                foreach ( array( 'site_icon', 'social_image', 'organization_logo' ) as $key ) {
                    if ( array_key_exists( $key, $body ) ) {
                        $id = safeshield_branding_image( $body[ $key ], $key );
                        if ( is_wp_error( $id ) ) {
                            return $id;
                        }
                        $changes[ $key ] = $id;
                    }
                }
                if ( ! $changes ) {
                    return new WP_Error( 'safeshield_branding_empty', 'Nothing to change.', array( 'status' => 400 ) );
                }
                if ( ( isset( $changes['social_image'] ) || isset( $changes['organization_logo'] ) ) && ! safeshield_branding_aioseo() ) {
                    return new WP_Error( 'safeshield_branding_aioseo', 'social_image and organization_logo need All in One SEO.', array( 'status' => 409 ) );
                }
                $before = safeshield_branding_state();
                if ( $dry ) {
                    return rest_ensure_response( array( 'dry_run' => true, 'changes' => $changes, 'before' => $before ) );
                }
                if ( isset( $changes['site_icon'] ) ) {
                    update_option( 'site_icon', $changes['site_icon'] );
                }
                if ( isset( $changes['social_image'] ) ) {
                    $url = $changes['social_image'] ? wp_get_attachment_url( $changes['social_image'] ) : '';
                    $o   = aioseo()->options;
                    $o->social->facebook->general->defaultImageSourcePosts = $url ? 'featured' : 'default';
                    $o->social->facebook->general->defaultImagePosts       = $url;
                    $o->social->twitter->general->defaultImageSourcePosts  = $url ? 'featured' : 'default';
                    $o->social->twitter->general->defaultImagePosts        = $url;
                }
                if ( isset( $changes['organization_logo'] ) ) {
                    aioseo()->options->searchAppearance->global->schema->organizationLogo = $changes['organization_logo'] ? wp_get_attachment_url( $changes['organization_logo'] ) : '';
                }
                if ( function_exists( 'aioseo' ) && isset( aioseo()->core->cache ) ) {
                    aioseo()->core->cache->clear();
                }
                return rest_ensure_response( array( 'before' => $before, 'after' => safeshield_branding_state() ) );
            },
        ),
    ) );
} );
