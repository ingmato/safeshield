<?php
/**
 * Hide the "(includes … VAT)" note next to totals for foreign destinations (2.26.0).
 *
 * WooCommerce prints <small class="includes_tax"> next to the total of the classic cart and
 * checkout, and of orders (confirmation page, account, order emails), when prices are shown
 * including tax. With the hide_tax_note_abroad front-end setting on, the note is dropped when
 * the taxable address (the shipping country with the default WooCommerce settings) is outside
 * the shop's base country. Orders are covered since 2.27.0. Only the text changes: totals and
 * taxes stay as calculated. Off by default; switch it with POST safeshield/v1/frontend.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** True when the setting is on, WooCommerce is loaded and the HTML holds the note. */
function safeshield_tax_note_applies( $html ) {
    if ( ! is_string( $html ) || false === strpos( $html, 'includes_tax' ) ) {
        return false;
    }
    $settings = safeshield_frontend_settings();
    return ! empty( $settings['hide_tax_note_abroad'] ) && function_exists( 'WC' ) && WC()->countries;
}

/** Remove the note when $country is known and is not the shop's base country. */
function safeshield_strip_tax_note( $html, $country ) {
    if ( ! is_string( $country ) || '' === $country || WC()->countries->get_base_country() === $country ) {
        return $html;
    }
    $clean = preg_replace( '#\s*<small\b[^>]*\bincludes_tax\b[^>]*>.*?</small>#is', '', $html );
    return null === $clean ? $html : $clean;
}

function safeshield_hide_tax_note_abroad( $html ) {
    if ( ! safeshield_tax_note_applies( $html ) || ! WC()->customer ) {
        return $html;
    }
    $address = WC()->customer->get_taxable_address();
    return safeshield_strip_tax_note( $html, is_array( $address ) && isset( $address[0] ) ? $address[0] : '' );
}
add_filter( 'woocommerce_cart_totals_order_total_html', 'safeshield_hide_tax_note_abroad', 99 );

function safeshield_hide_order_tax_note_abroad( $html, $order = null ) {
    if ( ! safeshield_tax_note_applies( $html ) || ! is_object( $order ) || ! method_exists( $order, 'get_taxable_location' ) ) {
        return $html;
    }
    $location = $order->get_taxable_location();
    return safeshield_strip_tax_note( $html, is_array( $location ) && isset( $location['country'] ) ? $location['country'] : '' );
}
add_filter( 'woocommerce_get_formatted_order_total', 'safeshield_hide_order_tax_note_abroad', 99, 2 );
