<?php
/**
 * H1 for themes that print none (2.29.0).
 *
 * Front-end setting `missing_h1` (off by default). It acts only on pages whose HTML has no <h1>:
 * - single product: the product title (class product_title, h2-h6 in some themes) becomes the H1.
 *   The old level stays as a class (h1.h3), which Bootstrap-based themes style like the old tag;
 * - shop, category and attribute archives: a visible H1 and, on the first page, the term
 *   description are added after the WooCommerce breadcrumb (or at the start of <main>);
 * - every other page: an H1 for screen readers and search engines at the start of <main>.
 * The text is the SEO title of the page without the site name at the end.
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/** Remove " | Site name" (and anything a paged title adds after it) from the end of a title. */
function safeshield_heading_from_title( $title, $site_name ) {
    $title = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $title ) ) );
    if ( '' === $site_name ) {
        return $title;
    }
    $sep   = '\s+(?:\||-|–|—|»|&#8211;|&#8212;|&#045;|&raquo;|&ndash;)\s+';
    $clean = preg_replace( '/' . $sep . preg_quote( $site_name, '/' ) . '(?:' . $sep . '.*)?$/iu', '', $title );
    return is_string( $clean ) && '' !== trim( $clean ) ? trim( $clean ) : $title;
}

/** What the filter needs to know about the current request, read while the query is available. */
function safeshield_heading_context() {
    $context = array(
        'site_name'   => esc_html( wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ) ),
        'product'     => function_exists( 'is_product' ) && is_product(),
        'archive'     => false,
        'heading'     => '',
        'description' => '',
    );
    if ( ( function_exists( 'is_shop' ) && is_shop() ) || ( function_exists( 'is_product_taxonomy' ) && is_product_taxonomy() ) ) {
        $context['archive'] = true;
        $term               = get_queried_object();
        if ( $term instanceof WP_Term ) {
            $seo_title          = (string) get_term_meta( $term->term_id, '_safeshield_seo_title', true );
            $context['heading'] = esc_html( '' !== $seo_title ? $seo_title : $term->name );
            if ( ! is_paged() ) {
                $context['description'] = wp_kses_post( term_description( $term->term_id ) );
            }
        }
    }
    return $context;
}

function safeshield_missing_h1_filter( $html, $context ) {
    // Without </body> this is a partial flush, a fragment or not HTML: leave it alone.
    if ( ! is_string( $html ) || false === stripos( $html, '</body>' ) ) {
        return $html;
    }
    $visible = preg_replace( '#<!--.*?-->|<(script|style|template|noscript)\b.*?</\1>#is', '', $html );
    if ( ! is_string( $visible ) || preg_match( '#<h1[\s>]#i', $visible ) ) {
        return $html;
    }

    if ( $context['product'] ) {
        $done  = 0;
        $fixed = preg_replace_callback(
            '#<h([2-6])(\s[^>]*?\bclass=)(["\'])([^"\']*\bproduct_title\b[^"\']*)\3([^>]*)>(.*?)</h\1>#is',
            function ( $m ) {
                return '<h1' . $m[2] . $m[3] . $m[4] . ' h' . $m[1] . $m[3] . $m[5] . '>' . $m[6] . '</h1>';
            },
            $html,
            1,
            $done
        );
        if ( $done && is_string( $fixed ) ) {
            return $fixed;
        }
    }

    $text = $context['heading'];
    if ( '' === $text && preg_match( '#<title[^>]*>(.*?)</title>#is', $html, $m ) ) {
        $text = $m[1];
    }
    $text = safeshield_heading_from_title( $text, $context['site_name'] );
    if ( '' === $text ) {
        return $html;
    }

    $anchors = array( '#<main\b[^>]*>#i', '#<[a-z]+\s[^>]*\bid=(["\'])content\1[^>]*>#i', '#<body\b[^>]*>#i' );
    if ( $context['archive'] ) {
        $block = '<div class="safeshield-page-heading"><h1 class="h3">' . $text . '</h1>';
        if ( '' !== trim( $context['description'] ) && false === stripos( $visible, 'term-description' ) ) {
            $block .= '<div class="term-description">' . $context['description'] . '</div>';
        }
        $block .= '</div>';
        array_unshift( $anchors, '#<nav\s[^>]*\bclass=(["\'])[^"\']*\bwoocommerce-breadcrumb\b[^"\']*\1[^>]*>.*?</nav>#is' );
    } else {
        $block = '<h1 class="safeshield-page-heading" style="position:absolute;width:1px;height:1px;margin:-1px;padding:0;border:0;overflow:hidden;clip:rect(0,0,0,0);clip-path:inset(50%);white-space:nowrap">' . $text . '</h1>';
    }
    foreach ( $anchors as $anchor ) {
        if ( preg_match( $anchor, $html, $m, PREG_OFFSET_CAPTURE ) ) {
            $at = $m[0][1] + strlen( $m[0][0] );
            return substr( $html, 0, $at ) . $block . substr( $html, $at );
        }
    }
    return $html;
}
