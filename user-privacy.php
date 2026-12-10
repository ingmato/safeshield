<?php
/**
 * Hide the list of user accounts from anonymous visitors.
 *
 * WordPress shows login names to anyone through /wp-json/wp/v2/users and through
 * /?author=N, which redirects to /author/<login>/. Attackers use them to learn the
 * admin login before guessing passwords. For visitors who are not logged in this file:
 * - answers 404 on the REST users endpoints (logged-in users and application
 *   passwords keep full access, so the editor and the MCP still work);
 * - sends /?author=N to the home page instead of the author archive.
 *
 * Author archives reached by their own URL keep working. To switch this off on one
 * site, define SAFESHIELD_HIDE_USERS as false in wp-config.php.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_hide_users_enabled() {
    return ! ( defined( 'SAFESHIELD_HIDE_USERS' ) && false === SAFESHIELD_HIDE_USERS );
}

add_filter( 'rest_pre_dispatch', function ( $result, $server, $request ) {
    if ( null !== $result || ! safeshield_hide_users_enabled() || is_user_logged_in() ) {
        return $result;
    }
    $route = untrailingslashit( (string) $request->get_route() );
    if ( preg_match( '#^/wp/v2/users(?:/|$)#', $route . '/' ) ) {
        return new WP_Error( 'rest_no_route', 'No route was found matching the URL and request method.', array( 'status' => 404 ) );
    }
    return $result;
}, 10, 3 );

add_action( 'template_redirect', function () {
    if ( ! safeshield_hide_users_enabled() || is_user_logged_in() || is_admin() ) {
        return;
    }
    // Only the numeric ?author= lookup; /author/<name>/ URLs are left alone.
    if ( isset( $_GET['author'] ) && '' !== $_GET['author'] ) { // phpcs:ignore WordPress.Security.NonceVerification
        wp_safe_redirect( home_url( '/' ), 301 );
        exit;
    }
}, 1 );

// The core sitemap would otherwise list every author's archive (and login slug).
add_filter( 'wp_sitemaps_add_provider', function ( $provider, $name ) {
    return ( 'users' === $name && safeshield_hide_users_enabled() ) ? false : $provider;
}, 10, 2 );
