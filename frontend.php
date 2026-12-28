<?php
/**
 * Front-end hardening: security headers written to .htaccess, native lazy loading and
 * (2.7.0) readable Ohio counters: the real number in the HTML instead of the theme's "0".
 *
 * Settings live in the safeshield_frontend option and are edited through
 * GET/POST safeshield/v1/frontend (manage_options).
 *
 * Headers go to a "Safeshield" block in .htaccess (inside <IfModule mod_headers.c>)
 * because page caches such as WP Super Cache serve pages before plugins load.
 * After writing, the home page is requested; on a 5xx the previous block is restored.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

const SAFESHIELD_FRONTEND_OPTION = 'safeshield_frontend';
const SAFESHIELD_HTACCESS_MARKER = 'Safeshield';

function safeshield_frontend_settings() {
    $value = get_option( SAFESHIELD_FRONTEND_OPTION );
    $value = is_array( $value ) ? $value : array();
    return array(
        'security_headers' => ! empty( $value['security_headers'] ),
        'lazy_images'      => ! empty( $value['lazy_images'] ),
        'readable_counters' => ! empty( $value['readable_counters'] ),
        'zoomable_viewport' => ! empty( $value['zoomable_viewport'] ),
        'strip_project_details' => ! empty( $value['strip_project_details'] ),
        'pys_session_guard' => ! empty( $value['pys_session_guard'] ),
        'yith_cookie_guard' => ! empty( $value['yith_cookie_guard'] ),
        'hide_tax_note_abroad' => ! empty( $value['hide_tax_note_abroad'] ),
        'missing_h1' => ! empty( $value['missing_h1'] ),
    );
}

function safeshield_security_header_lines() {
    return array(
        '<IfModule mod_headers.c>',
        'Header always set X-Content-Type-Options "nosniff"',
        'Header always set Referrer-Policy "strict-origin-when-cross-origin"',
        'Header always set X-Frame-Options "SAMEORIGIN"',
        'Header always set Permissions-Policy "camera=(), microphone=(), geolocation=()"',
        'Header always set Strict-Transport-Security "max-age=31536000"',
        '</IfModule>',
    );
}

function safeshield_htaccess_path() {
    require_once ABSPATH . 'wp-admin/includes/file.php';
    require_once ABSPATH . 'wp-admin/includes/misc.php';
    return get_home_path() . '.htaccess';
}

/** Write or remove the header block; returns true or WP_Error. Rolls back on a 5xx home page. */
function safeshield_apply_security_headers( $enabled ) {
    $path = safeshield_htaccess_path();
    if ( file_exists( $path ) ? ! is_writable( $path ) : ! is_writable( dirname( $path ) ) ) {
        return new WP_Error( 'safeshield_frontend', '.htaccess is not writable.', array( 'status' => 500 ) );
    }
    $previous = extract_from_markers( $path, SAFESHIELD_HTACCESS_MARKER );
    $lines    = $enabled ? safeshield_security_header_lines() : array();
    if ( ! insert_with_markers( $path, SAFESHIELD_HTACCESS_MARKER, $lines ) ) {
        return new WP_Error( 'safeshield_frontend', 'Could not write .htaccess.', array( 'status' => 500 ) );
    }
    $check = wp_remote_get( home_url( '/' ), array( 'timeout' => 20, 'sslverify' => false ) );
    $code  = is_wp_error( $check ) ? 0 : (int) wp_remote_retrieve_response_code( $check );
    if ( $code >= 500 ) {
        insert_with_markers( $path, SAFESHIELD_HTACCESS_MARKER, $previous );
        return new WP_Error( 'safeshield_frontend', 'Home page returned HTTP ' . $code . ' after the change; .htaccess restored.', array( 'status' => 500 ) );
    }
    return true;
}

/** Add loading="lazy" to <img> tags with a src and no loading attribute, except logos and the first content image. */
function safeshield_lazy_images_filter( $html ) {
    if ( false === stripos( $html, '<img' ) ) {
        return $html;
    }
    $skipped_first = false;
    return preg_replace_callback(
        '/<img\b[^>]*>/i',
        function ( $match ) use ( &$skipped_first ) {
            $tag = $match[0];
            if ( preg_match( '/\sloading\s*=/i', $tag ) || ! preg_match( '/\ssrc\s*=\s*["\']([^"\']+)/i', $tag, $src ) ) {
                return $tag;
            }
            if ( false !== stripos( $src[1], 'logo' ) || 0 === stripos( $src[1], 'data:' ) ) {
                return $tag;
            }
            if ( ! $skipped_first ) {
                $skipped_first = true;
                return $tag;
            }
            return preg_replace( '/^<img\b/i', '<img loading="lazy"', $tag );
        },
        $html
    );
}

/*
 * Ohio counters render <span class="number">0</span> and a script counts up to data-counter
 * once the widget is in view, so crawlers and AI assistants read "0". With readable_counters
 * the real value (with locale decimals) is written in the HTML, kept invisible until the
 * animation starts (the script removes data-counter), and put back at the end because the
 * theme's parseInt drops decimals (99.5 -> 99).
 */
function safeshield_counter_render( $content, $widget ) {
    if ( ! is_object( $widget ) || ! method_exists( $widget, 'get_name' ) || 'ohio_counter' !== $widget->get_name() ) {
        return $content;
    }
    $settings = safeshield_frontend_settings();
    if ( ! $settings['readable_counters'] ) {
        return $content;
    }
    $raw = trim( (string) $widget->get_settings( 'count_number' ) );
    $raw = str_replace( array( ' ', ',' ), array( '', '.' ), $raw );
    if ( ! is_numeric( $raw ) ) {
        return $content;
    }
    $decimals = false === strpos( $raw, '.' ) ? 0 : strlen( substr( $raw, strpos( $raw, '.' ) + 1 ) );
    $display  = number_format_i18n( (float) $raw, $decimals );
    // The theme ends on parseInt(value): when that differs from the display, the script below
    // puts the exact value back.
    $whole = (string) (int) $raw;
    $extra = '';
    if ( $whole !== $display ) {
        $extra = ' data-safeshield-whole="' . esc_attr( $whole ) . '"';
    }
    return preg_replace(
        '#<span class="number">\s*0\s*</span>#',
        '<span class="number" data-safeshield-final="' . esc_attr( $display ) . '"' . $extra . '>' . esc_html( $display ) . '</span>',
        $content,
        1
    );
}
add_filter( 'elementor/widget/render_content', 'safeshield_counter_render', 20, 2 );

add_action( 'wp_head', function () {
    $settings = safeshield_frontend_settings();
    if ( $settings['readable_counters'] ) {
        echo "<style id=\"safeshield-counters\">.ohio-widget.counter[data-counter] .number[data-safeshield-final]{visibility:hidden}</style>\n";
    }
} );

add_action( 'wp_footer', function () {
    $settings = safeshield_frontend_settings();
    if ( ! $settings['readable_counters'] ) {
        return;
    }
    ?>
<script id="safeshield-counters-js">
(function () {
    var spans = document.querySelectorAll('.number[data-safeshield-whole]');
    if (!spans.length || !window.MutationObserver) { return; }
    Array.prototype.forEach.call(spans, function (span) {
        var finalText = span.getAttribute('data-safeshield-final');
        var whole = span.getAttribute('data-safeshield-whole');
        new MutationObserver(function () {
            if (span.textContent === whole) { span.textContent = finalText; }
        }).observe(span, { childList: true, characterData: true, subtree: true });
    });
})();
</script>
    <?php
}, 99 );

add_action( 'template_redirect', function () {
    if ( is_admin() || is_feed() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
        return;
    }
    if ( isset( $_GET['elementor-preview'] ) || is_customize_preview() ) {
        return;
    }
    $settings = safeshield_frontend_settings();
    if ( $settings['lazy_images'] ) {
        ob_start( 'safeshield_lazy_images_filter' );
    }
    if ( $settings['zoomable_viewport'] ) {
        ob_start( 'safeshield_zoomable_viewport_filter' );
    }
    if ( $settings['strip_project_details'] && is_singular( 'ohio_portfolio' ) ) {
        ob_start( 'safeshield_strip_project_section_filter' );
    }
    if ( $settings['missing_h1'] ) {
        $context = safeshield_heading_context();
        ob_start( function ( $html ) use ( $context ) {
            return safeshield_missing_h1_filter( $html, $context );
        } );
    }
}, 0 );

/**
 * Remove the project details of Ohio's standard project block from portfolio pages (2.14.0).
 * Sites that build project pages with Elementor often hide the theme's own block
 * (div.project-page.project) with CSS, yet its "Task" box and details list (Client, Strategy,
 * Design, Platforms…) stay in the HTML, where search engines and AI crawlers read them, demo
 * texts included. Only div.project-task and ul.options-group are removed; the title (often the
 * page's only H1) and the description stay. Turn it on only where that block is hidden.
 */
function safeshield_strip_project_section_filter( $html ) {
    if ( ! is_string( $html ) ) {
        return $html;
    }
    $html = safeshield_strip_first_element( $html, 'div', 'project-task' );
    return safeshield_strip_first_element( $html, 'ul', 'options-group' );
}

/** Remove the first <$tag> whose class list starts with $class, with everything inside it. */
function safeshield_strip_first_element( $html, $tag, $class ) {
    $open = '#<' . $tag . '\s+class=(["\'])' . preg_quote( $class, '#' ) . '(?:\s[^"\']*)?\1[^>]*>#i';
    if ( ! preg_match( $open, $html, $m, PREG_OFFSET_CAPTURE ) ) {
        return $html;
    }
    $start = $m[0][1];
    $pos   = $start + strlen( $m[0][0] );
    $depth = 1;
    while ( $depth > 0 && preg_match( '#<(/?)' . $tag . '\b[^>]*>#i', $html, $found, PREG_OFFSET_CAPTURE, $pos ) ) {
        $depth += '/' === $found[1][0] ? -1 : 1;
        $pos    = $found[0][1] + strlen( $found[0][0] );
    }
    if ( 0 !== $depth ) {
        return $html;
    }
    return substr( $html, 0, $start ) . substr( $html, $pos );
}

/**
 * Let visitors zoom (2.10.0, WCAG 1.4.4): themes that print maximum-scale=1 or
 * user-scalable=no in the viewport meta tag block pinch-zoom on mobile. Only those two
 * properties are removed; width and initial-scale stay.
 */
function safeshield_zoomable_viewport_filter( $html ) {
    if ( ! is_string( $html ) || false === stripos( $html, 'viewport' ) ) {
        return $html;
    }
    return preg_replace_callback(
        '#(<meta\s[^>]*name=(["\'])viewport\2[^>]*content=(["\']))([^"\']*)(\3)#i',
        function ( $m ) {
            $parts = array_filter( array_map( 'trim', explode( ',', $m[4] ) ), function ( $part ) {
                return '' !== $part && ! preg_match( '#^(maximum-scale|user-scalable)\s*=#i', $part );
            } );
            return $m[1] . implode( ', ', $parts ) . $m[5];
        },
        $html,
        1
    );
}

function safeshield_frontend_route( $request ) {
    if ( 'GET' === $request->get_method() ) {
        $path = safeshield_htaccess_path();
        return rest_ensure_response( array(
            'settings'       => safeshield_frontend_settings(),
            'htaccess_block' => file_exists( $path ) ? extract_from_markers( $path, SAFESHIELD_HTACCESS_MARKER ) : array(),
        ) );
    }
    $body    = $request->get_json_params();
    $body    = is_array( $body ) ? $body : array();
    $unknown = array_diff( array_keys( $body ), array( 'security_headers', 'lazy_images', 'readable_counters', 'zoomable_viewport', 'strip_project_details', 'pys_session_guard', 'yith_cookie_guard', 'hide_tax_note_abroad', 'missing_h1', 'dry_run' ) );
    if ( $unknown ) {
        return new WP_Error( 'safeshield_frontend', 'Unknown fields: ' . implode( ', ', $unknown ), array( 'status' => 400 ) );
    }
    $current = safeshield_frontend_settings();
    $next    = $current;
    foreach ( array( 'security_headers', 'lazy_images', 'readable_counters', 'zoomable_viewport', 'strip_project_details', 'pys_session_guard', 'yith_cookie_guard', 'hide_tax_note_abroad', 'missing_h1' ) as $key ) {
        if ( array_key_exists( $key, $body ) ) {
            if ( ! is_bool( $body[ $key ] ) ) {
                return new WP_Error( 'safeshield_frontend', $key . ' must be true or false.', array( 'status' => 400 ) );
            }
            $next[ $key ] = $body[ $key ];
        }
    }
    if ( ! empty( $body['dry_run'] ) ) {
        return rest_ensure_response( array(
            'settings'       => $next,
            'dry_run'        => true,
            'htaccess_block' => $next['security_headers'] ? safeshield_security_header_lines() : array(),
        ) );
    }
    if ( $next['security_headers'] !== $current['security_headers'] ) {
        $applied = safeshield_apply_security_headers( $next['security_headers'] );
        if ( is_wp_error( $applied ) ) {
            return $applied;
        }
    }
    update_option( SAFESHIELD_FRONTEND_OPTION, $next, true );
    // Resolve the path first: it loads wp-admin/includes/misc.php, where extract_from_markers lives.
    $path = safeshield_htaccess_path();
    return rest_ensure_response( array(
        'settings'       => safeshield_frontend_settings(),
        'saved'          => true,
        'htaccess_block' => file_exists( $path ) ? extract_from_markers( $path, SAFESHIELD_HTACCESS_MARKER ) : array(),
    ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/frontend', array(
        'methods'             => array( 'GET', 'POST' ),
        'callback'            => 'safeshield_frontend_route',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
    ) );
} );

register_deactivation_hook( __DIR__ . '/safeshield.php', function () {
    $settings = safeshield_frontend_settings();
    if ( $settings['security_headers'] ) {
        insert_with_markers( safeshield_htaccess_path(), SAFESHIELD_HTACCESS_MARKER, array() );
        update_option( SAFESHIELD_FRONTEND_OPTION, array( 'security_headers' => false ) + $settings, true );
    }
} );
