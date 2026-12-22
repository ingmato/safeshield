<?php
/**
 * Hide the "(includes … VAT)" note in cart and checkout totals for foreign destinations (2.26.0).
 *
 * WooCommerce prints <small class="includes_tax"> next to the total of the classic cart and
 * checkout when prices are shown including tax. With the hide_tax_note_abroad front-end
 * setting on, the note is dropped when the taxable address (the shipping country with the
 * default WooCommerce settings) is outside the shop's base country. Only the text changes:
 * totals and taxes stay as calculated. Off by default; switch it with POST safeshield/v1/frontend.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_hide_tax_note_abroad( $html ) {
    if ( ! is_string( $html ) || false === strpos( $html, 'includes_tax' ) ) {
        return $html;
    }
    $settings = safeshield_frontend_settings();
    if ( empty( $settings['hide_tax_note_abroad'] ) || ! function_exists( 'WC' ) || ! WC()->customer || ! WC()->countries ) {
        return $html;
    }
    $address = WC()->customer->get_taxable_address();
    $country = is_array( $address ) && isset( $address[0] ) ? (string) $address[0] : '';
    if ( '' === $country || WC()->countries->get_base_country() === $country ) {
        return $html;
    }
    $clean = preg_replace( '#\s*<small\b[^>]*\bincludes_tax\b[^>]*>.*?</small>#is', '', $html );
    return null === $clean ? $html : $clean;
}
add_filter( 'woocommerce_cart_totals_order_total_html', 'safeshield_hide_tax_note_abroad', 99 );
