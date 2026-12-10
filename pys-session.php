<?php
/**
 * PixelYourSite PRO session guard (Safeshield 2.17.0).
 *
 * PYS PRO hooks PYS::controllSessionStart() to 'wp' (priority 10) and calls session_start()
 * on every front-end request to keep traffic source, landing page and UTMs in $_SESSION.
 * That sends PHPSESSID plus no-cache headers, so no page can be cached. PYS has no setting
 * for it. With the pys_session_guard front-end setting on, the hook is removed for requests
 * that could be cached: visitor not logged in, no WooCommerce cart/session cookie, no PHP
 * session cookie yet, and not on the cart, checkout or account pages. Everywhere else PYS
 * behaves as before. Off by default; switch it with POST safeshield/v1/frontend.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_pys_request_is_cacheable() {
    if ( is_admin() || wp_doing_ajax() || is_user_logged_in() ) {
        return false;
    }
    $session_name = function_exists( 'session_name' ) ? session_name() : 'PHPSESSID';
    if ( isset( $_COOKIE[ $session_name ] ) ) {
        return false; // An existing session is resumed so its attribution data is kept.
    }
    foreach ( array_keys( $_COOKIE ) as $cookie ) {
        if ( 'woocommerce_items_in_cart' === $cookie || 'woocommerce_cart_hash' === $cookie || 0 === strpos( $cookie, 'wp_woocommerce_session_' ) ) {
            return false;
        }
    }
    if ( function_exists( 'is_cart' ) && ( is_cart() || is_checkout() || is_account_page() ) ) {
        return false;
    }
    return true;
}

add_action( 'wp', function () {
    if ( ! function_exists( 'safeshield_frontend_settings' ) ) {
        return;
    }
    $settings = safeshield_frontend_settings();
    if ( empty( $settings['pys_session_guard'] ) || ! safeshield_pys_request_is_cacheable() ) {
        return;
    }
    global $wp_filter;
    if ( empty( $wp_filter['wp'] ) || empty( $wp_filter['wp']->callbacks[10] ) ) {
        return;
    }
    foreach ( $wp_filter['wp']->callbacks[10] as $entry ) {
        $callback = $entry['function'];
        if ( is_array( $callback ) && is_object( $callback[0] ) && 'controllSessionStart' === $callback[1]
            && 0 === strpos( get_class( $callback[0] ), 'PixelYourSite\\' ) ) {
            remove_action( 'wp', $callback, 10 );
        }
    }
}, 9 );
