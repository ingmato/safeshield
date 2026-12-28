<?php
/**
 * Plugin Name: Safeshield
 * Description: Companion plugin for the WordPress MCP: guarded REST endpoints for SEO, schema, page builders, translations, security scans and maintenance. Updates itself from GitHub releases.
 * Version: 2.29.0
 * Update URI: https://github.com/ingmato/safeshield
 * Author: Safeshield
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_elementor_rest_auth( $allowed, $meta_key, $object_id ) {
    return current_user_can( 'edit_post', $object_id );
}

function safeshield_register_elementor_rest_meta() {
    foreach ( array( 'page', 'post', 'product', 'ohio_portfolio', 'portfolio-item' ) as $post_type ) {
        if ( ! post_type_exists( $post_type ) ) { continue; }
        if ( 'product' === $post_type && did_action( 'elementor/loaded' ) ) {
            add_post_type_support( 'product', 'elementor' );
        }
        // Registered REST post meta is exposed only for post types supporting custom fields.
        add_post_type_support( $post_type, 'custom-fields' );

        $common = array(
            'single'        => true,
            'auth_callback' => 'safeshield_elementor_rest_auth',
        );

        register_post_meta(
            $post_type,
            '_elementor_edit_mode',
            array_merge(
                $common,
                array(
                    'type'         => 'string',
                    'default'      => '',
                    'show_in_rest' => array(
                        'schema' => array(
                            'type' => 'string',
                            'enum' => array( '', 'builder' ),
                        ),
                    ),
                )
            )
        );

        register_post_meta(
            $post_type,
            '_elementor_template_type',
            array_merge(
                $common,
                array(
                    'type'         => 'string',
                    'default'      => '',
                    'show_in_rest' => true,
                )
            )
        );

        register_post_meta(
            $post_type,
            '_elementor_data',
            array_merge(
                $common,
                array(
                    'type'         => 'string',
                    'default'      => '',
                    'show_in_rest' => true,
                )
            )
        );

        register_post_meta(
            $post_type,
            '_elementor_page_settings',
            array_merge(
                $common,
                array(
                    'type'         => 'object',
                    'default'      => array(),
                    'show_in_rest' => array(
                        'schema' => array(
                            'type'                 => 'object',
                            'properties'           => array(),
                            'additionalProperties' => true,
                        ),
                    ),
                )
            )
        );
    }
}
add_action( 'init', 'safeshield_register_elementor_rest_meta', 30 );

/**
 * Expose the ordinary WordPress administration settings that core does not
 * include in wp/v2/settings. Secret-bearing options and plugin internals are
 * deliberately excluded.
 */
function safeshield_register_extended_rest_settings() {
    $settings = array(
        // General and account settings.
        'home'                         => array( 'type' => 'string', 'format' => 'uri' ),
        'users_can_register'           => array( 'type' => 'boolean' ),
        'default_role'                 => array( 'type' => 'string' ),

        // Reading and visibility.
        'blog_public'                  => array( 'type' => 'integer', 'enum' => array( 0, 1 ) ),

        // Discussion.
        'default_pingback_flag'        => array( 'type' => 'boolean' ),
        'ping_sites'                   => array( 'type' => 'string' ),
        'require_name_email'           => array( 'type' => 'boolean' ),
        'comment_registration'         => array( 'type' => 'boolean' ),
        'close_comments_for_old_posts' => array( 'type' => 'boolean' ),
        'close_comments_days_old'      => array( 'type' => 'integer', 'minimum' => 0 ),
        'thread_comments'              => array( 'type' => 'boolean' ),
        'thread_comments_depth'        => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 10 ),
        'page_comments'                => array( 'type' => 'boolean' ),
        'comments_per_page'            => array( 'type' => 'integer', 'minimum' => 1, 'maximum' => 100 ),
        'default_comments_page'        => array( 'type' => 'string', 'enum' => array( 'newest', 'oldest' ) ),
        'comment_order'                => array( 'type' => 'string', 'enum' => array( 'asc', 'desc' ) ),
        'comments_notify'              => array( 'type' => 'boolean' ),
        'moderation_notify'            => array( 'type' => 'boolean' ),
        'comment_moderation'           => array( 'type' => 'boolean' ),
        'comment_whitelist'            => array( 'type' => 'boolean' ),
        'show_comments_cookies_opt_in' => array( 'type' => 'boolean' ),
        'comment_max_links'            => array( 'type' => 'integer', 'minimum' => 0 ),
        'moderation_keys'              => array( 'type' => 'string' ),
        'disallowed_keys'              => array( 'type' => 'string' ),
        'show_avatars'                 => array( 'type' => 'boolean' ),
        'avatar_rating'                => array( 'type' => 'string', 'enum' => array( 'G', 'PG', 'R', 'X' ) ),
        'avatar_default'               => array( 'type' => 'string' ),

        // Media.
        'thumbnail_size_w'             => array( 'type' => 'integer', 'minimum' => 0 ),
        'thumbnail_size_h'             => array( 'type' => 'integer', 'minimum' => 0 ),
        'thumbnail_crop'               => array( 'type' => 'boolean' ),
        'medium_size_w'                => array( 'type' => 'integer', 'minimum' => 0 ),
        'medium_size_h'                => array( 'type' => 'integer', 'minimum' => 0 ),
        'medium_large_size_w'          => array( 'type' => 'integer', 'minimum' => 0 ),
        'medium_large_size_h'          => array( 'type' => 'integer', 'minimum' => 0 ),
        'large_size_w'                 => array( 'type' => 'integer', 'minimum' => 0 ),
        'large_size_h'                 => array( 'type' => 'integer', 'minimum' => 0 ),
        'uploads_use_yearmonth_folders'=> array( 'type' => 'boolean' ),
        'image_default_link_type'      => array( 'type' => 'string', 'enum' => array( 'none', 'file', 'post' ) ),
        'image_default_size'           => array( 'type' => 'string', 'enum' => array( 'thumbnail', 'medium', 'large', 'full' ) ),
        'image_default_align'          => array( 'type' => 'string', 'enum' => array( 'none', 'left', 'center', 'right' ) ),

        // Permalinks and privacy.
        'permalink_structure'          => array( 'type' => 'string' ),
        'category_base'                => array( 'type' => 'string' ),
        'tag_base'                     => array( 'type' => 'string' ),
        'wp_page_for_privacy_policy'   => array( 'type' => 'integer', 'minimum' => 0 ),
    );

    foreach ( $settings as $name => $schema ) {
        register_setting(
            'safeshield_rest_settings',
            $name,
            array(
                'type'         => $schema['type'],
                'show_in_rest' => array( 'schema' => $schema ),
            )
        );
    }
}
add_action( 'init', 'safeshield_register_extended_rest_settings', 30 );

/** Flush rewrite rules only when one of the exposed permalink options changes. */
function safeshield_flush_rewrite_rules_after_rest_setting_update() {
    flush_rewrite_rules( false );
}
add_action( 'update_option_permalink_structure', 'safeshield_flush_rewrite_rules_after_rest_setting_update' );
add_action( 'update_option_category_base', 'safeshield_flush_rewrite_rules_after_rest_setting_update' );
add_action( 'update_option_tag_base', 'safeshield_flush_rewrite_rules_after_rest_setting_update' );

/** Restrict maintenance endpoints to administrators. */
function safeshield_rest_maintenance_permission() {
    return current_user_can( 'manage_options' );
}

/** Clear WordPress and supported page-cache plugin caches. */
function safeshield_rest_clear_site_cache() {
    $providers = array();

    wp_cache_flush();
    $providers[] = 'wordpress_object_cache';

    if ( function_exists( 'rocket_clean_domain' ) ) {
        rocket_clean_domain();
        $providers[] = 'wp_rocket';
    }

    if ( function_exists( 'w3tc_flush_all' ) ) {
        w3tc_flush_all();
        $providers[] = 'w3_total_cache';
    }

    if ( function_exists( 'wp_cache_clear_cache' ) ) {
        wp_cache_clear_cache();
        $providers[] = 'wp_super_cache';
    }

    if ( function_exists( 'sg_cachepress_purge_cache' ) ) {
        sg_cachepress_purge_cache();
        $providers[] = 'siteground_optimizer';
    }

    if ( has_action( 'litespeed_purge_all' ) ) {
        do_action( 'litespeed_purge_all' );
        $providers[] = 'litespeed_cache';
    }

    return rest_ensure_response(
        array(
            'success'   => true,
            'providers' => array_values( array_unique( $providers ) ),
            'message'   => 'The available WordPress caches were cleared.',
        )
    );
}

/** Clear Elementor generated files so Elementor rebuilds them on demand. */
function safeshield_rest_regenerate_elementor() {
    if ( ! did_action( 'elementor/loaded' ) || ! class_exists( '\\Elementor\\Plugin' ) ) {
        return new WP_Error(
            'elementor_not_available',
            'Elementor is not active or has not finished loading.',
            array( 'status' => 409 )
        );
    }

    $elementor = \Elementor\Plugin::$instance;
    if ( ! isset( $elementor->files_manager ) || ! method_exists( $elementor->files_manager, 'clear_cache' ) ) {
        return new WP_Error(
            'elementor_files_manager_unavailable',
            'The Elementor files manager is unavailable.',
            array( 'status' => 409 )
        );
    }

    $elementor->files_manager->clear_cache();

    return rest_ensure_response(
        array(
            'success' => true,
            'message' => 'Elementor generated files and cache were cleared and will rebuild on demand.',
        )
    );
}

/** Register guarded maintenance actions used by the local MCP server. */
function safeshield_register_maintenance_rest_routes() {
    register_rest_route(
        'safeshield/v1',
        '/maintenance/clear-cache',
        array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'safeshield_rest_clear_site_cache',
            'permission_callback' => 'safeshield_rest_maintenance_permission',
        )
    );

    register_rest_route(
        'safeshield/v1',
        '/maintenance/regenerate-elementor',
        array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'safeshield_rest_regenerate_elementor',
            'permission_callback' => 'safeshield_rest_maintenance_permission',
        )
    );
}
add_action( 'rest_api_init', 'safeshield_register_maintenance_rest_routes' );

/** Report whether the standard Ohio Portfolio project section is visible. */
function safeshield_rest_get_ohio_project_section_visibility() {
    return rest_ensure_response(
        array(
            'visible'  => (bool) get_option( 'safeshield_ohio_project_section_visible', true ),
            'selector' => '.single-ohio_portfolio .project-page.project-layout5',
        )
    );
}

/** Show or hide the standard Ohio Portfolio project section without editing theme files. */
function safeshield_rest_set_ohio_project_section_visibility( $request ) {
    $body = $request->get_json_params();
    if ( ! array_key_exists( 'visible', $body ) || ! is_bool( $body['visible'] ) ) {
        return new WP_Error(
            'invalid_visibility',
            'The visible property must be a JSON boolean.',
            array( 'status' => 400 )
        );
    }

    update_option( 'safeshield_ohio_project_section_visible', $body['visible'], false );
    return safeshield_rest_get_ohio_project_section_visibility();
}

/** Hide the Ohio-generated project wrapper when the guarded option is disabled. */
function safeshield_ohio_project_section_styles() {
    if ( get_option( 'safeshield_ohio_project_section_visible', true ) ) {
        return;
    }
    echo '<style id="safeshield-ohio-project-section-visibility">.single-ohio_portfolio .project-page.project-layout5{display:none!important}</style>';
}
add_action( 'wp_head', 'safeshield_ohio_project_section_styles', 100 );

/** Register the reversible Ohio Portfolio display setting. */
function safeshield_register_ohio_display_rest_routes() {
    register_rest_route(
        'safeshield/v1',
        '/display/ohio-project-section',
        array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => 'safeshield_rest_get_ohio_project_section_visibility',
                'permission_callback' => 'safeshield_rest_maintenance_permission',
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => 'safeshield_rest_set_ohio_project_section_visibility',
                'permission_callback' => 'safeshield_rest_maintenance_permission',
            ),
        )
    );
}
add_action( 'rest_api_init', 'safeshield_register_ohio_display_rest_routes' );

/** Map MCP content kinds to WordPress post types supported by the SEO endpoint. */
function safeshield_seo_post_type_for_kind( $kind ) {
    $types = array(
        'posts'          => 'post',
        'pages'          => 'page',
        'products'       => 'product',
        'ohio_portfolio' => 'ohio_portfolio',
        'portfolio-item' => 'portfolio-item',
    );
    return isset( $types[ $kind ] ) ? $types[ $kind ] : null;
}

/** Resolve one supported item for Yoast metadata operations. */
function safeshield_rest_get_seo_post( $request ) {
    $expected_type = safeshield_seo_post_type_for_kind( $request['kind'] );
    $post = get_post( absint( $request['id'] ) );
    if ( ! $expected_type || ! $post || $expected_type !== $post->post_type ) {
        return new WP_Error(
            'seo_content_not_found',
            'The requested content item or content type was not found.',
            array( 'status' => 404 )
        );
    }
    return $post;
}

/** Require permission to edit the requested content item. */
function safeshield_rest_seo_permission( $request ) {
    return current_user_can( 'edit_post', absint( $request['id'] ) );
}

/** Read the supported Yoast SEO fields for one content item. */
function safeshield_rest_read_yoast_seo( $request ) {
    $post = safeshield_rest_get_seo_post( $request );
    if ( is_wp_error( $post ) ) {
        return $post;
    }

    $provider = safeshield_seo_provider();
    if ( 'aioseo' === $provider ) {
        $fields = safeshield_aioseo_read_fields( $post->ID );
    } else {
        $robots_value = (string) get_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', true );
        $fields = array(
            'seo_title'        => (string) get_post_meta( $post->ID, '_yoast_wpseo_title', true ),
            'meta_description' => (string) get_post_meta( $post->ID, '_yoast_wpseo_metadesc', true ),
            'focus_keyword'    => (string) get_post_meta( $post->ID, '_yoast_wpseo_focuskw', true ),
            'indexing'         => '1' === $robots_value ? 'noindex' : ( '2' === $robots_value ? 'index' : 'default' ),
        );
    }
    $og_image_id = 'yoast' === $provider ? (int) get_post_meta( $post->ID, '_yoast_wpseo_opengraph-image-id', true ) : 0;
    $og_image    = 'yoast' === $provider ? (string) get_post_meta( $post->ID, '_yoast_wpseo_opengraph-image', true ) : '';
    $indexing = $fields['indexing'];
    return rest_ensure_response(
        array(
            'id'               => $post->ID,
            'post_type'        => $post->post_type,
            'status'           => $post->post_status,
            'title'            => get_the_title( $post ),
            'link'             => get_permalink( $post ),
            'seo_plugin'       => $provider,
            'yoast_active'     => 'yoast' === $provider,
            'aioseo_active'    => safeshield_seo_aioseo_active(),
            'seo_title'        => $fields['seo_title'],
            'meta_description' => $fields['meta_description'],
            'focus_keyword'    => $fields['focus_keyword'],
            'indexing'         => $indexing,
            'noindex'          => 'default' === $indexing ? null : 'noindex' === $indexing,
            'og_image_id'      => $og_image_id,
            'og_image'         => $og_image,
        )
    );
}

/** Update only the supported Yoast SEO fields and return the saved values. */
function safeshield_rest_update_yoast_seo( $request ) {
    $post = safeshield_rest_get_seo_post( $request );
    if ( is_wp_error( $post ) ) {
        return $post;
    }
    $provider = safeshield_seo_provider();
    if ( null === $provider ) {
        return new WP_Error(
            'seo_plugin_not_active',
            'Neither Yoast SEO nor All in One SEO is active on this site.',
            array( 'status' => 409 )
        );
    }

    $body = $request->get_json_params();
    $fields = array(
        'seo_title'        => array( 'yoast' => 'title', 'meta' => '_yoast_wpseo_title', 'limit' => 1000 ),
        'meta_description' => array( 'yoast' => 'metadesc', 'meta' => '_yoast_wpseo_metadesc', 'limit' => 2000 ),
        'focus_keyword'    => array( 'yoast' => 'focuskw', 'meta' => '_yoast_wpseo_focuskw', 'limit' => 500 ),
    );
    if ( ! is_array( $body ) ) {
        return new WP_Error( 'invalid_yoast_body', 'Provide a JSON object.', array( 'status' => 400 ) );
    }
    $indexing_values = array( 'default' => '0', 'index' => '2', 'noindex' => '1' );
    if ( array_key_exists( 'indexing', $body ) && ( ! is_string( $body['indexing'] ) || ! isset( $indexing_values[ $body['indexing'] ] ) ) ) {
        return new WP_Error( 'invalid_yoast_indexing', 'indexing must be default, index or noindex.', array( 'status' => 400 ) );
    }
    $og_image_id = null;
    if ( array_key_exists( 'og_image_id', $body ) ) {
        if ( 'yoast' !== $provider ) {
            return new WP_Error( 'og_image_needs_yoast', 'og_image_id is supported with Yoast SEO only.', array( 'status' => 400 ) );
        }
        $og_image_id = is_numeric( $body['og_image_id'] ) ? (int) $body['og_image_id'] : -1;
        if ( $og_image_id < 0 || ( $og_image_id > 0 && ! wp_attachment_is_image( $og_image_id ) ) ) {
            return new WP_Error( 'invalid_og_image', 'og_image_id must be an image attachment id, or 0 to remove the image.', array( 'status' => 400 ) );
        }
    }
    $provided = array_intersect( array_keys( $body ), array_merge( array_keys( $fields ), array( 'indexing', 'og_image_id' ) ) );
    if ( empty( $provided ) ) {
        return new WP_Error(
            'empty_yoast_update',
            'Provide at least one Yoast SEO field to update.',
            array( 'status' => 400 )
        );
    }

    $validated = array();
    foreach ( $provided as $name ) {
        if ( 'indexing' === $name || 'og_image_id' === $name ) {
            continue;
        }
        if ( ! is_string( $body[ $name ] ) ) {
            return new WP_Error(
                'invalid_yoast_value',
                sprintf( 'The %s value must be a string.', sanitize_key( $name ) ),
                array( 'status' => 400 )
            );
        }
        $value = 'meta_description' === $name
            ? sanitize_textarea_field( $body[ $name ] )
            : sanitize_text_field( $body[ $name ] );
        if ( strlen( $value ) > $fields[ $name ]['limit'] ) {
            return new WP_Error(
                'yoast_value_too_long',
                sprintf( 'The %s value is too long.', sanitize_key( $name ) ),
                array( 'status' => 400 )
            );
        }
        $validated[ $name ] = $value;
    }

    if ( 'aioseo' === $provider ) {
        $written = safeshield_aioseo_write_fields(
            $post->ID,
            $validated,
            array_key_exists( 'indexing', $body ) ? $body['indexing'] : null
        );
        if ( is_wp_error( $written ) ) {
            return $written;
        }
        clean_post_cache( $post->ID );
        return safeshield_rest_read_yoast_seo( $request );
    }

    foreach ( $validated as $name => $value ) {
        if ( class_exists( 'WPSEO_Meta' ) && method_exists( 'WPSEO_Meta', 'set_value' ) ) {
            WPSEO_Meta::set_value( $fields[ $name ]['yoast'], $value, $post->ID );
        } else {
            update_post_meta( $post->ID, $fields[ $name ]['meta'], $value );
        }
    }

    if ( array_key_exists( 'indexing', $body ) ) {
        $robots_value = $indexing_values[ $body['indexing'] ];
        if ( class_exists( 'WPSEO_Meta' ) && method_exists( 'WPSEO_Meta', 'set_value' ) ) {
            WPSEO_Meta::set_value( 'meta-robots-noindex', $robots_value, $post->ID );
        } else {
            update_post_meta( $post->ID, '_yoast_wpseo_meta-robots-noindex', $robots_value );
        }
    }

    if ( null !== $og_image_id ) {
        $og_url = $og_image_id ? (string) wp_get_attachment_url( $og_image_id ) : '';
        if ( class_exists( 'WPSEO_Meta' ) && method_exists( 'WPSEO_Meta', 'set_value' ) ) {
            WPSEO_Meta::set_value( 'opengraph-image', $og_url, $post->ID );
            WPSEO_Meta::set_value( 'opengraph-image-id', $og_image_id ? (string) $og_image_id : '', $post->ID );
        } else {
            update_post_meta( $post->ID, '_yoast_wpseo_opengraph-image', $og_url );
            update_post_meta( $post->ID, '_yoast_wpseo_opengraph-image-id', $og_image_id ? (string) $og_image_id : '' );
        }
    }

    // Trigger WordPress and Yoast save hooks so the indexable representation is refreshed.
    wp_update_post( array( 'ID' => $post->ID ) );
    clean_post_cache( $post->ID );
    return safeshield_rest_read_yoast_seo( $request );
}

/** Register guarded Yoast SEO endpoints for the supported content types. */
function safeshield_register_yoast_seo_rest_routes() {
    register_rest_route(
        'safeshield/v1',
        '/seo/(?P<kind>posts|pages|products|ohio_portfolio|portfolio-item)/(?P<id>\\d+)',
        array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => 'safeshield_rest_read_yoast_seo',
                'permission_callback' => 'safeshield_rest_seo_permission',
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => 'safeshield_rest_update_yoast_seo',
                'permission_callback' => 'safeshield_rest_seo_permission',
            ),
        )
    );
}
add_action( 'rest_api_init', 'safeshield_register_yoast_seo_rest_routes' );

/**
 * Yoast search appearance per taxonomy (2.9.0): "Show in search results" (noindex-tax-*),
 * which also removes the taxonomy sitemap. Read and written through safeshield/v1/seo/taxonomies.
 */
function safeshield_yoast_taxonomy_rows() {
    $titles = get_option( 'wpseo_titles' );
    $titles = is_array( $titles ) ? $titles : array();
    $rows   = array();
    foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $name => $taxonomy ) {
        if ( in_array( $name, array( 'post_format', 'translation_priority' ), true ) ) {
            continue;
        }
        $noindex = ! empty( $titles[ 'noindex-tax-' . $name ] );
        $rows[]  = array(
            'taxonomy'           => $name,
            'label'              => $taxonomy->label,
            'noindex'            => $noindex,
            'in_search_results'  => ! $noindex,
            'terms'              => (int) wp_count_terms( array( 'taxonomy' => $name, 'hide_empty' => false ) ),
            'sitemap'            => home_url( '/' . $name . '-sitemap.xml' ),
        );
    }
    return $rows;
}

function safeshield_rest_yoast_taxonomies( $request ) {
    if ( ! defined( 'WPSEO_VERSION' ) ) {
        return new WP_Error( 'yoast_missing', 'Yoast SEO is not active.', array( 'status' => 400 ) );
    }
    if ( 'GET' === $request->get_method() ) {
        return rest_ensure_response( array( 'taxonomies' => safeshield_yoast_taxonomy_rows() ) );
    }
    $body    = $request->get_json_params();
    $body    = is_array( $body ) ? $body : array();
    $unknown = array_diff( array_keys( $body ), array( 'taxonomy', 'noindex', 'dry_run' ) );
    if ( $unknown ) {
        return new WP_Error( 'unknown_fields', 'Unknown fields: ' . implode( ', ', $unknown ), array( 'status' => 400 ) );
    }
    $name = isset( $body['taxonomy'] ) ? (string) $body['taxonomy'] : '';
    $tax  = $name ? get_taxonomy( $name ) : false;
    if ( ! $tax || ! $tax->public ) {
        return new WP_Error( 'invalid_taxonomy', 'taxonomy must be a public taxonomy name.', array( 'status' => 400 ) );
    }
    if ( ! isset( $body['noindex'] ) || ! is_bool( $body['noindex'] ) ) {
        return new WP_Error( 'invalid_noindex', 'noindex must be a JSON boolean.', array( 'status' => 400 ) );
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( array( 'taxonomy' => $name, 'noindex' => $body['noindex'], 'dry_run' => true ) );
    }
    $key = 'noindex-tax-' . $name;
    if ( class_exists( 'WPSEO_Options' ) && method_exists( 'WPSEO_Options', 'set' ) ) {
        WPSEO_Options::set( $key, $body['noindex'] );
    }
    $titles = get_option( 'wpseo_titles' );
    $titles = is_array( $titles ) ? $titles : array();
    if ( ( ! empty( $titles[ $key ] ) ) !== $body['noindex'] ) {
        $titles[ $key ] = $body['noindex'];
        update_option( 'wpseo_titles', $titles );
    }
    if ( class_exists( 'WPSEO_Sitemaps_Cache' ) ) {
        WPSEO_Sitemaps_Cache::clear();
    }
    return rest_ensure_response( array( 'taxonomies' => safeshield_yoast_taxonomy_rows(), 'saved' => true ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/seo/taxonomies', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_rest_yoast_taxonomies',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );

/** Keep only Ohio's ACF Page Settings fields and their field-key references. */
function safeshield_ohio_page_settings_meta( $page_id ) {
    $settings = array();
    foreach ( get_post_meta( $page_id ) as $key => $values ) {
        if ( 'page' !== $key && '_page' !== $key
            && 0 !== strpos( $key, 'page_' ) && 0 !== strpos( $key, '_page_' ) ) {
            continue;
        }
        $settings[ $key ] = array_map( 'maybe_unserialize', $values );
    }
    ksort( $settings );
    return $settings;
}

/** Resolve a real WordPress page; revisions and other post types are excluded. */
function safeshield_rest_get_ohio_settings_page( $page_id ) {
    $post = get_post( absint( $page_id ) );
    if ( ! $post || 'page' !== $post->post_type ) {
        return new WP_Error(
            'ohio_page_not_found',
            'The requested WordPress page was not found.',
            array( 'status' => 404 )
        );
    }
    return $post;
}

/** Read all stored Ohio Page Settings for a page, without Elementor or SEO data. */
function safeshield_rest_read_ohio_page_settings( $request ) {
    $page = safeshield_rest_get_ohio_settings_page( $request['id'] );
    if ( is_wp_error( $page ) ) {
        return $page;
    }
    $settings = safeshield_ohio_page_settings_meta( $page->ID );
    return rest_ensure_response(
        array(
            'id'         => $page->ID,
            'title'      => get_the_title( $page ),
            'status'     => $page->post_status,
            'meta_count' => count( $settings ),
            'settings'   => $settings,
            'hash' => safeshield_op_hash( safeshield_op_snapshot( $page->ID ) ),
            'writable_fields' => safeshield_op_schema( safeshield_op_fields( $page->ID ) ),
            'values' => safeshield_op_values( $page->ID, safeshield_op_fields( $page->ID ) ),
        )
    );
}

/** Check edit access to a page whose Ohio settings are being read. */
function safeshield_rest_ohio_page_read_permission( $request ) {
    return current_user_can( 'edit_post', absint( $request['id'] ) );
}

/** Check edit access to both pages before previewing or copying settings. */
function safeshield_rest_ohio_page_copy_permission( $request ) {
    $body = $request->get_json_params();
    if ( ! is_array( $body ) ) {
        return false;
    }
    return current_user_can( 'edit_post', absint( isset( $body['source_page_id'] ) ? $body['source_page_id'] : 0 ) )
        && current_user_can( 'edit_post', absint( isset( $body['target_page_id'] ) ? $body['target_page_id'] : 0 ) );
}

/** Preview or copy every Ohio Page Settings meta field from one page to another. */
function safeshield_rest_copy_ohio_page_settings( $request ) {
    $body = $request->get_json_params();
    $source = safeshield_rest_get_ohio_settings_page( $body['source_page_id'] );
    $target = safeshield_rest_get_ohio_settings_page( $body['target_page_id'] );
    if ( is_wp_error( $source ) ) {
        return $source;
    }
    if ( is_wp_error( $target ) ) {
        return $target;
    }
    if ( $source->ID === $target->ID ) {
        return new WP_Error(
            'same_ohio_page',
            'Source and target must be different pages.',
            array( 'status' => 400 )
        );
    }

    $source_settings = safeshield_ohio_page_settings_meta( $source->ID );
    $target_settings = safeshield_ohio_page_settings_meta( $target->ID );
    $source_values = array_filter(
        array_keys( $source_settings ),
        function ( $key ) {
            return 0 === strpos( $key, 'page_' );
        }
    );
    $dry_run = ! empty( $body['dry_run'] );
    if ( empty( $source_values ) && ! $dry_run && empty( $body['allow_empty_source'] ) ) {
        return new WP_Error(
            'empty_ohio_page_settings',
            'The source has no stored Ohio Page Settings fields. Preview it first, then set allow_empty_source to reset the target to inherited defaults.',
            array( 'status' => 409 )
        );
    }
    $response = array(
        'source_page_id'   => $source->ID,
        'source_title'     => get_the_title( $source ),
        'target_page_id'   => $target->ID,
        'target_title'     => get_the_title( $target ),
        'target_status'    => $target->post_status,
        'dry_run'          => $dry_run,
        'copied_keys'      => array_keys( $source_settings ),
        'removed_keys'     => array_values( array_diff( array_keys( $target_settings ), array_keys( $source_settings ) ) ),
        'source_meta_count'=> count( $source_settings ),
        'target_meta_count'=> count( $target_settings ),
    );
    if ( $dry_run ) {
        return rest_ensure_response( $response );
    }

    foreach ( array_keys( $target_settings ) as $key ) {
        delete_post_meta( $target->ID, $key );
    }
    foreach ( $source_settings as $key => $values ) {
        foreach ( $values as $value ) {
            add_post_meta( $target->ID, $key, wp_slash( $value ) );
        }
    }
    $saved = safeshield_ohio_page_settings_meta( $target->ID );
    if ( $saved !== $source_settings ) {
        foreach ( array_keys( $saved ) as $key ) {
            delete_post_meta( $target->ID, $key );
        }
        foreach ( $target_settings as $key => $values ) {
            foreach ( $values as $value ) {
                add_post_meta( $target->ID, $key, wp_slash( $value ) );
            }
        }
        $restored = safeshield_ohio_page_settings_meta( $target->ID ) === $target_settings;
        return new WP_Error(
            'ohio_page_settings_copy_failed',
            $restored
                ? 'The copied settings did not verify; the previous target settings were restored.'
                : 'The copied settings did not verify and the target restore needs inspection.',
            array( 'status' => 500, 'restored' => $restored )
        );
    }

    $response['success'] = true;
    $response['saved_meta_count'] = count( $saved );
    return rest_ensure_response( $response );
}

/** Register read, preview, and copy operations for Ohio Page Settings. */
function safeshield_register_ohio_page_settings_routes() {
    register_rest_route(
        'safeshield/v1',
        '/ohio-page-settings/(?P<id>\\d+)',
        array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'safeshield_rest_read_ohio_page_settings',
            'permission_callback' => 'safeshield_rest_ohio_page_read_permission',
        )
    );
    register_rest_route(
        'safeshield/v1',
        '/ohio-page-settings/copy',
        array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'safeshield_rest_copy_ohio_page_settings',
            'permission_callback' => 'safeshield_rest_ohio_page_copy_permission',
        )
    );
}
add_action( 'rest_api_init', 'safeshield_register_ohio_page_settings_routes' );

/** Exclude technical and credential-like post meta from Portfolio tools. */
function safeshield_portfolio_meta_is_allowed( $key, $post_id ) {
    $blocked_prefixes = array(
        '_elementor_',
        '_edit_',
        '_wp_',
        '_acf_',
        '_yoast_wpseo_',
    );
    foreach ( $blocked_prefixes as $prefix ) {
        if ( 0 === strpos( $key, $prefix ) ) {
            return false;
        }
    }

    $lower = strtolower( $key );
    foreach ( array( 'password', 'passwd', 'secret', 'token', 'api_key', 'private_key' ) as $fragment ) {
        if ( false !== strpos( $lower, $fragment ) ) {
            return false;
        }
    }

    // ACF stores an internal field-key reference in a companion underscore key.
    if ( 0 === strpos( $key, '_' ) && metadata_exists( 'post', $post_id, substr( $key, 1 ) ) ) {
        return false;
    }

    return true;
}

/** Resolve and validate one Ohio Portfolio post for the REST endpoints. */
function safeshield_rest_get_portfolio_post( $request ) {
    $post_id = absint( $request['id'] );
    $post = get_post( $post_id );
    if ( ! $post || 'ohio_portfolio' !== $post->post_type ) {
        return new WP_Error(
            'portfolio_not_found',
            'The requested Ohio Portfolio item was not found.',
            array( 'status' => 404 )
        );
    }
    return $post;
}

/** Require permission to edit the requested Portfolio item. */
function safeshield_rest_portfolio_permission( $request ) {
    return current_user_can( 'edit_post', absint( $request['id'] ) );
}

/** Return ACF definitions/values and non-technical Portfolio metadata. */
function safeshield_rest_read_portfolio_settings( $request ) {
    $post = safeshield_rest_get_portfolio_post( $request );
    if ( is_wp_error( $post ) ) {
        return $post;
    }

    $acf = array();
    if ( function_exists( 'get_field_objects' ) ) {
        $objects = get_field_objects( $post->ID, false, true );
        if ( is_array( $objects ) ) {
            foreach ( $objects as $field ) {
                $acf[ $field['name'] ] = array(
                    'key'      => $field['key'],
                    'label'    => $field['label'],
                    'name'     => $field['name'],
                    'type'     => $field['type'],
                    'required' => ! empty( $field['required'] ),
                    'value'    => $field['value'],
                    'choices'  => isset( $field['choices'] ) ? $field['choices'] : null,
                );
            }
        }
    }

    $meta = array();
    foreach ( get_post_meta( $post->ID ) as $key => $values ) {
        if ( ! safeshield_portfolio_meta_is_allowed( $key, $post->ID ) ) {
            continue;
        }
        $decoded = array_map( 'maybe_unserialize', $values );
        $meta[ $key ] = 1 === count( $decoded ) ? $decoded[0] : $decoded;
    }

    return rest_ensure_response(
        array(
            'id'     => $post->ID,
            'status' => $post->post_status,
            'title'  => get_the_title( $post ),
            'acf'    => $acf,
            'meta'   => $meta,
        )
    );
}

/** Update only recognized ACF fields and existing allowed Portfolio meta keys. */
function safeshield_rest_update_portfolio_settings( $request ) {
    $post = safeshield_rest_get_portfolio_post( $request );
    if ( is_wp_error( $post ) ) {
        return $post;
    }

    $body = $request->get_json_params();
    $acf_changes = isset( $body['acf'] ) && is_array( $body['acf'] ) ? $body['acf'] : array();
    $meta_changes = isset( $body['meta'] ) && is_array( $body['meta'] ) ? $body['meta'] : array();
    if ( empty( $acf_changes ) && empty( $meta_changes ) ) {
        return new WP_Error(
            'empty_portfolio_settings',
            'Provide at least one ACF or Portfolio meta setting to update.',
            array( 'status' => 400 )
        );
    }

    $acf_fields = array();
    if ( function_exists( 'get_field_objects' ) ) {
        $objects = get_field_objects( $post->ID, false, true );
        if ( is_array( $objects ) ) {
            foreach ( $objects as $field ) {
                $acf_fields[ $field['name'] ] = $field;
                $acf_fields[ $field['key'] ] = $field;
            }
        }
    }

    $changed_acf = array();
    foreach ( $acf_changes as $selector => $value ) {
        if ( ! isset( $acf_fields[ $selector ] ) || ! function_exists( 'update_field' ) ) {
            return new WP_Error(
                'unknown_acf_field',
                sprintf( 'Unknown ACF field: %s', sanitize_key( $selector ) ),
                array( 'status' => 400 )
            );
        }
        $field = $acf_fields[ $selector ];
        $before = get_field( $field['key'], $post->ID, false );
        update_field( $field['key'], $value, $post->ID );
        $changed_acf[ $field['name'] ] = array(
            'before' => $before,
            'after'  => get_field( $field['key'], $post->ID, false ),
        );
    }

    $existing_meta = get_post_meta( $post->ID );
    $changed_meta = array();
    foreach ( $meta_changes as $key => $value ) {
        if ( ! array_key_exists( $key, $existing_meta ) || ! safeshield_portfolio_meta_is_allowed( $key, $post->ID ) ) {
            return new WP_Error(
                'unknown_portfolio_meta',
                sprintf( 'Unknown or blocked Portfolio meta key: %s', sanitize_key( $key ) ),
                array( 'status' => 400 )
            );
        }
        $before = get_post_meta( $post->ID, $key, true );
        update_post_meta( $post->ID, $key, $value );
        $changed_meta[ $key ] = array(
            'before' => $before,
            'after'  => get_post_meta( $post->ID, $key, true ),
        );
    }

    return rest_ensure_response(
        array(
            'id'           => $post->ID,
            'updated_acf'  => $changed_acf,
            'updated_meta' => $changed_meta,
        )
    );
}

/** Register the guarded Ohio Portfolio settings endpoints. */
function safeshield_register_portfolio_settings_routes() {
    register_rest_route(
        'safeshield/v1',
        '/portfolio/(?P<id>\\d+)/settings',
        array(
            array(
                'methods'             => WP_REST_Server::READABLE,
                'callback'            => 'safeshield_rest_read_portfolio_settings',
                'permission_callback' => 'safeshield_rest_portfolio_permission',
            ),
            array(
                'methods'             => WP_REST_Server::CREATABLE,
                'callback'            => 'safeshield_rest_update_portfolio_settings',
                'permission_callback' => 'safeshield_rest_portfolio_permission',
            ),
        )
    );
}
add_action( 'rest_api_init', 'safeshield_register_portfolio_settings_routes' );

/** Resolve an editable image attachment and its local file. */
function safeshield_rest_get_image_attachment( $attachment_id ) {
    $attachment_id = absint( $attachment_id );
    $post = get_post( $attachment_id );
    $path = get_attached_file( $attachment_id );
    if ( ! $post || 'attachment' !== $post->post_type || 0 !== strpos( (string) $post->post_mime_type, 'image/' ) ) {
        return new WP_Error( 'image_not_found', 'The requested image attachment was not found.', array( 'status' => 404 ) );
    }
    if ( ! $path || ! is_file( $path ) ) {
        return new WP_Error( 'image_file_missing', 'The attachment file is missing on the server.', array( 'status' => 404 ) );
    }
    return array( $post, $path );
}

/** Return the image details needed to assess an optimization result. */
function safeshield_rest_image_summary( $attachment_id ) {
    $path = get_attached_file( $attachment_id );
    $metadata = wp_get_attachment_metadata( $attachment_id );
    $backups = get_post_meta( $attachment_id, '_safeshield_media_backups', true );
    return array(
        'id'               => absint( $attachment_id ),
        'filename'         => $path ? wp_basename( $path ) : '',
        'mime_type'        => get_post_mime_type( $attachment_id ),
        'width'            => isset( $metadata['width'] ) ? absint( $metadata['width'] ) : null,
        'height'           => isset( $metadata['height'] ) ? absint( $metadata['height'] ) : null,
        'filesize'         => $path && is_file( $path ) ? filesize( $path ) : null,
        'source_url'       => wp_get_attachment_url( $attachment_id ),
        'backup_available' => is_array( $backups ) && ! empty( $backups ),
    );
}

/** Require image editing permission for media maintenance routes. */
function safeshield_rest_image_permission( $request ) {
    return current_user_can( 'edit_post', absint( $request['id'] ) ) && current_user_can( 'upload_files' );
}

/** Inspect one attachment without modifying it. */
function safeshield_rest_analyze_image( $request ) {
    $resolved = safeshield_rest_get_image_attachment( $request['id'] );
    if ( is_wp_error( $resolved ) ) {
        return $resolved;
    }
    $summary = safeshield_rest_image_summary( $request['id'] );
    $long_edge = max( absint( $summary['width'] ), absint( $summary['height'] ) );
    $summary['webp_supported'] = wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) );
    $summary['recommended'] = $long_edge > 1920 || absint( $summary['filesize'] ) > 800 * 1024;
    $summary['reason'] = $summary['recommended']
        ? 'The image exceeds 1920 pixels or 800 KB.'
        : 'The image is within the default optimization thresholds.';
    return rest_ensure_response( $summary );
}

/** Delete generated sub-size files before rebuilding attachment metadata. */
function safeshield_rest_delete_image_sizes( $attachment_id, $original_path ) {
    $metadata = wp_get_attachment_metadata( $attachment_id );
    if ( empty( $metadata['sizes'] ) || ! is_array( $metadata['sizes'] ) ) {
        return;
    }
    foreach ( $metadata['sizes'] as $size ) {
        if ( empty( $size['file'] ) ) {
            continue;
        }
        $size_path = path_join( dirname( $original_path ), wp_basename( $size['file'] ) );
        if ( is_file( $size_path ) ) {
            wp_delete_file( $size_path );
        }
    }
}

/** Keep a protected copy of an original image before in-place replacement. */
function safeshield_rest_backup_image( $attachment_id, $source_path ) {
    $uploads = wp_upload_dir();
    $backup_dir = trailingslashit( $uploads['basedir'] ) . '.safeshield-mcp-backups';
    if ( ! wp_mkdir_p( $backup_dir ) ) {
        return new WP_Error( 'backup_directory_failed', 'Could not create the protected media backup directory.', array( 'status' => 500 ) );
    }
    if ( ! is_file( $backup_dir . '/index.php' ) ) {
        file_put_contents( $backup_dir . '/index.php', "<?php\n// Silence is golden.\n" );
    }
    if ( ! is_file( $backup_dir . '/.htaccess' ) ) {
        file_put_contents( $backup_dir . '/.htaccess', "Require all denied\nDeny from all\n" );
    }
    $backup_name = absint( $attachment_id ) . '-' . gmdate( 'Ymd-His' ) . '-' . wp_basename( $source_path );
    $backup_path = path_join( $backup_dir, $backup_name );
    if ( ! copy( $source_path, $backup_path ) ) {
        return new WP_Error( 'image_backup_failed', 'Could not create the image backup.', array( 'status' => 500 ) );
    }
    $backups = get_post_meta( $attachment_id, '_safeshield_media_backups', true );
    $backups = is_array( $backups ) ? $backups : array();
    $backups[] = array(
        'path'       => $backup_path,
        'filename'   => $backup_name,
        'created_at' => gmdate( 'c' ),
    );
    $backups = array_slice( $backups, -5 );
    update_post_meta( $attachment_id, '_safeshield_media_backups', $backups );
    return end( $backups );
}

/** Resize/compress in place, or create an optimized WebP copy while preserving the source. */
function safeshield_rest_optimize_image( $request ) {
    $resolved = safeshield_rest_get_image_attachment( $request['id'] );
    if ( is_wp_error( $resolved ) ) {
        return $resolved;
    }
    list( $post, $source_path ) = $resolved;
    $body = $request->get_json_params();
    $mode = isset( $body['mode'] ) ? sanitize_key( $body['mode'] ) : 'replace_original';
    $max_dimension = isset( $body['max_dimension'] ) ? absint( $body['max_dimension'] ) : 1920;
    $quality = isset( $body['quality'] ) ? absint( $body['quality'] ) : 82;
    if ( ! in_array( $mode, array( 'replace_original', 'create_webp_copy' ), true ) ) {
        return new WP_Error( 'invalid_optimization_mode', 'Mode must be replace_original or create_webp_copy.', array( 'status' => 400 ) );
    }
    if ( $max_dimension < 320 || $max_dimension > 4096 || $quality < 40 || $quality > 95 ) {
        return new WP_Error( 'invalid_optimization_settings', 'max_dimension must be 320-4096 and quality must be 40-95.', array( 'status' => 400 ) );
    }

    require_once ABSPATH . 'wp-admin/includes/image.php';
    $editor = wp_get_image_editor( $source_path );
    if ( is_wp_error( $editor ) ) {
        return $editor;
    }
    $size = $editor->get_size();
    if ( max( absint( $size['width'] ), absint( $size['height'] ) ) > $max_dimension ) {
        $resized = $editor->resize( $max_dimension, $max_dimension, false );
        if ( is_wp_error( $resized ) ) {
            return $resized;
        }
    }
    $editor->set_quality( $quality );
    $before = safeshield_rest_image_summary( $post->ID );

    if ( 'create_webp_copy' === $mode ) {
        if ( ! wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
            return new WP_Error( 'webp_not_supported', 'This WordPress server cannot create WebP images.', array( 'status' => 501 ) );
        }
        $target_name = wp_unique_filename( dirname( $source_path ), pathinfo( $source_path, PATHINFO_FILENAME ) . '-optimized.webp' );
        $target_path = path_join( dirname( $source_path ), $target_name );
        $saved = $editor->save( $target_path, 'image/webp' );
        if ( is_wp_error( $saved ) ) {
            return $saved;
        }
        $new_id = wp_insert_attachment(
            array(
                'post_mime_type' => 'image/webp',
                'post_title'     => $post->post_title,
                'post_excerpt'   => $post->post_excerpt,
                'post_content'   => $post->post_content,
                'post_status'    => 'inherit',
                'post_parent'    => $post->post_parent,
            ),
            $saved['path'],
            $post->post_parent,
            true
        );
        if ( is_wp_error( $new_id ) ) {
            wp_delete_file( $saved['path'] );
            return $new_id;
        }
        update_post_meta( $new_id, '_wp_attachment_image_alt', get_post_meta( $post->ID, '_wp_attachment_image_alt', true ) );
        wp_update_attachment_metadata( $new_id, wp_generate_attachment_metadata( $new_id, $saved['path'] ) );
        return rest_ensure_response(
            array(
                'success'      => true,
                'mode'         => $mode,
                'original'     => $before,
                'optimized'    => safeshield_rest_image_summary( $new_id ),
                'bytes_saved'  => max( 0, absint( $before['filesize'] ) - filesize( $saved['path'] ) ),
                'original_kept'=> true,
            )
        );
    }

    $extension = strtolower( pathinfo( $source_path, PATHINFO_EXTENSION ) );
    $temporary = path_join( dirname( $source_path ), '.safeshield-opt-' . wp_generate_password( 10, false, false ) . '.' . $extension );
    $saved = $editor->save( $temporary, $post->post_mime_type );
    if ( is_wp_error( $saved ) ) {
        return $saved;
    }
    $backup = safeshield_rest_backup_image( $post->ID, $source_path );
    if ( is_wp_error( $backup ) ) {
        wp_delete_file( $saved['path'] );
        return $backup;
    }
    safeshield_rest_delete_image_sizes( $post->ID, $source_path );
    if ( ! copy( $saved['path'], $source_path ) ) {
        wp_delete_file( $saved['path'] );
        return new WP_Error( 'image_replace_failed', 'Could not replace the attachment image.', array( 'status' => 500 ) );
    }
    wp_delete_file( $saved['path'] );
    wp_update_attachment_metadata( $post->ID, wp_generate_attachment_metadata( $post->ID, $source_path ) );
    $after = safeshield_rest_image_summary( $post->ID );
    return rest_ensure_response(
        array(
            'success'      => true,
            'mode'         => $mode,
            'before'       => $before,
            'after'        => $after,
            'bytes_saved'  => max( 0, absint( $before['filesize'] ) - absint( $after['filesize'] ) ),
            'backup'       => array( 'filename' => $backup['filename'], 'created_at' => $backup['created_at'] ),
        )
    );
}

