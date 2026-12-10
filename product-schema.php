<?php
/**
 * Repairs an invalid brand in the WooCommerce Product structured data.
 *
 * Some themes and add-ons (seen with Rey) add "brand": {"@type": "Thing", "name": false}
 * when a product has no brand term. Google reports that as an invalid brand. When the
 * brand is present but its name is empty or not text, it is replaced by a Brand named
 * after the Yoast company name (Search Appearance > Organization), or the site title
 * when that is empty. A valid brand, or a product without a brand, is left untouched.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Brand name used for repairs: the Yoast company name, else the site title. */
function safeshield_product_brand_fallback() {
    $name = '';
    if ( class_exists( 'WPSEO_Options' ) && method_exists( 'WPSEO_Options', 'get' ) ) {
        $name = WPSEO_Options::get( 'company_name', '' );
    }
    if ( ! is_string( $name ) || '' === trim( $name ) ) {
        $name = get_bloginfo( 'name' );
    }
    return is_string( $name ) ? trim( wp_strip_all_tags( $name ) ) : '';
}

/** Whether a brand value carries a usable name. */
function safeshield_product_brand_is_valid( $brand ) {
    if ( is_string( $brand ) ) {
        return '' !== trim( $brand );
    }
    if ( ! is_array( $brand ) ) {
        return false;
    }
    if ( isset( $brand['name'] ) && is_string( $brand['name'] ) && '' !== trim( $brand['name'] ) ) {
        return true;
    }
    // A list of brands is valid when every entry is.
    if ( isset( $brand[0] ) ) {
        foreach ( $brand as $entry ) {
            if ( ! safeshield_product_brand_is_valid( $entry ) ) {
                return false;
            }
        }
        return true;
    }
    return false;
}

function safeshield_product_schema_fix_brand( $markup ) {
    if ( ! is_array( $markup ) || ! array_key_exists( 'brand', $markup ) ) {
        return $markup;
    }
    if ( safeshield_product_brand_is_valid( $markup['brand'] ) ) {
        return $markup;
    }
    $name = safeshield_product_brand_fallback();
    if ( '' === $name ) {
        unset( $markup['brand'] );
        return $markup;
    }
    $markup['brand'] = array(
        '@type' => 'Brand',
        'name'  => $name,
    );
    return $markup;
}
// Late priority so the repair runs after the theme or add-on that adds the brand.
add_filter( 'woocommerce_structured_data_product', 'safeshield_product_schema_fix_brand', 999 );
