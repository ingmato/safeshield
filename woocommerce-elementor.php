<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
/** WordPress-only product document API. Leaves WooCommerce wc/v3 untouched. */
function safeshield_product_document_rest_args( $args, $post_type ) {
    if ( 'product' === $post_type ) {
        $args['show_in_rest'] = true;
        $args['rest_base'] = 'product';
        $args['rest_namespace'] = 'wp/v2';
        $args['rest_controller_class'] = 'WP_REST_Posts_Controller';
    }
    return $args;
}
add_filter( 'register_post_type_args', 'safeshield_product_document_rest_args', 100, 2 );

/** Mirror Elementor's native plain-content save so WooCommerce shows the description tab. */
function safeshield_product_elementor_after_rest_save( $post, $request, $creating ) {
    $meta = $request->get_param( 'meta' );
    if ( 'product' !== $post->post_type || ! is_array( $meta ) || ! array_key_exists( '_elementor_data', $meta ) || ! current_user_can( 'edit_post', $post->ID ) ) { return; }
    if ( ! class_exists( '\Elementor\Plugin' ) ) { return; }
    $plugin = \Elementor\Plugin::$instance;
    if ( ! isset( $plugin->db ) || ! method_exists( $plugin->db, 'save_plain_text' ) ) { return; }
    // Discard a document instance loaded before REST updated the metadata.
    if ( isset( $plugin->documents ) && method_exists( $plugin->documents, 'get' ) ) {
        $plugin->documents->get( $post->ID, false );
    }
    $plugin->db->save_plain_text( $post->ID );
    if ( class_exists( '\Elementor\Core\Files\CSS\Post' ) ) {
        $css = \Elementor\Core\Files\CSS\Post::create( $post->ID );
        if ( method_exists( $css, 'delete' ) ) { $css->delete(); }
    }
    delete_post_meta( $post->ID, '_elementor_element_cache' );
    clean_post_cache( $post->ID );
}
add_action( 'rest_after_insert_product', 'safeshield_product_elementor_after_rest_save', 20, 3 );
