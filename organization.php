<?php
/**
 * Company details added to the Yoast SEO Organization schema.
 *
 * The data lives in the safeshield_organization option and is edited through
 * GET/POST safeshield/v1/organization (manage_options): legal name, alternate name,
 * description (one text or one per WPML language), VAT and tax ids, founding date and
 * contact points. Address, phone and email stay in the local-business module.
 *
 * With unify_language_ids (default on) every language-prefixed Organization and logo
 * @id in the graph (https://example.com/en/#organization) is rewritten to the one of
 * the main home URL, so WPML languages describe a single entity. With no data stored
 * the Yoast output is left untouched.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_ORG_OPTION = 'safeshield_organization';

function safeshield_org_error( $message, $status = 400 ) {
    return new WP_Error( 'safeshield_organization', $message, array( 'status' => $status ) );
}

/** Validate a list of contact points; returns an array or WP_Error. */
function safeshield_org_clean_contacts( $list ) {
    if ( ! is_array( $list ) ) {
        return safeshield_org_error( 'contact_points must be a list of objects.' );
    }
    $out = array();
    foreach ( $list as $i => $point ) {
        if ( ! is_array( $point ) ) {
            return safeshield_org_error( 'contact_points[' . $i . '] must be an object.' );
        }
        $unknown = array_diff( array_keys( $point ), array( 'contact_type', 'telephone', 'email', 'url', 'area_served', 'available_language' ) );
        if ( $unknown ) {
            return safeshield_org_error( 'Unknown fields in contact_points[' . $i . ']: ' . implode( ', ', $unknown ) );
        }
        $type = isset( $point['contact_type'] ) ? sanitize_text_field( (string) $point['contact_type'] ) : '';
        if ( '' === $type ) {
            return safeshield_org_error( 'contact_points[' . $i . '] needs contact_type (e.g. "sales", "customer service").' );
        }
        $clean = array( 'contact_type' => $type );
        if ( isset( $point['telephone'] ) && '' !== trim( (string) $point['telephone'] ) ) {
            $clean['telephone'] = sanitize_text_field( (string) $point['telephone'] );
        }
        if ( isset( $point['email'] ) && '' !== $point['email'] ) {
            if ( ! is_email( $point['email'] ) ) {
                return safeshield_org_error( 'Invalid email in contact_points[' . $i . '].' );
            }
            $clean['email'] = sanitize_email( $point['email'] );
        }
        if ( isset( $point['url'] ) && '' !== $point['url'] ) {
            $url = esc_url_raw( (string) $point['url'], array( 'https', 'http' ) );
            if ( ! $url ) {
                return safeshield_org_error( 'Invalid url in contact_points[' . $i . '].' );
            }
            $clean['url'] = $url;
        }
        if ( empty( $clean['telephone'] ) && empty( $clean['email'] ) && empty( $clean['url'] ) ) {
            return safeshield_org_error( 'contact_points[' . $i . '] needs a telephone, email or url.' );
        }
        foreach ( array( 'area_served', 'available_language' ) as $key ) {
            if ( isset( $point[ $key ] ) ) {
                if ( ! is_array( $point[ $key ] ) ) {
                    return safeshield_org_error( 'contact_points[' . $i . '].' . $key . ' must be a list of strings.' );
                }
                $clean[ $key ] = array_values( array_filter( array_map( 'sanitize_text_field', array_map( 'strval', $point[ $key ] ) ) ) );
            }
        }
        $out[] = $clean;
    }
    return $out;
}

/** Validate and normalize a submitted record; returns an array or WP_Error. */
function safeshield_org_clean( $in ) {
    if ( ! is_array( $in ) ) {
        return safeshield_org_error( 'Send a JSON object.' );
    }
    $allowed = array( 'legal_name', 'alternate_name', 'description', 'vat_id', 'tax_id', 'founding_date', 'contact_points', 'unify_language_ids' );
    $unknown = array_diff( array_keys( $in ), $allowed );
    if ( $unknown ) {
        return safeshield_org_error( 'Unknown fields: ' . implode( ', ', $unknown ) );
    }
    $out = array();
    foreach ( array( 'legal_name', 'alternate_name', 'vat_id', 'tax_id' ) as $key ) {
        if ( isset( $in[ $key ] ) && '' !== trim( (string) $in[ $key ] ) ) {
            $out[ $key ] = sanitize_text_field( (string) $in[ $key ] );
        }
    }
    if ( isset( $in['description'] ) && '' !== $in['description'] ) {
        if ( is_array( $in['description'] ) ) {
            $texts = array();
            foreach ( $in['description'] as $lang => $text ) {
                $lang = strtolower( sanitize_key( (string) $lang ) );
                $text = sanitize_textarea_field( (string) $text );
                if ( '' === $lang || '' === $text ) {
                    return safeshield_org_error( 'description must map language codes to non-empty texts.' );
                }
                $texts[ $lang ] = $text;
            }
            if ( $texts ) {
                $out['description'] = $texts;
            }
        } else {
            $out['description'] = sanitize_textarea_field( (string) $in['description'] );
        }
    }
    if ( isset( $in['founding_date'] ) && '' !== $in['founding_date'] ) {
        $date = (string) $in['founding_date'];
        if ( ! preg_match( '/^\d{4}(-\d{2}(-\d{2})?)?$/', $date ) ) {
            return safeshield_org_error( 'founding_date must be YYYY, YYYY-MM or YYYY-MM-DD.' );
        }
        $out['founding_date'] = $date;
    }
    if ( isset( $in['contact_points'] ) ) {
        $contacts = safeshield_org_clean_contacts( $in['contact_points'] );
        if ( is_wp_error( $contacts ) ) {
            return $contacts;
        }
        if ( $contacts ) {
            $out['contact_points'] = $contacts;
        }
    }
    $out['unify_language_ids'] = isset( $in['unify_language_ids'] ) ? (bool) $in['unify_language_ids'] : true;
    return $out;
}

/** Current WPML language code, or '' without WPML. */
function safeshield_org_language() {
    $lang = apply_filters( 'wpml_current_language', null );
    return is_string( $lang ) ? strtolower( $lang ) : '';
}

/** The home URL of the main language, without any WPML language directory. */
function safeshield_org_main_home() {
    return trailingslashit( (string) get_option( 'home' ) );
}

/** Merge the stored data into Yoast's Organization node. */
function safeshield_org_schema( $data ) {
    $org = get_option( SAFESHIELD_ORG_OPTION );
    if ( ! is_array( $org ) || ! $org || ! is_array( $data ) ) {
        return $data;
    }
    foreach ( array( 'legal_name' => 'legalName', 'alternate_name' => 'alternateName', 'vat_id' => 'vatID', 'tax_id' => 'taxID', 'founding_date' => 'foundingDate' ) as $key => $prop ) {
        if ( ! empty( $org[ $key ] ) ) {
            $data[ $prop ] = $org[ $key ];
        }
    }
    if ( ! empty( $org['description'] ) ) {
        if ( is_array( $org['description'] ) ) {
            $lang = safeshield_org_language();
            $default = strtolower( (string) apply_filters( 'wpml_default_language', '' ) );
            if ( $lang && isset( $org['description'][ $lang ] ) ) {
                $data['description'] = $org['description'][ $lang ];
            } elseif ( $default && isset( $org['description'][ $default ] ) ) {
                $data['description'] = $org['description'][ $default ];
            } else {
                $data['description'] = reset( $org['description'] );
            }
        } else {
            $data['description'] = $org['description'];
        }
    }
    if ( ! empty( $org['contact_points'] ) ) {
        $data['contactPoint'] = array();
        foreach ( $org['contact_points'] as $point ) {
            $node = array( '@type' => 'ContactPoint', 'contactType' => $point['contact_type'] );
            foreach ( array( 'telephone' => 'telephone', 'email' => 'email', 'url' => 'url', 'area_served' => 'areaServed', 'available_language' => 'availableLanguage' ) as $key => $prop ) {
                if ( ! empty( $point[ $key ] ) ) {
                    $node[ $prop ] = $point[ $key ];
                }
            }
            $data['contactPoint'][] = $node;
        }
    }
    if ( ! empty( $org['unify_language_ids'] ) ) {
        $data['url'] = safeshield_org_main_home();
    }
    return $data;
}
add_filter( 'wpseo_schema_organization', 'safeshield_org_schema', 25 );

/** Replace exact string values anywhere in a nested array. */
function safeshield_org_replace_values( $value, $map ) {
    if ( is_array( $value ) ) {
        foreach ( $value as $key => $item ) {
            $value[ $key ] = safeshield_org_replace_values( $item, $map );
        }
        return $value;
    }
    return ( is_string( $value ) && isset( $map[ $value ] ) ) ? $map[ $value ] : $value;
}

/** Point every language-prefixed Organization and logo @id at the main-language one. */
function safeshield_org_graph( $graph ) {
    $org = get_option( SAFESHIELD_ORG_OPTION );
    if ( ! is_array( $org ) || empty( $org['unify_language_ids'] ) || ! is_array( $graph ) ) {
        return $graph;
    }
    $main = safeshield_org_main_home();
    $here = trailingslashit( home_url() );
    if ( $here === $main ) {
        return $graph;
    }
    $map = array();
    foreach ( array( '#organization', '#/schema/logo/image/' ) as $fragment ) {
        $map[ $here . $fragment ] = $main . $fragment;
    }
    return safeshield_org_replace_values( $graph, $map );
}
add_filter( 'wpseo_schema_graph', 'safeshield_org_graph', 99 );

function safeshield_org_route( $request ) {
    if ( 'GET' === $request->get_method() ) {
        $value = get_option( SAFESHIELD_ORG_OPTION );
        return rest_ensure_response( array(
            'data'            => is_array( $value ) ? $value : null,
            'organization_id' => safeshield_org_main_home() . '#organization',
            'yoast_active'    => defined( 'WPSEO_VERSION' ),
        ) );
    }
    $body = $request->get_json_params();
    if ( isset( $body['clear'] ) && true === $body['clear'] ) {
        delete_option( SAFESHIELD_ORG_OPTION );
        return rest_ensure_response( array( 'data' => null, 'cleared' => true ) );
    }
    $clean = safeshield_org_clean( isset( $body['data'] ) ? $body['data'] : null );
    if ( is_wp_error( $clean ) ) {
        return $clean;
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( array( 'data' => $clean, 'dry_run' => true ) );
    }
    update_option( SAFESHIELD_ORG_OPTION, $clean, false );
    if ( get_option( SAFESHIELD_ORG_OPTION ) !== $clean ) {
        return safeshield_org_error( 'Saved value could not be verified.', 500 );
    }
    return rest_ensure_response( array( 'data' => $clean, 'saved' => true, 'yoast_active' => defined( 'WPSEO_VERSION' ) ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/organization', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_org_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );
