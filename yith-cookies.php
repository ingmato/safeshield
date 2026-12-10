<?php
/**
 * YITH WooCommerce Affiliates cookie guard (Safeshield 2.18.0).
 *
 * YITH Affiliates deletes its referral cookies (yith_wcaf_referral_history, …) on every
 * request, even when the visitor does not have them, so each page carries
 * "Set-Cookie: …=deleted" and Cloudflare will not cache it. Its two cookie helpers are
 * pluggable (wrapped in function_exists) and Safeshield loads before YITH, so with the
 * yith_cookie_guard front-end setting on Safeshield defines them first: identical, except
 * that a delete is skipped when the browser did not send the cookie and it was not set
 * earlier in the same request. Deleting a cookie the browser does not have changes nothing,
 * so referral tracking works as before.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_yith_cookie_guard_enabled() {
    $settings = get_option( 'safeshield_frontend' );
    if ( ! is_array( $settings ) || empty( $settings['yith_cookie_guard'] ) ) {
        return false;
    }
    $active = (array) get_option( 'active_plugins', array() );
    foreach ( $active as $plugin ) {
        if ( 0 === strpos( $plugin, 'yith-woocommerce-affiliates' ) ) {
            return true;
        }
    }
    return false;
}

if ( safeshield_yith_cookie_guard_enabled() && ! function_exists( 'yith_wcaf_set_cookie' ) && ! function_exists( 'yith_wcaf_delete_cookie' ) ) {
    $GLOBALS['safeshield_yith_cookies_set'] = array();
    define( 'SAFESHIELD_YITH_COOKIE_GUARD', true );

    function yith_wcaf_set_cookie( $cookie_name, $cookie_value, $cookie_duration ) {
        if ( ! $cookie_name ) {
            return false;
        }
        if ( 0 > $cookie_duration ) {
            return yith_wcaf_delete_cookie( $cookie_name );
        }
        $GLOBALS['safeshield_yith_cookies_set'][ $cookie_name ] = true;
        return setcookie( $cookie_name, $cookie_value, time() + (int) $cookie_duration, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
    }

    function yith_wcaf_delete_cookie( $cookie_name ) {
        if ( ! isset( $_COOKIE[ $cookie_name ] ) && empty( $GLOBALS['safeshield_yith_cookies_set'][ $cookie_name ] ) ) {
            return true; // Nothing to delete in the browser.
        }
        unset( $GLOBALS['safeshield_yith_cookies_set'][ $cookie_name ] );
        return setcookie( $cookie_name, false, time() - DAY_IN_SECONDS, COOKIEPATH, COOKIE_DOMAIN, is_ssl(), true );
    }
}
