<?php
/**
 * Local business data added to the Yoast SEO Organization schema.
 *
 * The data lives in the safeshield_local_business option and is edited through
 * GET/POST safeshield/v1/local-business (manage_options). With no data stored the
 * Yoast output is left untouched.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_LB_OPTION = 'safeshield_local_business';
const SAFESHIELD_LB_TYPES  = array(
    'Organization', 'LocalBusiness', 'HomeAndConstructionBusiness', 'GeneralContractor', 'ProfessionalService',
    'Store', 'Restaurant', 'LodgingBusiness', 'AutomotiveBusiness', 'HealthAndBeautyBusiness',
    'LegalService', 'AccountingService', 'FinancialService', 'RealEstateAgent', 'TravelAgency',
);

function safeshield_lb_error( $message, $status = 400 ) {
    return new WP_Error( 'safeshield_local_business', $message, array( 'status' => $status ) );
}

/** Validate and normalize a submitted record; returns an array or WP_Error. */
function safeshield_lb_clean( $in ) {
    if ( ! is_array( $in ) ) {
        return safeshield_lb_error( 'Send a JSON object.' );
    }
    $allowed = array( 'type', 'name', 'telephone', 'email', 'street', 'locality', 'region', 'postal_code', 'country', 'area_served', 'same_as', 'opening_hours', 'latitude', 'longitude', 'price_range' );
    $unknown = array_diff( array_keys( $in ), $allowed );
    if ( $unknown ) {
        return safeshield_lb_error( 'Unknown fields: ' . implode( ', ', $unknown ) );
    }
    $type = isset( $in['type'] ) ? (string) $in['type'] : '';
    if ( ! in_array( $type, SAFESHIELD_LB_TYPES, true ) ) {
        return safeshield_lb_error( 'type must be one of: ' . implode( ', ', SAFESHIELD_LB_TYPES ) );
    }
    $out = array( 'type' => $type );
    foreach ( array( 'name', 'telephone', 'street', 'locality', 'region', 'postal_code', 'country', 'price_range' ) as $key ) {
        if ( isset( $in[ $key ] ) && '' !== trim( (string) $in[ $key ] ) ) {
            $out[ $key ] = sanitize_text_field( (string) $in[ $key ] );
        }
    }
    if ( isset( $in['email'] ) && '' !== $in['email'] ) {
        if ( ! is_email( $in['email'] ) ) {
            return safeshield_lb_error( 'Invalid email.' );
        }
        $out['email'] = sanitize_email( $in['email'] );
    }
    foreach ( array( 'area_served', 'opening_hours' ) as $key ) {
        if ( isset( $in[ $key ] ) ) {
            if ( ! is_array( $in[ $key ] ) ) {
                return safeshield_lb_error( $key . ' must be a list of strings.' );
            }
            $out[ $key ] = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $in[ $key ] ) ) ) );
        }
    }
    if ( isset( $in['same_as'] ) ) {
        if ( ! is_array( $in['same_as'] ) ) {
            return safeshield_lb_error( 'same_as must be a list of URLs.' );
        }
        $urls = array();
        foreach ( $in['same_as'] as $url ) {
            $clean = esc_url_raw( (string) $url, array( 'https', 'http' ) );
            if ( ! $clean ) {
                return safeshield_lb_error( 'Invalid URL in same_as: ' . $url );
            }
            $urls[] = $clean;
        }
        $out['same_as'] = $urls;
    }
    foreach ( array( 'latitude' => 90, 'longitude' => 180 ) as $key => $limit ) {
        if ( isset( $in[ $key ] ) && '' !== $in[ $key ] ) {
            if ( ! is_numeric( $in[ $key ] ) || abs( (float) $in[ $key ] ) > $limit ) {
                return safeshield_lb_error( 'Invalid ' . $key . '.' );
            }
            $out[ $key ] = (float) $in[ $key ];
        }
    }
    return $out;
}

/** Merge the stored data into Yoast's Organization node. */
function safeshield_lb_schema( $data ) {
    $lb = get_option( SAFESHIELD_LB_OPTION );
    if ( ! is_array( $lb ) || empty( $lb['type'] ) || ! is_array( $data ) ) {
        return $data;
    }
    $types = isset( $data['@type'] ) ? (array) $data['@type'] : array( 'Organization' );
    if ( ! in_array( $lb['type'], $types, true ) ) {
        $types[] = $lb['type'];
    }
    $data['@type'] = $types;
    if ( ! empty( $lb['name'] ) ) {
        $data['name'] = $lb['name'];
    }
    foreach ( array( 'telephone' => 'telephone', 'email' => 'email', 'price_range' => 'priceRange' ) as $key => $prop ) {
        if ( ! empty( $lb[ $key ] ) ) {
            $data[ $prop ] = $lb[ $key ];
        }
    }
    $address = array_filter( array(
        'streetAddress'   => isset( $lb['street'] ) ? $lb['street'] : '',
        'addressLocality' => isset( $lb['locality'] ) ? $lb['locality'] : '',
        'addressRegion'   => isset( $lb['region'] ) ? $lb['region'] : '',
        'postalCode'      => isset( $lb['postal_code'] ) ? $lb['postal_code'] : '',
        'addressCountry'  => isset( $lb['country'] ) ? $lb['country'] : '',
    ) );
    if ( $address ) {
        $data['address'] = array( '@type' => 'PostalAddress' ) + $address;
    }
    if ( isset( $lb['latitude'], $lb['longitude'] ) ) {
        $data['geo'] = array( '@type' => 'GeoCoordinates', 'latitude' => $lb['latitude'], 'longitude' => $lb['longitude'] );
    }
    if ( ! empty( $lb['area_served'] ) ) {
        $data['areaServed'] = array();
        foreach ( $lb['area_served'] as $place ) {
            $data['areaServed'][] = array( '@type' => 'Place', 'name' => $place );
        }
    }
    if ( ! empty( $lb['opening_hours'] ) ) {
        $data['openingHours'] = $lb['opening_hours'];
    }
    if ( ! empty( $lb['same_as'] ) ) {
        $existing = isset( $data['sameAs'] ) ? (array) $data['sameAs'] : array();
        $data['sameAs'] = array_values( array_unique( array_merge( $existing, $lb['same_as'] ) ) );
    }
    return $data;
}
add_filter( 'wpseo_schema_organization', 'safeshield_lb_schema', 20 );

function safeshield_lb_route( $request ) {
    if ( 'GET' === $request->get_method() ) {
        $value = get_option( SAFESHIELD_LB_OPTION );
        return rest_ensure_response( array( 'data' => is_array( $value ) ? $value : null, 'yoast_active' => defined( 'WPSEO_VERSION' ) ) );
    }
    $body = $request->get_json_params();
    if ( isset( $body['clear'] ) && true === $body['clear'] ) {
        delete_option( SAFESHIELD_LB_OPTION );
        return rest_ensure_response( array( 'data' => null, 'cleared' => true ) );
    }
    $clean = safeshield_lb_clean( isset( $body['data'] ) ? $body['data'] : null );
    if ( is_wp_error( $clean ) ) {
        return $clean;
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( array( 'data' => $clean, 'dry_run' => true ) );
    }
    update_option( SAFESHIELD_LB_OPTION, $clean, false );
    if ( get_option( SAFESHIELD_LB_OPTION ) !== $clean ) {
        return safeshield_lb_error( 'Saved value could not be verified.', 500 );
    }
    return rest_ensure_response( array( 'data' => $clean, 'saved' => true, 'yoast_active' => defined( 'WPSEO_VERSION' ) ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/local-business', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_lb_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );
