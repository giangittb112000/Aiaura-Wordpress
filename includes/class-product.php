<?php
/**
 * WooCommerce attachment point. Generating a description comes later,
 * once a skill is wired to the product screen.
 *
 * @package AIAura
 */

namespace AIAura;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Side box on the classic product edit screen.
 */
class Product {

	/**
	 * Registers the meta box only when WooCommerce is active.
	 */
	public function boot() {
		add_action( 'add_meta_boxes', array( $this, 'box' ) );
	}

	/**
	 * Adds the box.
	 */
	public function box() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_meta_box(
			'aiaura_product',
			__( 'AI Aura', 'aiaura' ),
			array( $this, 'render' ),
			'product',
			'side',
			'high'
		);
	}

	/**
	 * Explains where product skills will appear.
	 *
	 * @param mixed $post Current product.
	 */
	public function render( $post ) {
		if ( ! $post instanceof WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		echo '<p>' . esc_html__( 'Viết mô tả sản phẩm sẽ gắn ở đây. Site này chỉ gửi dữ liệu sản phẩm đi và nhận nội dung về.', 'aiaura' ) . '</p>';

		if ( ! Api_Client::from_settings()->is_configured() ) {
			echo '<p>' . esc_html__( 'Chưa kết nối AI Aura.', 'aiaura' ) . '</p>';
		}

		if ( current_user_can( 'manage_options' ) ) {
			printf(
				'<p><a href="%1$s">%2$s</a></p>',
				esc_url( admin_url( 'admin.php?page=aiaura' ) ),
				esc_html__( 'Mở cài đặt AI Aura', 'aiaura' )
			);
		}
	}
}
