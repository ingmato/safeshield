<?php
/**
 * Lighter front-end assets (2.11.0).
 *
 * - local_google_fonts: stylesheets from fonts.googleapis.com are copied, with their font
 *   files, to uploads/safeshield-fonts and served from the site (no request to Google, so no
 *   visitor IP sent to Google and one less connection). A stylesheet is only swapped once its
 *   copy exists: unknown ones are listed as "pending" and copied by POST download_fonts.
 * - skip_elementor_google_fonts: Elementor does not print its own Google Fonts stylesheet
 *   (often just the kit defaults Roboto / Roboto Slab). Use it when the theme loads the fonts
 *   the pages really use.
 * - dedupe_styles: a stylesheet linked twice under two handles is printed once.
 * - drop_unused_fontawesome: the Font Awesome webfont stylesheet (fonts/fa/css/all.css or a
 *   font-awesome handle) is dropped from pages whose HTML has no Font Awesome icon class
 *   (inline <svg class="svg-inline--fa"> icons carry their own shape and are ignored).
 *
 * Edited through GET/POST safeshield/v1/assets (manage_options).
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_ASSETS_OPTION = 'safeshield_assets';
const SAFESHIELD_FONTS_UA      = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

function safeshield_assets_state() {
    $value = get_option( SAFESHIELD_ASSETS_OPTION );
    $value = is_array( $value ) ? $value : array();
    return array(
        'local_google_fonts'          => ! empty( $value['local_google_fonts'] ),
        'skip_elementor_google_fonts' => ! empty( $value['skip_elementor_google_fonts'] ),
        'dedupe_styles'               => ! empty( $value['dedupe_styles'] ),
        'drop_unused_fontawesome'     => ! empty( $value['drop_unused_fontawesome'] ),
        'fonts'                       => isset( $value['fonts'] ) && is_array( $value['fonts'] ) ? $value['fonts'] : array(),
        'pending'                     => isset( $value['pending'] ) && is_array( $value['pending'] ) ? $value['pending'] : array(),
    );
}

function safeshield_assets_save( $state ) {
    update_option( SAFESHIELD_ASSETS_OPTION, $state, true );
}

function safeshield_assets_settings( $state ) {
    return array(
        'local_google_fonts'          => $state['local_google_fonts'],
        'skip_elementor_google_fonts' => $state['skip_elementor_google_fonts'],
        'dedupe_styles'               => $state['dedupe_styles'],
        'drop_unused_fontawesome'     => $state['drop_unused_fontawesome'],
    );
}

/** https URL without the WordPress ver parameter (repeated family= parameters are kept). */
function safeshield_fonts_normalize( $url ) {
    $url = html_entity_decode( trim( (string) $url ), ENT_QUOTES, 'UTF-8' );
    if ( 0 === strpos( $url, '//' ) ) {
        $url = 'https:' . $url;
    }
    $url = preg_replace( '#^http://#i', 'https://', $url );
    $url = preg_replace( '#([?&])ver=[^&]*(&|$)#', '$1', $url );
    return rtrim( $url, '?&' );
}

function safeshield_fonts_dir() {
    $uploads = wp_upload_dir();
    return array( $uploads['basedir'] . '/safeshield-fonts', $uploads['baseurl'] . '/safeshield-fonts' );
}

/** Copy one Google Fonts stylesheet and its font files; returns the local CSS URL or WP_Error. */
function safeshield_fonts_download( $source ) {
    if ( 'fonts.googleapis.com' !== strtolower( (string) wp_parse_url( $source, PHP_URL_HOST ) ) ) {
        return new WP_Error( 'safeshield_fonts', 'Only fonts.googleapis.com stylesheets are copied: ' . $source );
    }
    list( $dir, $base ) = safeshield_fonts_dir();
    if ( ! wp_mkdir_p( $dir . '/files' ) ) {
        return new WP_Error( 'safeshield_fonts', 'Cannot create ' . $dir . '.' );
    }
    $response = wp_remote_get( $source, array( 'timeout' => 20, 'user-agent' => SAFESHIELD_FONTS_UA ) );
    if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
        return new WP_Error( 'safeshield_fonts', 'Could not download ' . $source . '.' );
    }
    $css = (string) wp_remote_retrieve_body( $response );
    if ( false === strpos( $css, '@font-face' ) ) {
        return new WP_Error( 'safeshield_fonts', 'No @font-face rules in ' . $source . '.' );
    }
    preg_match_all( '#url\((["\']?)(https://fonts\.gstatic\.com/[^)"\']+)\1\)#', $css, $matches );
    $files = 0;
    foreach ( array_unique( $matches[2] ) as $font_url ) {
        $ext  = strtolower( pathinfo( wp_parse_url( $font_url, PHP_URL_PATH ), PATHINFO_EXTENSION ) );
        $ext  = in_array( $ext, array( 'woff2', 'woff', 'ttf', 'otf', 'eot' ), true ) ? $ext : 'woff2';
        $name = md5( $font_url ) . '.' . $ext;
        if ( ! file_exists( $dir . '/files/' . $name ) ) {
            $font = wp_remote_get( $font_url, array( 'timeout' => 20, 'user-agent' => SAFESHIELD_FONTS_UA ) );
            if ( is_wp_error( $font ) || 200 !== wp_remote_retrieve_response_code( $font ) ) {
                return new WP_Error( 'safeshield_fonts', 'Could not download ' . $font_url . '.' );
            }
            if ( false === file_put_contents( $dir . '/files/' . $name, wp_remote_retrieve_body( $font ) ) ) {
                return new WP_Error( 'safeshield_fonts', 'Cannot write ' . $name . '.' );
            }
        }
        $css = str_replace( $font_url, 'files/' . $name, $css );
        $files++;
    }
    $css_name = md5( $source ) . '.css';
    if ( false === file_put_contents( $dir . '/' . $css_name, "/* " . $source . " */\n" . $css ) ) {
        return new WP_Error( 'safeshield_fonts', 'Cannot write ' . $css_name . '.' );
    }
    return array( 'css' => $base . '/' . $css_name, 'files' => $files );
}

/** True when an element outside inline SVG icons uses a Font Awesome class. */
function safeshield_assets_uses_fontawesome( $html ) {
    $pos  = stripos( $html, '<body' );
    $body = false === $pos ? $html : substr( $html, $pos );
    preg_match_all( '#<(?!svg\b)[a-z][a-z0-9]*\b[^>]*\sclass=(["\'])([^"\']*)\1#i', $body, $matches );
    foreach ( $matches[2] as $classes ) {
        if ( preg_match( '#(^|\s)(fa|fas|far|fab|fal|fad|fa-brands|fa-solid|fa-regular|fa-light|fa-[a-z0-9][a-z0-9-]*)(\s|$)#', $classes ) ) {
            return true;
        }
    }
    return false;
}

/** Swap Google Fonts links, drop duplicate stylesheets; records unknown Google stylesheets. */
function safeshield_assets_filter_html( $html ) {
    if ( ! is_string( $html ) || false === stripos( $html, '<link' ) ) {
        return $html;
    }
    $state   = safeshield_assets_state();
    $pending = $state['pending'];
    $seen    = array();
    $drop_fa = $state['drop_unused_fontawesome'] && ! safeshield_assets_uses_fontawesome( $html );
    $html    = preg_replace_callback( '#<link\b[^>]*>#i', function ( $match ) use ( $state, $drop_fa, &$pending, &$seen ) {
        $tag = $match[0];
        if ( ! preg_match( '#\shref=(["\'])([^"\']+)\1#i', $tag, $href ) ) {
            return $tag;
        }
        $url = $href[2];
        if ( $state['local_google_fonts'] && false !== stripos( $url, 'fonts.googleapis.com' ) ) {
            if ( preg_match( '#rel=(["\'])(preconnect|dns-prefetch)\1#i', $tag ) ) {
                return $tag;
            }
            $source = safeshield_fonts_normalize( $url );
            $key    = md5( $source );
            if ( isset( $state['fonts'][ $key ] ) ) {
                return str_replace( $href[0], ' href=' . $href[1] . esc_url( $state['fonts'][ $key ]['css'] ) . $href[1], $tag );
            }
            if ( ! in_array( $source, $pending, true ) && count( $pending ) < 20 ) {
                $pending[] = $source;
            }
            return $tag;
        }
        if ( $drop_fa && preg_match( '#rel=(["\'])stylesheet\1#i', $tag )
            && ( preg_match( '#/fonts/fa/css/all(\.min)?\.css#i', $url ) || preg_match( '#\sid=(["\'])[^"\']*font-?awesome[^"\']*\1#i', $tag ) ) ) {
            return '';
        }
        if ( $state['dedupe_styles'] && preg_match( '#rel=(["\'])stylesheet\1#i', $tag ) ) {
            $plain = safeshield_fonts_normalize( $url );
            if ( isset( $seen[ $plain ] ) ) {
                return '';
            }
            $seen[ $plain ] = true;
        }
        return $tag;
    }, $html );
    if ( $pending !== $state['pending'] ) {
        $state['pending'] = $pending;
        safeshield_assets_save( $state );
    }
    return $html;
}

add_action( 'template_redirect', function () {
    if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        return;
    }
    if ( isset( $_GET['elementor-preview'] ) || is_customize_preview() ) {
        return;
    }
    $state = safeshield_assets_state();
    if ( $state['local_google_fonts'] || $state['dedupe_styles'] || $state['drop_unused_fontawesome'] ) {
        ob_start( 'safeshield_assets_filter_html' );
    }
}, 0 );

add_filter( 'elementor/frontend/print_google_fonts', function ( $print ) {
    if ( is_admin() || isset( $_GET['elementor-preview'] ) ) {
        return $print;
    }
    $state = safeshield_assets_state();
    return $state['skip_elementor_google_fonts'] ? false : $print;
} );

function safeshield_assets_response( $state, $extra = array() ) {
    $fonts = array();
    foreach ( $state['fonts'] as $font ) {
        $fonts[] = $font;
    }
    return rest_ensure_response( array_merge( array(
        'settings' => safeshield_assets_settings( $state ),
        'fonts'    => $fonts,
        'pending'  => array_values( $state['pending'] ),
    ), $extra ) );
}

function safeshield_assets_route( $request ) {
    $state = safeshield_assets_state();
    if ( 'GET' === $request->get_method() ) {
        return safeshield_assets_response( $state );
    }
    $body    = $request->get_json_params();
    $body    = is_array( $body ) ? $body : array();
    $flags   = array( 'local_google_fonts', 'skip_elementor_google_fonts', 'dedupe_styles', 'drop_unused_fontawesome' );
    $unknown = array_diff( array_keys( $body ), array_merge( $flags, array( 'download_fonts', 'clear_fonts', 'dry_run' ) ) );
    if ( $unknown ) {
        return new WP_Error( 'safeshield_assets', 'Unknown fields: ' . implode( ', ', $unknown ), array( 'status' => 400 ) );
    }
    foreach ( array_merge( $flags, array( 'download_fonts', 'clear_fonts', 'dry_run' ) ) as $key ) {
        if ( array_key_exists( $key, $body ) && ! is_bool( $body[ $key ] ) ) {
            return new WP_Error( 'safeshield_assets', $key . ' must be true or false.', array( 'status' => 400 ) );
        }
    }
    foreach ( $flags as $key ) {
        if ( array_key_exists( $key, $body ) ) {
            $state[ $key ] = $body[ $key ];
        }
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return safeshield_assets_response( $state, array( 'dry_run' => true ) );
    }
    if ( ! empty( $body['clear_fonts'] ) ) {
        $state['fonts'] = array();
    }
    $downloaded = array();
    $errors     = array();
    if ( ! empty( $body['download_fonts'] ) ) {
        $left = array();
        foreach ( $state['pending'] as $source ) {
            $result = safeshield_fonts_download( $source );
            if ( is_wp_error( $result ) ) {
                $errors[] = $result->get_error_message();
                $left[]   = $source;
                continue;
            }
            $state['fonts'][ md5( $source ) ] = array( 'source' => $source, 'css' => $result['css'], 'files' => $result['files'] );
            $downloaded[] = $source;
        }
        $state['pending'] = $left;
    }
    safeshield_assets_save( $state );
    return safeshield_assets_response( $state, array( 'saved' => true, 'downloaded' => $downloaded, 'errors' => $errors ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/assets', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_assets_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );
