<?php
/**
 * Read-only code diagnostics (Safeshield 2.15.0).
 *
 * GET safeshield/v1/diagnostics/code-search?pattern=session_start (manage_options) searches
 * the PHP files of the active plugins, the must-use plugins and the active theme (and its
 * parent) for a fixed list of functions that affect page caching, and returns plugin,
 * relative file, line number and the trimmed line. Nothing is written or executed.
 *
 * GET safeshield/v1/diagnostics/code-context?file=plugins/x/y.php&line=313&context=40
 * (Safeshield 2.16.0, manage_options) returns the lines around a match, so the conditions
 * around a call can be read. Only PHP files inside the same roots as the search are served.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Patterns that can be searched: name => regular expression. */
function safeshield_diag_patterns() {
    return array(
        'session_start'         => '/\bsession_start\s*\(/',
        'session_cache_limiter' => '/\bsession_cache_limiter\s*\(/',
        'nocache_headers'       => '/\bnocache_headers\s*\(/',
        'setcookie'             => '/\b(?:setcookie|setrawcookie)\s*\(/',
        'php_session'           => '/\$_SESSION\b/',
    );
}

/** Roots to scan: label => absolute directory. */
function safeshield_diag_roots() {
    $roots = array();
    foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
        $dir = dirname( WP_PLUGIN_DIR . '/' . $plugin );
        if ( WP_PLUGIN_DIR === $dir ) {
            $roots[ 'plugin:' . $plugin ] = WP_PLUGIN_DIR . '/' . $plugin; // Single-file plugin.
        } else {
            $roots[ 'plugin:' . dirname( $plugin ) ] = $dir;
        }
    }
    if ( defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
        $roots['mu-plugins'] = WPMU_PLUGIN_DIR;
    }
    $roots[ 'theme:' . get_stylesheet() ] = get_stylesheet_directory();
    if ( get_template() !== get_stylesheet() ) {
        $roots[ 'theme:' . get_template() ] = get_template_directory();
    }
    return $roots;
}

function safeshield_diag_code_search( $request ) {
    $patterns = safeshield_diag_patterns();
    $name     = (string) $request->get_param( 'pattern' );
    if ( ! isset( $patterns[ $name ] ) ) {
        return new WP_Error( 'safeshield_diagnostics', 'pattern must be one of: ' . implode( ', ', array_keys( $patterns ) ), array( 'status' => 400 ) );
    }
    $regex       = $patterns[ $name ];
    $max_matches = 300;
    $max_size    = 2 * 1024 * 1024;
    $matches     = array();
    $scanned     = 0;
    $truncated   = false;
    $base        = wp_normalize_path( WP_CONTENT_DIR ) . '/';

    foreach ( safeshield_diag_roots() as $label => $root ) {
        $files = array();
        if ( is_file( $root ) ) {
            $files[] = $root;
        } elseif ( is_dir( $root ) ) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
                RecursiveIteratorIterator::LEAVES_ONLY
            );
            foreach ( $iterator as $file ) {
                if ( $file->isFile() && 'php' === strtolower( $file->getExtension() ) && $file->getSize() <= $max_size ) {
                    $files[] = $file->getPathname();
                }
            }
        }
        foreach ( $files as $path ) {
            $scanned++;
            $content = @file_get_contents( $path ); // phpcs:ignore -- read-only scan.
            if ( false === $content || ! preg_match( $regex, $content ) ) {
                continue;
            }
            foreach ( preg_split( "/\r\n|\n/", $content ) as $index => $line ) {
                if ( ! preg_match( $regex, $line ) ) {
                    continue;
                }
                if ( count( $matches ) >= $max_matches ) {
                    $truncated = true;
                    break 3;
                }
                $matches[] = array(
                    'source' => $label,
                    'file'   => str_replace( $base, '', wp_normalize_path( $path ) ),
                    'line'   => $index + 1,
                    'code'   => mb_substr( trim( $line ), 0, 240 ),
                );
            }
        }
    }

    return rest_ensure_response( array(
        'pattern'       => $name,
        'files_scanned' => $scanned,
        'matches'       => $matches,
        'truncated'     => $truncated,
    ) );
}

function safeshield_diag_code_context( $request ) {
    $base     = wp_normalize_path( WP_CONTENT_DIR ) . '/';
    $relative = ltrim( wp_normalize_path( (string) $request->get_param( 'file' ) ), '/' );
    $path     = realpath( $base . $relative );
    $path     = $path ? wp_normalize_path( $path ) : '';
    if ( '' === $path || ! is_file( $path ) || 'php' !== strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ) ) {
        return new WP_Error( 'safeshield_diagnostics', 'file must be a PHP file path relative to wp-content.', array( 'status' => 400 ) );
    }
    $allowed = false;
    foreach ( safeshield_diag_roots() as $root ) {
        $root = realpath( $root );
        $root = $root ? wp_normalize_path( $root ) : '';
        if ( '' !== $root && ( $path === $root || 0 === strpos( $path, trailingslashit( $root ) ) ) ) {
            $allowed = true;
            break;
        }
    }
    if ( ! $allowed ) {
        return new WP_Error( 'safeshield_diagnostics', 'file is not inside an active plugin, mu-plugin or the active theme.', array( 'status' => 403 ) );
    }
    $lines   = preg_split( "/\r\n|\n/", (string) file_get_contents( $path ) );
    $line    = max( 1, (int) $request->get_param( 'line' ) );
    $context = min( 80, max( 0, (int) $request->get_param( 'context' ) ) );
    $from    = max( 1, $line - $context );
    $to      = min( count( $lines ), $line + $context );
    $out     = array();
    for ( $i = $from; $i <= $to; $i++ ) {
        $out[] = sprintf( '%5d%s %s', $i, $i === $line ? '>' : ' ', mb_substr( rtrim( $lines[ $i - 1 ] ), 0, 300 ) );
    }
    return rest_ensure_response( array(
        'file'  => str_replace( $base, '', $path ),
        'from'  => $from,
        'to'    => $to,
        'total' => count( $lines ),
        'code'  => implode( "\n", $out ),
    ) );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/diagnostics/code-context', array(
        'methods'             => 'GET',
        'callback'            => 'safeshield_diag_code_context',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
        'args'                => array(
            'file'    => array( 'type' => 'string', 'required' => true ),
            'line'    => array( 'type' => 'integer', 'default' => 1 ),
            'context' => array( 'type' => 'integer', 'default' => 40 ),
        ),
    ) );
    register_rest_route( 'safeshield/v1', '/diagnostics/code-search', array(
        'methods'             => 'GET',
        'callback'            => 'safeshield_diag_code_search',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
        'args'                => array(
            'pattern' => array( 'type' => 'string', 'default' => 'session_start' ),
        ),
    ) );
} );
