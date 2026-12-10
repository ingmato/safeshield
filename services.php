<?php
/**
 * Service schema for selected pages, added to the Yoast SEO graph.
 *
 * The map content id => {name, service_type, description} lives in the safeshield_services
 * option and is edited through GET/POST safeshield/v1/services (manage_options). Since 2.6.0
 * any public post type is accepted (pages, portfolio items...), not only pages.
 * The provider is Yoast's Organization node; areaServed comes from the local business data.
 *
 * The same route keeps a list of contact pages (safeshield_contact_pages option): their Yoast
 * WebPage node also gets the ContactPage type.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_SERVICES_OPTION = 'safeshield_services';
const SAFESHIELD_CONTACT_PAGES_OPTION = 'safeshield_contact_pages';

/** True for published-or-draft content of a public post type other than attachments. */
function safeshield_services_valid_id( $id ) {
    $type = $id > 0 ? get_post_type( $id ) : false;
    if ( ! $type || 'attachment' === $type ) {
        return false;
    }
    $object = get_post_type_object( $type );
    return $object && $object->public;
}

function safeshield_services_clean( $in ) {
    if ( ! is_array( $in ) ) {
        return new WP_Error( 'safeshield_services', 'services must be an object keyed by content id.', array( 'status' => 400 ) );
    }
    $out = array();
    foreach ( $in as $id => $service ) {
        $id = (int) $id;
        if ( ! safeshield_services_valid_id( $id ) ) {
            return new WP_Error( 'safeshield_services', 'Not public content: ' . $id, array( 'status' => 400 ) );
        }
        if ( ! is_array( $service ) || empty( $service['name'] ) ) {
            return new WP_Error( 'safeshield_services', 'Each service needs a name (page ' . $id . ').', array( 'status' => 400 ) );
        }
        $unknown = array_diff( array_keys( $service ), array( 'name', 'service_type', 'description' ) );
        if ( $unknown ) {
            return new WP_Error( 'safeshield_services', 'Unknown fields: ' . implode( ', ', $unknown ), array( 'status' => 400 ) );
        }
        $clean = array( 'name' => sanitize_text_field( (string) $service['name'] ) );
        foreach ( array( 'service_type', 'description' ) as $key ) {
            if ( isset( $service[ $key ] ) && '' !== trim( (string) $service[ $key ] ) ) {
                $clean[ $key ] = sanitize_text_field( (string) $service[ $key ] );
            }
        }
        $out[ $id ] = $clean;
    }
    return $out;
}

function safeshield_services_graph( $graph, $context = null ) {
    if ( ! is_array( $graph ) || ! is_singular() ) {
        return $graph;
    }
    $services = get_option( SAFESHIELD_SERVICES_OPTION );
    $id       = get_queried_object_id();
    if ( ! is_array( $services ) || empty( $services[ $id ] ) ) {
        return $graph;
    }
    $service = $services[ $id ];
    $url     = get_permalink( $id );
    $node    = array(
        '@type'            => 'Service',
        '@id'              => $url . '#service',
        'name'             => $service['name'],
        'url'              => $url,
        'provider'         => array( '@id' => trailingslashit( home_url() ) . '#organization' ),
        'mainEntityOfPage' => array( '@id' => $url ),
    );
    if ( ! empty( $service['service_type'] ) ) {
        $node['serviceType'] = $service['service_type'];
    }
    if ( ! empty( $service['description'] ) ) {
        $node['description'] = $service['description'];
    }
    $lb = get_option( 'safeshield_local_business' );
    if ( is_array( $lb ) && ! empty( $lb['area_served'] ) ) {
        $node['areaServed'] = array();
        foreach ( $lb['area_served'] as $place ) {
            $node['areaServed'][] = array( '@type' => 'Place', 'name' => $place );
        }
    }
    $graph[] = $node;
    return $graph;
}
add_filter( 'wpseo_schema_graph', 'safeshield_services_graph', 20, 2 );

function safeshield_contact_pages_clean( $in ) {
    if ( ! is_array( $in ) ) {
        return new WP_Error( 'safeshield_services', 'contact_pages must be a list of content ids.', array( 'status' => 400 ) );
    }
    $out = array();
    foreach ( $in as $id ) {
        $id = (int) $id;
        if ( ! safeshield_services_valid_id( $id ) ) {
            return new WP_Error( 'safeshield_services', 'Not public content: ' . $id, array( 'status' => 400 ) );
        }
        $out[] = $id;
    }
    return array_values( array_unique( $out ) );
}

/** Add ContactPage to the WebPage node of the listed pages. */
function safeshield_contact_pages_graph( $graph, $context = null ) {
    if ( ! is_array( $graph ) || ! is_singular() ) {
        return $graph;
    }
    $pages = get_option( SAFESHIELD_CONTACT_PAGES_OPTION );
    if ( ! is_array( $pages ) || ! in_array( get_queried_object_id(), $pages, true ) ) {
        return $graph;
    }
    foreach ( $graph as $i => $node ) {
        if ( ! is_array( $node ) || empty( $node['@type'] ) ) {
            continue;
        }
        $types = (array) $node['@type'];
        if ( in_array( 'WebPage', $types, true ) ) {
            if ( ! in_array( 'ContactPage', $types, true ) ) {
                $types[] = 'ContactPage';
            }
            $graph[ $i ]['@type'] = $types;
            break;
        }
    }
    return $graph;
}
add_filter( 'wpseo_schema_graph', 'safeshield_contact_pages_graph', 20, 2 );

function safeshield_services_route( $request ) {
    if ( 'GET' === $request->get_method() ) {
        $value    = get_option( SAFESHIELD_SERVICES_OPTION );
        $contacts = get_option( SAFESHIELD_CONTACT_PAGES_OPTION );
        return rest_ensure_response( array(
            'services'      => is_array( $value ) ? (object) $value : new stdClass(),
            'contact_pages' => is_array( $contacts ) ? $contacts : array(),
        ) );
    }
    $body = $request->get_json_params();
    $body = is_array( $body ) ? $body : array();
    if ( ! array_key_exists( 'services', $body ) && ! array_key_exists( 'contact_pages', $body ) ) {
        return new WP_Error( 'safeshield_services', 'Send services and/or contact_pages.', array( 'status' => 400 ) );
    }
    $result = array();
    if ( array_key_exists( 'services', $body ) ) {
        $clean = safeshield_services_clean( $body['services'] );
        if ( is_wp_error( $clean ) ) {
            return $clean;
        }
        $result['services'] = $clean;
    }
    if ( array_key_exists( 'contact_pages', $body ) ) {
        $contacts = safeshield_contact_pages_clean( $body['contact_pages'] );
        if ( is_wp_error( $contacts ) ) {
            return $contacts;
        }
        $result['contact_pages'] = $contacts;
    }
    $out = array();
    if ( isset( $result['services'] ) ) {
        $out['services'] = (object) $result['services'];
    }
    if ( isset( $result['contact_pages'] ) ) {
        $out['contact_pages'] = $result['contact_pages'];
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( $out + array( 'dry_run' => true ) );
    }
    foreach ( array( 'services' => SAFESHIELD_SERVICES_OPTION, 'contact_pages' => SAFESHIELD_CONTACT_PAGES_OPTION ) as $key => $option ) {
        if ( ! isset( $result[ $key ] ) ) {
            continue;
        }
        if ( $result[ $key ] ) {
            update_option( $option, $result[ $key ], false );
        } else {
            delete_option( $option );
        }
    }
    return rest_ensure_response( $out + array( 'saved' => true ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/services', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_services_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );
