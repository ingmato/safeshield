<?php
/**
 * Read-only security scan for incident response.
 *
 * GET safeshield/v1/security/scan?part=...
 *   roots   – scannable roots (plugins, themes, mu-plugins, drop-ins, uploads, other wp-content and root folders) with PHP file counts.
 *   files   – malware signatures in one root (root=<label>), plus PHP files modified since `since` (Y-m-d).
 *   uploads – every executable-looking file under wp-content/uploads.
 *   core    – WordPress core files compared with the official checksums; unknown PHP files in core dirs.
 *   users   – administrators, their application passwords and active sessions (no secrets).
 *   db      – options and cron hooks containing code-like payloads.
 *
 * Nothing is modified. Requires manage_options.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

function safeshield_sec_signatures() {
    return array(
        'eval_decode'    => array( 'high', '/\b(?:eval|assert)\s*\(\s*(?:@\s*)?(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|rawurldecode|hex2bin|convert_uudecode)\s*\(/i' ),
        'exec_input'     => array( 'high', '/\b(?:eval|assert|system|exec|shell_exec|passthru|popen|proc_open|create_function)\s*\(\s*(?:stripslashes\s*\(\s*)?(?:@\s*)?\$_(?:GET|POST|REQUEST|COOKIE|SERVER|FILES)\b/i' ),
        'call_input'     => array( 'high', '/\$_(?:GET|POST|REQUEST|COOKIE)\s*\[[^\]]{1,40}\]\s*\(/' ),
        'write_input'    => array( 'high', '/\b(?:file_put_contents|fwrite)\s*\([^;]{0,120}\$_(?:GET|POST|REQUEST|COOKIE)\b/i' ),
        'shell_marker'   => array( 'high', '/FilesMan|b374k|r57shell|c99shell|IndoXploit|Alfa-?Shell|WSO \d|Mini Shell|haxor|Uname:|0x1999|tinyfilemanager|Tiny File Manager|FM_SESSION_ID/i' ),
        'temp_include'   => array( 'high', '/\btempnam\s*\([\s\S]{0,800}?\b(?:include|require)(?:_once)?\b/i' ),
        'preg_e'         => array( 'high', '/preg_replace\s*\(\s*([\'"])\/[^\'"]*\/[a-df-z]*e[a-z]*\1/i' ),
        'include_media'  => array( 'high', '/\b(?:include|require)(?:_once)?\s*\(?\s*[\'"][^\'"]+\.(?:ico|png|jpe?g|gif|txt|log|bak)[\'"]/i' ),
        'make_admin'     => array( 'high', '/->\s*set_role\s*\(\s*[\'"]administrator[\'"]|[\'"]role[\'"]\s*=>\s*[\'"]administrator[\'"]/i' ),
        'hide_user'      => array( 'medium', '/[\'"]pre_user_query[\'"]|[\'"]views_users[\'"]/' ),
        'hex_chain'      => array( 'medium', '/(?:\\\\x[0-9a-fA-F]{2}){24,}/' ),
        'long_base64'    => array( 'low', '/[A-Za-z0-9+\/]{3000,}={0,2}/' ),
        'remote_payload' => array( 'medium', '/\b(?:eval|assert)\s*\(\s*(?:@\s*)?(?:file_get_contents|wp_remote_retrieve_body|curl_exec)\s*\(/i' ),
    );
}

function safeshield_sec_roots() {
    if ( ! function_exists( 'get_plugins' ) ) {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
    }
    $roots = array();
    foreach ( array_keys( get_plugins() ) as $plugin ) {
        $dir = dirname( $plugin );
        $roots[ 'plugin:' . ( '.' === $dir ? $plugin : $dir ) ] = '.' === $dir ? WP_PLUGIN_DIR . '/' . $plugin : WP_PLUGIN_DIR . '/' . $dir;
    }
    // Folders in plugins/ that WordPress does not list as plugins are suspicious by themselves.
    foreach ( (array) glob( WP_PLUGIN_DIR . '/*', GLOB_ONLYDIR ) as $dir ) {
        $label = 'plugin:' . basename( $dir );
        if ( ! isset( $roots[ $label ] ) ) {
            $roots[ 'unlisted-plugin-dir:' . basename( $dir ) ] = $dir;
        }
    }
    foreach ( (array) glob( WP_PLUGIN_DIR . '/*.php' ) as $file ) {
        $label = 'plugin:' . basename( $file );
        if ( ! isset( $roots[ $label ] ) && 'index.php' !== basename( $file ) ) {
            $roots[ 'unlisted-plugin-file:' . basename( $file ) ] = $file;
        }
    }
    foreach ( wp_get_themes() as $slug => $theme ) {
        $roots[ 'theme:' . $slug ] = $theme->get_stylesheet_directory();
    }
    if ( is_dir( WPMU_PLUGIN_DIR ) ) {
        $roots['mu-plugins'] = WPMU_PLUGIN_DIR;
    }
    // Loose PHP files next to the theme folders are never part of a theme.
    foreach ( (array) glob( get_theme_root() . '/*.php' ) as $file ) {
        if ( 'index.php' !== basename( $file ) ) {
            $roots[ 'unlisted-theme-file:' . basename( $file ) ] = $file;
        }
    }
    foreach ( (array) glob( WP_CONTENT_DIR . '/*.php' ) as $file ) {
        $roots[ 'wp-content:' . basename( $file ) ] = $file;
    }
    $uploads = wp_get_upload_dir();
    $roots['uploads'] = $uploads['basedir'];
    // Other folders in wp-content (cache, languages, upgrade, ...) and in the site root
    // are not covered above or by the core check, and attackers drop files there.
    $known = array_map(
        'wp_normalize_path',
        array( WP_PLUGIN_DIR, get_theme_root(), WPMU_PLUGIN_DIR, $uploads['basedir'], WP_CONTENT_DIR . '/safeshield-rollback' )
    );
    foreach ( array_merge( (array) glob( WP_CONTENT_DIR . '/*', GLOB_ONLYDIR ), (array) glob( WP_CONTENT_DIR . '/.[!.]*', GLOB_ONLYDIR ) ) as $dir ) {
        if ( ! in_array( wp_normalize_path( $dir ), $known, true ) ) {
            $roots[ 'wp-content-dir:' . basename( $dir ) ] = $dir;
        }
    }
    $core_dirs = array( 'wp-admin', 'wp-includes', basename( WP_CONTENT_DIR ) );
    foreach ( array_merge( (array) glob( ABSPATH . '*', GLOB_ONLYDIR ), (array) glob( ABSPATH . '.[!.]*', GLOB_ONLYDIR ) ) as $dir ) {
        if ( ! in_array( basename( $dir ), $core_dirs, true ) ) {
            $roots[ 'root-dir:' . basename( $dir ) ] = $dir;
        }
    }
    return $roots;
}

function safeshield_sec_is_code_file( $name ) {
    return (bool) preg_match( '/\.(?:php\d?|phtml|phar|pht|inc|suspected)$|^\.htaccess$|^\.user\.ini$/i', $name );
}

function safeshield_sec_files( $root, $code_only = true ) {
    $files = array();
    if ( is_file( $root ) ) {
        return array( $root );
    }
    if ( ! is_dir( $root ) ) {
        return $files;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ),
        RecursiveIteratorIterator::LEAVES_ONLY,
        RecursiveIteratorIterator::CATCH_GET_CHILD
    );
    foreach ( $iterator as $file ) {
        if ( $file->isFile() && ( ! $code_only || safeshield_sec_is_code_file( $file->getFilename() ) ) ) {
            $files[] = $file->getPathname();
        }
    }
    return $files;
}

function safeshield_sec_rel( $path ) {
    return str_replace( wp_normalize_path( ABSPATH ), '', wp_normalize_path( $path ) );
}

function safeshield_sec_part_roots() {
    $out = array();
    foreach ( safeshield_sec_roots() as $label => $root ) {
        $out[] = array( 'root' => $label, 'path' => safeshield_sec_rel( $root ), 'code_files' => count( safeshield_sec_files( $root ) ) );
    }
    return $out;
}

function safeshield_sec_part_files( $request ) {
    $roots = safeshield_sec_roots();
    $label = (string) $request->get_param( 'root' );
    if ( ! isset( $roots[ $label ] ) ) {
        return new WP_Error( 'safeshield_security', 'root must be one of the labels returned by part=roots.', array( 'status' => 400 ) );
    }
    $since   = strtotime( (string) $request->get_param( 'since' ) );
    $hits    = array();
    $recent  = array();
    $scanned = 0;
    foreach ( safeshield_sec_files( $roots[ $label ] ) as $path ) {
        $scanned++;
        $mtime = @filemtime( $path );
        if ( $since && $mtime && $mtime >= $since && count( $recent ) < 300 ) {
            $recent[] = array( 'file' => safeshield_sec_rel( $path ), 'modified' => gmdate( 'c', $mtime ), 'size' => @filesize( $path ) );
        }
        if ( @filesize( $path ) > 5 * 1024 * 1024 ) {
            continue;
        }
        $content = @file_get_contents( $path ); // phpcs:ignore -- read-only scan.
        if ( false === $content ) {
            continue;
        }
        foreach ( safeshield_sec_signatures() as $name => $sig ) {
            if ( ! preg_match( $sig[1], $content, $m, PREG_OFFSET_CAPTURE ) ) {
                continue;
            }
            $line = substr_count( substr( $content, 0, $m[0][1] ), "\n" ) + 1;
            $hits[] = array(
                'file'      => safeshield_sec_rel( $path ),
                'signature' => $name,
                'severity'  => $sig[0],
                'line'      => $line,
                'excerpt'   => mb_substr( preg_replace( '/\s+/', ' ', substr( $content, max( 0, $m[0][1] - 60 ), 220 ) ), 0, 220 ),
                'modified'  => $mtime ? gmdate( 'c', $mtime ) : null,
            );
            if ( count( $hits ) >= 300 ) {
                break 2;
            }
        }
    }
    return array( 'root' => $label, 'files_scanned' => $scanned, 'hits' => $hits, 'recently_modified' => $recent );
}

function safeshield_sec_part_uploads() {
    $uploads = wp_get_upload_dir();
    $out     = array();
    foreach ( safeshield_sec_files( $uploads['basedir'] ) as $path ) {
        $out[] = array(
            'file'     => safeshield_sec_rel( $path ),
            'size'     => @filesize( $path ),
            'modified' => gmdate( 'c', (int) @filemtime( $path ) ),
            'head'     => mb_substr( preg_replace( '/\s+/', ' ', (string) @file_get_contents( $path, false, null, 0, 200 ) ), 0, 200 ),
        );
        if ( count( $out ) >= 300 ) {
            break;
        }
    }
    return array( 'basedir' => safeshield_sec_rel( $uploads['basedir'] ), 'code_files' => $out );
}

function safeshield_sec_part_core() {
    global $wp_version;
    require_once ABSPATH . 'wp-admin/includes/update.php';
    $checksums = get_core_checksums( $wp_version, 'en_US' );
    if ( ! is_array( $checksums ) ) {
        return new WP_Error( 'safeshield_security', 'Could not download the official checksums for WordPress ' . $wp_version . '.', array( 'status' => 502 ) );
    }
    $modified = array();
    $missing  = array();
    foreach ( $checksums as $file => $md5 ) {
        if ( 0 === strpos( $file, 'wp-content/' ) ) {
            continue;
        }
        $path = ABSPATH . $file;
        if ( ! file_exists( $path ) ) {
            $missing[] = $file;
        } elseif ( md5_file( $path ) !== $md5 ) {
            $modified[] = array( 'file' => $file, 'modified' => gmdate( 'c', (int) filemtime( $path ) ) );
        }
    }
    $unknown = array();
    $dirs    = array( ABSPATH . 'wp-admin', ABSPATH . WPINC );
    foreach ( $dirs as $dir ) {
        foreach ( safeshield_sec_files( $dir ) as $path ) {
            $rel = safeshield_sec_rel( $path );
            if ( ! isset( $checksums[ $rel ] ) ) {
                $unknown[] = array( 'file' => $rel, 'modified' => gmdate( 'c', (int) filemtime( $path ) ), 'size' => filesize( $path ) );
            }
        }
    }
    foreach ( array_merge( (array) glob( ABSPATH . '*' ), (array) glob( ABSPATH . '.*' ) ) as $path ) {
        $name = basename( $path );
        if ( is_file( $path ) && safeshield_sec_is_code_file( $name ) && ! isset( $checksums[ $name ] ) ) {
            $unknown[] = array( 'file' => $name, 'modified' => gmdate( 'c', (int) filemtime( $path ) ), 'size' => filesize( $path ) );
        }
    }
    return array(
        'wp_version'    => $wp_version,
        'php_version'   => PHP_VERSION,
        'files_checked' => count( $checksums ),
        'modified'      => $modified,
        'missing'       => array_slice( $missing, 0, 100 ),
        'unknown'       => array_slice( $unknown, 0, 300 ),
        'note'          => 'wp-config.php, .htaccess and .user.ini in the root are expected to be unknown; read their dates and size.',
    );
}

function safeshield_sec_part_users() {
    $out = array();
    foreach ( get_users( array( 'role__in' => array( 'administrator', 'shop_manager', 'editor' ) ) ) as $user ) {
        $apps = array();
        if ( class_exists( 'WP_Application_Passwords' ) ) {
            foreach ( WP_Application_Passwords::get_user_application_passwords( $user->ID ) as $app ) {
                $apps[] = array(
                    'name'      => $app['name'],
                    'created'   => ! empty( $app['created'] ) ? gmdate( 'c', $app['created'] ) : null,
                    'last_used' => ! empty( $app['last_used'] ) ? gmdate( 'c', $app['last_used'] ) : null,
                    'last_ip'   => isset( $app['last_ip'] ) ? $app['last_ip'] : null,
                );
            }
        }
        $sessions = array();
        foreach ( (array) get_user_meta( $user->ID, 'session_tokens', true ) as $session ) {
            if ( is_array( $session ) ) {
                $sessions[] = array(
                    'login'      => isset( $session['login'] ) ? gmdate( 'c', $session['login'] ) : null,
                    'expiration' => isset( $session['expiration'] ) ? gmdate( 'c', $session['expiration'] ) : null,
                    'ip'         => isset( $session['ip'] ) ? $session['ip'] : null,
                    'ua'         => isset( $session['ua'] ) ? mb_substr( $session['ua'], 0, 160 ) : null,
                );
            }
        }
        $out[] = array(
            'id'                    => $user->ID,
            'login'                 => $user->user_login,
            'email'                 => $user->user_email,
            'roles'                 => array_values( $user->roles ),
            'registered'            => $user->user_registered,
            'posts'                 => (int) count_user_posts( $user->ID, array( 'post', 'page', 'product' ) ),
            'application_passwords' => $apps,
            'sessions'              => $sessions,
        );
    }
    return array( 'users' => $out );
}

function safeshield_sec_part_db() {
    global $wpdb;
    $like = array( '%eval(%', '%base64_decode(%', '%<script%', '%gzinflate(%', '%fromCharCode%', '%atob(%', '%document.write(%', '%<iframe%' );
    $where = implode( ' OR ', array_fill( 0, count( $like ), 'option_value LIKE %s' ) );
    // phpcs:ignore WordPress.DB.PreparedSQL -- placeholders built above.
    $rows = $wpdb->get_results( $wpdb->prepare( "SELECT option_name, autoload, LENGTH(option_value) AS size, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient%%' AND option_name NOT LIKE '\\_site\\_transient%%' AND ( $where ) LIMIT 200", $like ) );
    $options = array();
    foreach ( (array) $rows as $row ) {
        $value = (string) $row->option_value;
        $pos   = 0;
        foreach ( array( 'eval(', 'base64_decode(', '<script', 'gzinflate(', 'fromCharCode', 'atob(', 'document.write(', '<iframe' ) as $needle ) {
            $p = stripos( $value, $needle );
            if ( false !== $p ) {
                $pos = $p;
                break;
            }
        }
        $options[] = array(
            'option'   => $row->option_name,
            'autoload' => $row->autoload,
            'size'     => (int) $row->size,
            'excerpt'  => mb_substr( preg_replace( '/\s+/', ' ', substr( $value, max( 0, $pos - 80 ), 260 ) ), 0, 260 ),
        );
    }
    $hooks = array();
    foreach ( (array) _get_cron_array() as $time => $events ) {
        foreach ( (array) $events as $hook => $instances ) {
            if ( ! isset( $hooks[ $hook ] ) ) {
                $hooks[ $hook ] = array( 'hook' => $hook, 'next' => gmdate( 'c', $time ), 'has_callback' => has_action( $hook ) ? true : false );
            }
        }
    }
    return array( 'options' => $options, 'cron' => array_values( $hooks ) );
}

function safeshield_sec_scan( $request ) {
    @set_time_limit( 120 ); // phpcs:ignore
    switch ( (string) $request->get_param( 'part' ) ) {
        case 'roots':
            $result = array( 'roots' => safeshield_sec_part_roots() );
            break;
        case 'files':
            $result = safeshield_sec_part_files( $request );
            break;
        case 'uploads':
            $result = safeshield_sec_part_uploads();
            break;
        case 'core':
            $result = safeshield_sec_part_core();
            break;
        case 'users':
            $result = safeshield_sec_part_users();
            break;
        case 'db':
            $result = safeshield_sec_part_db();
            break;
        default:
            $result = new WP_Error( 'safeshield_security', 'part must be one of: roots, files, uploads, core, users, db.', array( 'status' => 400 ) );
    }
    return rest_ensure_response( $result );
}

add_action( 'rest_api_init', function () {
    register_rest_route( 'safeshield/v1', '/security/scan', array(
        'methods'             => 'GET',
        'callback'            => 'safeshield_sec_scan',
        'permission_callback' => function () {
            return current_user_can( 'manage_options' );
        },
        'args'                => array(
            'part'  => array( 'type' => 'string', 'required' => true ),
            'root'  => array( 'type' => 'string', 'default' => '' ),
            'since' => array( 'type' => 'string', 'default' => '' ),
        ),
    ) );
} );
