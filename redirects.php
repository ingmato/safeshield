<?php
/** Exact-path redirects managed by the authenticated MCP bridge. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function safeshield_redirect_path( $path ) {
    if ( ! is_string( $path ) || '' === $path || '/' !== $path[0] || 0 === strpos( $path, '//' )
        || preg_match( '/[\s?#\\\\]/', $path ) || false !== strpos( $path, '..' ) ) {
        return new WP_Error( 'invalid_redirect_path', 'Use an absolute path without query, fragment, spaces or traversal.', array( 'status' => 400 ) );
    }
    if ( preg_match( '#^/(wp-admin|wp-json|wp-login\.php)(/|$)#i', $path ) ) {
        return new WP_Error( 'protected_redirect_path', 'Administration, login and API paths cannot be redirected.', array( 'status' => 400 ) );
    }
    return '/' === $path ? '/' : untrailingslashit( $path );
}

function safeshield_redirect_key( $host, $path ) {
    return strtolower( $host ) . '|' . ( '/' === $path ? '/' : untrailingslashit( $path ) );
}

function safeshield_redirect_rules() {
    $rules = get_option( 'safeshield_mcp_redirects', array() );
    return is_array( $rules ) ? $rules : array();
}

function safeshield_redirect_permission() { return current_user_can( 'manage_options' ); }

function safeshield_rest_list_redirects() {
    return rest_ensure_response( array( 'rules' => array_values( safeshield_redirect_rules() ), 'scope' => 'MCP-managed WordPress redirects; hosting and other plugin rules are not included.' ) );
}

function safeshield_rest_save_redirects( $request ) {
    $body = $request->get_json_params();
    if ( ! is_array( $body ) || empty( $body['rules'] ) || ! is_array( $body['rules'] ) || count( $body['rules'] ) > 100 ) {
        return new WP_Error( 'invalid_redirect_rules', 'Supply between 1 and 100 rules.', array( 'status' => 400 ) );
    }
    $before = safeshield_redirect_rules();
    $next = $before;
    $changed = array();
    $home_host = strtolower( wp_parse_url( home_url(), PHP_URL_HOST ) );
    foreach ( $body['rules'] as $input ) {
        if ( ! is_array( $input ) ) { return new WP_Error( 'invalid_redirect_rule', 'Each rule must be an object.', array( 'status' => 400 ) ); }
        $path = safeshield_redirect_path( isset( $input['source_path'] ) ? $input['source_path'] : '' );
        if ( is_wp_error( $path ) ) { return $path; }
        $host = isset( $input['source_host'] ) && $input['source_host'] ? strtolower( $input['source_host'] ) : $home_host;
        if ( ! preg_match( '/^[a-z0-9.-]+$/', $host ) ) { return new WP_Error( 'invalid_redirect_host', 'Source host must be a hostname without a scheme or port.', array( 'status' => 400 ) ); }
        $destination = isset( $input['destination'] ) ? $input['destination'] : '';
        if ( is_string( $destination ) && 0 === strpos( $destination, '/' ) && 0 !== strpos( $destination, '//' ) ) { $destination = home_url( $destination ); }
        $parts = is_string( $destination ) ? wp_parse_url( $destination ) : false;
        if ( ! $parts || empty( $parts['host'] ) || 'https' !== ( isset( $parts['scheme'] ) ? $parts['scheme'] : '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || preg_match( '/[\r\n]/', $destination ) ) {
            return new WP_Error( 'invalid_redirect_destination', 'Destination must be an HTTPS URL or a local absolute path.', array( 'status' => 400 ) );
        }
        $destination = esc_url_raw( $destination, array( 'https' ) );
        $status = isset( $input['status_code'] ) ? (int) $input['status_code'] : 301;
        if ( ! in_array( $status, array( 301, 302, 307, 308 ), true ) ) { return new WP_Error( 'invalid_redirect_status', 'Use 301, 302, 307 or 308.', array( 'status' => 400 ) ); }
        $key = safeshield_redirect_key( $host, $path );
        $id = substr( hash( 'sha256', $key ), 0, 20 );
        $rule = array( 'id' => $id, 'source_host' => $host, 'source_path' => $path, 'destination' => $destination, 'status_code' => $status, 'preserve_query' => isset( $input['preserve_query'] ) ? (bool) $input['preserve_query'] : true );
        $next[ $id ] = $rule;
        $changed[] = $rule;
    }
    // Reject self redirects and any managed chain, including chains into new rules.
    $sources = array();
    foreach ( $next as $rule ) { $sources[ safeshield_redirect_key( $rule['source_host'], $rule['source_path'] ) ] = true; }
    foreach ( $next as $rule ) {
        $parts = wp_parse_url( $rule['destination'] );
        $target_key = safeshield_redirect_key( $parts['host'], isset( $parts['path'] ) ? $parts['path'] : '/' );
        if ( isset( $sources[ $target_key ] ) ) { return new WP_Error( 'redirect_chain_or_loop', 'A destination is another managed redirect source. Use the final URL to avoid chains or loops.', array( 'status' => 409 ) ); }
    }
    $dry_run = ! empty( $body['dry_run'] );
    if ( ! $dry_run ) {
        $history = get_option( 'safeshield_mcp_redirect_backups', array() );
        $history = is_array( $history ) ? $history : array();
        $history[] = array( 'created_at' => gmdate( 'c' ), 'rules' => $before );
        update_option( 'safeshield_mcp_redirect_backups', array_slice( $history, -5 ), false );
        update_option( 'safeshield_mcp_redirects', $next, false );
        if ( safeshield_redirect_rules() !== $next ) { return new WP_Error( 'redirect_save_failed', 'The saved redirects did not verify.', array( 'status' => 500 ) ); }
    }
    return rest_ensure_response( array( 'dry_run' => $dry_run, 'success' => true, 'updated' => $changed, 'total' => count( $next ) ) );
}

function safeshield_rest_delete_redirect( $request ) {
    $rules = safeshield_redirect_rules();
    $id = (string) $request['id'];
    if ( ! isset( $rules[ $id ] ) ) { return new WP_Error( 'redirect_not_found', 'Redirect not found.', array( 'status' => 404 ) ); }
    $removed = $rules[ $id ];
    unset( $rules[ $id ] );
    update_option( 'safeshield_mcp_redirects', $rules, false );
    return rest_ensure_response( array( 'success' => ! isset( safeshield_redirect_rules()[ $id ] ), 'removed' => $removed ) );
}

function safeshield_register_redirect_routes() {
    register_rest_route( 'safeshield/v1', '/redirects', array(
        array( 'methods' => WP_REST_Server::READABLE, 'callback' => 'safeshield_rest_list_redirects', 'permission_callback' => 'safeshield_redirect_permission' ),
        array( 'methods' => WP_REST_Server::CREATABLE, 'callback' => 'safeshield_rest_save_redirects', 'permission_callback' => 'safeshield_redirect_permission' ),
    ) );
    register_rest_route( 'safeshield/v1', '/redirects/(?P<id>[a-f0-9]{20})', array( 'methods' => WP_REST_Server::DELETABLE, 'callback' => 'safeshield_rest_delete_redirect', 'permission_callback' => 'safeshield_redirect_permission' ) );
}
add_action( 'rest_api_init', 'safeshield_register_redirect_routes' );

function safeshield_apply_managed_redirect() {
    if ( is_admin() || ! in_array( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '', array( 'GET', 'HEAD' ), true ) ) { return; }
    $host = isset( $_SERVER['HTTP_HOST'] ) ? strtolower( preg_replace( '/:\d+$/', '', $_SERVER['HTTP_HOST'] ) ) : '';
    $uri = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '/';
    $path = wp_parse_url( $uri, PHP_URL_PATH );
    if ( ! is_string( $path ) ) { return; }
    $key = safeshield_redirect_key( $host, $path );
    $id = substr( hash( 'sha256', $key ), 0, 20 );
    $rules = safeshield_redirect_rules();
    if ( ! isset( $rules[ $id ] ) ) { return; }
    $rule = $rules[ $id ];
    $target = $rule['destination'];
    $query = wp_parse_url( $uri, PHP_URL_QUERY );
    if ( $rule['preserve_query'] && $query && false === strpos( $target, '?' ) ) {
        $fragment = strpos( $target, '#' );
        $target = false === $fragment ? $target . '?' . $query : substr( $target, 0, $fragment ) . '?' . $query . substr( $target, $fragment );
    }
    nocache_headers();
    if ( wp_redirect( $target, $rule['status_code'], 'Safeshield-MCP' ) ) { exit; }
}
// wp_loaded runs before WordPress parses the request, so WPML's own term/slug redirects
// (302) cannot answer first.
add_action( 'wp_loaded', 'safeshield_apply_managed_redirect', 1 );