/** Restore the most recent original-file backup for an optimized attachment. */
function safeshield_rest_restore_image( $request ) {
    $resolved = safeshield_rest_get_image_attachment( $request['id'] );
    if ( is_wp_error( $resolved ) ) {
        return $resolved;
    }
    list( $post, $source_path ) = $resolved;
    $backups = get_post_meta( $post->ID, '_safeshield_media_backups', true );
    if ( ! is_array( $backups ) || empty( $backups ) ) {
        return new WP_Error( 'image_backup_not_found', 'No image backup is available for this attachment.', array( 'status' => 404 ) );
    }
    $backup = end( $backups );
    if ( empty( $backup['path'] ) || ! is_file( $backup['path'] ) ) {
        return new WP_Error( 'image_backup_file_missing', 'The most recent image backup file is missing.', array( 'status' => 404 ) );
    }
    require_once ABSPATH . 'wp-admin/includes/image.php';
    safeshield_rest_delete_image_sizes( $post->ID, $source_path );
    if ( ! copy( $backup['path'], $source_path ) ) {
        return new WP_Error( 'image_restore_failed', 'Could not restore the image backup.', array( 'status' => 500 ) );
    }
    array_pop( $backups );
    update_post_meta( $post->ID, '_safeshield_media_backups', $backups );
    wp_update_attachment_metadata( $post->ID, wp_generate_attachment_metadata( $post->ID, $source_path ) );
    return rest_ensure_response(
        array(
            'success'  => true,
            'restored' => safeshield_rest_image_summary( $post->ID ),
            'backup'   => array( 'filename' => $backup['filename'], 'created_at' => $backup['created_at'] ),
        )
    );
}

/** Register guarded image analysis, optimization, and restore routes. */
function safeshield_register_media_optimization_routes() {
    register_rest_route(
        'safeshield/v1',
        '/media/(?P<id>\\d+)/analysis',
        array(
            'methods'             => WP_REST_Server::READABLE,
            'callback'            => 'safeshield_rest_analyze_image',
            'permission_callback' => 'safeshield_rest_image_permission',
        )
    );
    register_rest_route(
        'safeshield/v1',
        '/media/(?P<id>\\d+)/optimize',
        array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'safeshield_rest_optimize_image',
            'permission_callback' => 'safeshield_rest_image_permission',
        )
    );
    register_rest_route(
        'safeshield/v1',
        '/media/(?P<id>\\d+)/restore',
        array(
            'methods'             => WP_REST_Server::CREATABLE,
            'callback'            => 'safeshield_rest_restore_image',
            'permission_callback' => 'safeshield_rest_image_permission',
        )
    );
}
add_action( 'rest_api_init', 'safeshield_register_media_optimization_routes' );

require_once __DIR__ . "/aioseo.php";

require_once __DIR__ . "/redirects.php";

require_once __DIR__ . "/wpml.php";

require_once __DIR__ . "/global-content.php";

require_once __DIR__ . "/wpbakery.php";

require_once __DIR__ . "/complianz.php";

require_once __DIR__ . "/language-ui.php";

require_once __DIR__ . "/halstein.php";

require_once __DIR__ . "/woocommerce-elementor.php";

require_once __DIR__ . "/ohio-page-update.php";

require_once __DIR__ . "/slide-background.php";

require_once __DIR__ . "/rey-global-sections.php";

require_once __DIR__ . "/migration.php";

require_once __DIR__ . "/local-business.php";

require_once __DIR__ . "/frontend.php";

require_once __DIR__ . "/services.php";

require_once __DIR__ . "/yoast-extras.php";

require_once __DIR__ . "/holding-page.php";

require_once __DIR__ . "/organization.php";

require_once __DIR__ . "/image-alts.php";
require_once __DIR__ . "/assets.php";
require_once __DIR__ . "/product-schema.php";
require_once __DIR__ . "/readabler.php";
require_once __DIR__ . "/diagnostics.php";
require_once __DIR__ . "/pys-session.php";
require_once __DIR__ . "/security-scan.php";
require_once __DIR__ . "/option-cleanup.php";
require_once __DIR__ . "/updater.php";
require_once __DIR__ . "/user-privacy.php";
require_once __DIR__ . "/aioseo-visibility.php";
require_once __DIR__ . "/plugin-updates.php";
require_once __DIR__ . "/branding.php";
require_once __DIR__ . "/yith-cookies.php";
require_once __DIR__ . "/cart-tax-note.php";
require_once __DIR__ . "/page-headings.php";
require_once __DIR__ . "/aioseo-terms.php";
