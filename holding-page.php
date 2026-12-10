<?php
/**
 * Holding page shown to visitors who are not logged in.
 *
 * Settings live in the safeshield_holding_page option and are edited through
 * GET/POST safeshield/v1/holding-page (manage_options). Logged-in users, the
 * dashboard, wp-login.php, REST, AJAX, cron and XML-RPC are never affected.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_HP_OPTION = 'safeshield_holding_page';

function safeshield_hp_error( $message, $status = 400 ) {
    return new WP_Error( 'safeshield_holding_page', $message, array( 'status' => $status ) );
}

function safeshield_hp_get() {
    $value = get_option( SAFESHIELD_HP_OPTION );
    return is_array( $value ) ? $value : null;
}

/** Validate and normalize submitted settings; returns an array or WP_Error. */
function safeshield_hp_clean( $in ) {
    if ( ! is_array( $in ) ) {
        return safeshield_hp_error( 'Send a JSON object.' );
    }
    $allowed = array( 'enabled', 'background', 'logo_id', 'logo_width', 'title', 'status', 'noindex' );
    $unknown = array_diff( array_keys( $in ), $allowed );
    if ( $unknown ) {
        return safeshield_hp_error( 'Unknown fields: ' . implode( ', ', $unknown ) );
    }
    $background = isset( $in['background'] ) ? sanitize_hex_color( (string) $in['background'] ) : '#ffffff';
    if ( ! $background ) {
        return safeshield_hp_error( 'background must be a hex colour like #F05627.' );
    }
    $logo_id = isset( $in['logo_id'] ) ? absint( $in['logo_id'] ) : 0;
    if ( $logo_id && ! wp_attachment_is_image( $logo_id ) ) {
        return safeshield_hp_error( 'logo_id is not an image attachment.' );
    }
    $width = isset( $in['logo_width'] ) ? absint( $in['logo_width'] ) : 420;
    if ( $width < 40 || $width > 2000 ) {
        return safeshield_hp_error( 'logo_width must be between 40 and 2000 pixels.' );
    }
    $status = isset( $in['status'] ) ? absint( $in['status'] ) : 200;
    if ( ! in_array( $status, array( 200, 503 ), true ) ) {
        return safeshield_hp_error( 'status must be 200 or 503.' );
    }
    return array(
        'enabled'    => ! empty( $in['enabled'] ),
        'background' => $background,
        'logo_id'    => $logo_id,
        'logo_width' => $width,
        'title'      => isset( $in['title'] ) ? sanitize_text_field( (string) $in['title'] ) : get_bloginfo( 'name' ),
        'status'     => $status,
        'noindex'    => ! empty( $in['noindex'] ),
    );
}

/** Serve the holding page to logged-out visitors on front-end requests. */
function safeshield_hp_render() {
    $hp = safeshield_hp_get();
    if ( ! $hp || empty( $hp['enabled'] ) || is_user_logged_in() ) {
        return;
    }
    if ( is_admin() || wp_doing_ajax() || wp_doing_cron() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST ) || is_robots() ) {
        return;
    }
    $logo  = $hp['logo_id'] ? wp_get_attachment_image_url( $hp['logo_id'], 'full' ) : '';
    $title = '' !== $hp['title'] ? $hp['title'] : get_bloginfo( 'name' );

    nocache_headers();
    status_header( $hp['status'] );
    if ( 503 === $hp['status'] ) {
        header( 'Retry-After: 86400' );
    }
    header( 'Content-Type: text/html; charset=UTF-8' );
    ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<?php if ( $hp['noindex'] ) : ?><meta name="robots" content="noindex, nofollow">
<?php endif; ?>
<title><?php echo esc_html( $title ); ?></title>
<style>
html,body{margin:0;height:100%;background:<?php echo esc_attr( $hp['background'] ); ?>}
body{display:flex;align-items:center;justify-content:center;padding:24px;box-sizing:border-box}
img{display:block;width:<?php echo (int) $hp['logo_width']; ?>px;max-width:80vw;height:auto}
</style>
</head>
<body>
<?php if ( $logo ) : ?><img src="<?php echo esc_url( $logo ); ?>" alt="<?php echo esc_attr( $title ); ?>">
<?php endif; ?>
</body>
</html>
<?php
    exit;
}
add_action( 'template_redirect', 'safeshield_hp_render', 0 );

function safeshield_hp_route( $request ) {
    if ( 'GET' === $request->get_method() ) {
        $hp = safeshield_hp_get();
        return rest_ensure_response( array( 'data' => $hp, 'logo_url' => ( $hp && $hp['logo_id'] ) ? wp_get_attachment_image_url( $hp['logo_id'], 'full' ) : null ) );
    }
    $body = $request->get_json_params();
    if ( isset( $body['clear'] ) && true === $body['clear'] ) {
        delete_option( SAFESHIELD_HP_OPTION );
        return rest_ensure_response( array( 'data' => null, 'cleared' => true ) );
    }
    $clean = safeshield_hp_clean( isset( $body['data'] ) ? $body['data'] : null );
    if ( is_wp_error( $clean ) ) {
        return $clean;
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( array( 'data' => $clean, 'dry_run' => true ) );
    }
    update_option( SAFESHIELD_HP_OPTION, $clean, true );
    if ( get_option( SAFESHIELD_HP_OPTION ) !== $clean ) {
        return safeshield_hp_error( 'Saved value could not be verified.', 500 );
    }
    return rest_ensure_response( array( 'data' => $clean, 'saved' => true ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/holding-page', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_hp_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );
