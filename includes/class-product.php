<?php
/**
 * WooCommerce product edit — Content AI toolbar, modal, and resume banner.
 *
 * @package AIAura
 */

namespace AIAura;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Classic product editor integration (not block product editor in phase 1).
 */
class Product {

	const DEFAULT_SKILL_SLUG = 'mo-ta-san-pham-seo';

	/**
	 * Registers product edit hooks when WooCommerce is active.
	 */
	public function boot() {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'edit_form_after_title', array( $this, 'render_toolbar_and_banner' ) );
		add_action( 'admin_footer', array( $this, 'render_modal' ) );
	}

	/**
	 * @param string $hook Admin hook suffix.
	 */
	public function enqueue( $hook ) {
		if ( ! $this->is_product_edit_screen() ) {
			return;
		}

		global $post;
		if ( ! $post instanceof WP_Post ) {
			return;
		}

		wp_enqueue_style(
			'aiaura-product-admin',
			AIAURA_URL . 'assets/product-admin.css',
			array(),
			AIAURA_VERSION
		);

		wp_enqueue_script(
			'aiaura-product-admin',
			AIAURA_URL . 'assets/product-admin.js',
			array( 'wp-api-fetch' ),
			AIAURA_VERSION,
			true
		);

		$row = Run_Repository::get_for_product( (int) $post->ID );
		$active_run = null;
		if ( is_array( $row ) && '' !== (string) $row['run_id'] ) {
			$active_run = array(
				'runId'  => (string) $row['run_id'],
				'status' => (string) $row['status'],
			);
		}

		$configured = Api_Client::from_settings()->is_configured();
		$settings_url = admin_url( 'admin.php?page=aiaura' );

		wp_localize_script(
			'aiaura-product-admin',
			'aiauraProduct',
			array(
				'restUrl'     => esc_url_raw( rest_url( 'aiaura/v1/' ) ),
				'nonce'       => wp_create_nonce( 'wp_rest' ),
				'productId'   => (int) $post->ID,
				'skillSlug'   => Settings::product_skill_slug(),
				'configured'  => $configured,
				'settingsUrl' => esc_url_raw( $settings_url ),
				'activeRun'   => $active_run,
				'strings'     => array(
					'btnContentAi'       => __( 'Content AI', 'aiaura' ),
					'modalTitle'         => __( 'Content AI — Mô tả & SEO sản phẩm', 'aiaura' ),
					'modalPreviewTitle'  => __( 'Content AI — Xem trước', 'aiaura' ),
					'destIntro'          => __( 'Sẽ tạo và cho bạn xem trước, rồi chọn điền vào:', 'aiaura' ),
					'toolbarHint'        => __( 'Tạo mô tả dài, mô tả ngắn, tiêu đề SEO và mô tả meta từ link tham khảo.', 'aiaura' ),
					'cancel'             => __( 'Huỷ', 'aiaura' ),
					'start'              => __( 'Tạo nội dung', 'aiaura' ),
					'running'            => __( 'Đang tạo nội dung…', 'aiaura' ),
					'preparing'          => __( 'Đang chuẩn bị nội dung', 'aiaura' ),
					'thinking'           => __( 'AI đang suy nghĩ', 'aiaura' ),
					'thinkingHint'       => __( 'Đang tạo nội dung theo yêu cầu của bạn.', 'aiaura' ),
					'queued'             => __( 'Yêu cầu đã được nhận, đang chờ xử lý…', 'aiaura' ),
					/* translators: 1: current step, 2: total steps. */
					'stepProgress'       => __( 'Đang xử lý bước %1$d / %2$d', 'aiaura' ),
					'backgroundHint'     => __( 'Bạn có thể ẩn cửa sổ để tiếp tục chỉnh sửa sản phẩm, rồi mở lại để xem kết quả.', 'aiaura' ),
					'hideBackground'     => __( 'Ẩn, chạy nền', 'aiaura' ),
					'applySelected'      => __( 'Điền đã chọn vào sản phẩm', 'aiaura' ),
					'regenerate'         => __( 'Tạo lại', 'aiaura' ),
					'previewHint'        => __( 'Chọn phần nào điền vào sản phẩm. Vẫn cần bấm Cập nhật trên Woo để lưu.', 'aiaura' ),
					'tabLong'            => __( 'Mô tả dài', 'aiaura' ),
					'tabShort'           => __( 'Mô tả ngắn', 'aiaura' ),
					'tabSeo'             => __( 'SEO', 'aiaura' ),
					'tabMeta'            => __( 'Nguồn & lưu ý', 'aiaura' ),
					'fill'               => __( 'Điền', 'aiaura' ),
					'fillSeo'            => __( 'Điền Yoast/Rank Math', 'aiaura' ),
					'noSeoPlugin'        => __( 'Không thấy plugin SEO — chỉ sao chép được.', 'aiaura' ),
					'sources'            => __( 'Nguồn đã đọc', 'aiaura' ),
					'warnings'           => __( 'Cảnh báo', 'aiaura' ),
					'bannerRunning'      => __( 'Content AI đang chạy cho sản phẩm này.', 'aiaura' ),
					'bannerReady'        => __( 'Content AI đã có kết quả — mở xem trước để điền vào sản phẩm.', 'aiaura' ),
					'bannerFailed'       => __( 'Lần chạy Content AI gần nhất thất bại.', 'aiaura' ),
					'bannerPreview'      => __( 'Xem trước', 'aiaura' ),
					'bannerDismiss'      => __( 'Bỏ run', 'aiaura' ),
					'notConfigured'      => __( 'Chưa kết nối AI Aura.', 'aiaura' ),
					'connect'            => __( 'Kết nối API', 'aiaura' ),
					'confirmOverwrite'   => __( 'Ghi đè run đang lưu cho sản phẩm này?', 'aiaura' ),
					'errorGeneric'       => __( 'Có lỗi xảy ra. Thử lại sau.', 'aiaura' ),
					'choose'             => __( 'Chọn một', 'aiaura' ),
					'retry'              => __( 'Thử lại', 'aiaura' ),
					'retrying'           => __( 'Kết nối tạm gián đoạn, đang thử lại…', 'aiaura' ),
					'runFailed'          => __( 'Lần chạy đã thất bại hoặc bị huỷ. Bạn có thể tạo lại hoặc bỏ run.', 'aiaura' ),
					'appliedReminder'    => __( 'Đã điền vào form. Bấm Cập nhật để lưu sản phẩm.', 'aiaura' ),
					'advanced'           => __( 'Nâng cao', 'aiaura' ),
					'addUrl'             => __( '+ Thêm link', 'aiaura' ),
					'extraLabel'         => __( 'Yêu cầu thêm', 'aiaura' ),
					'extraPlaceholder'   => __( 'Tối đa 500 ký tự', 'aiaura' ),
				),
			)
		);
	}

	/**
	 * Toolbar above the long description + resume banner.
	 *
	 * @param WP_Post $post Current product.
	 */
	public function render_toolbar_and_banner( $post ) {
		if ( ! $this->is_product_edit_screen() || ! $post instanceof WP_Post ) {
			return;
		}

		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}

		$configured = Api_Client::from_settings()->is_configured();
		$row        = Run_Repository::get_for_product( (int) $post->ID );
		$has_row    = is_array( $row ) && '' !== (string) $row['run_id'];

		if ( $has_row ) {
			$status = (string) $row['status'];
			$warn   = in_array( $status, array( 'failed', 'cancelled' ), true );
			printf(
				'<div id="aiaura-resume-banner" class="aiaura-notice-banner%1$s" role="status">',
				$warn ? ' aiaura-notice-banner--warn' : ''
			);
			echo '<div class="aiaura-notice-banner__text">';
			if ( 'succeeded' === $status ) {
				echo '<strong>' . esc_html__( 'Content AI', 'aiaura' ) . '</strong> ';
				echo esc_html__( 'đã có kết quả — mở xem trước để điền vào sản phẩm.', 'aiaura' );
			} elseif ( $warn ) {
				echo '<strong>' . esc_html__( 'Content AI', 'aiaura' ) . '</strong> ';
				echo esc_html__( 'lần chạy gần nhất không thành công.', 'aiaura' );
			} else {
				echo '<strong>' . esc_html__( 'Content AI', 'aiaura' ) . '</strong> ';
				echo esc_html__( 'đang chạy — bạn có thể mở lại để xem tiến độ hoặc kết quả.', 'aiaura' );
			}
			echo '</div>';
			echo '<div class="aiaura-notice-banner__actions">';
			printf(
				'<button type="button" class="button button-primary" id="aiaura-banner-preview">%s</button>',
				esc_html__( 'Xem trước', 'aiaura' )
			);
			printf(
				'<button type="button" class="button" id="aiaura-banner-dismiss">%s</button>',
				esc_html__( 'Bỏ run', 'aiaura' )
			);
			echo '</div></div>';
		}

		echo '<div class="aiaura-editor-toolbar" id="aiaura-content-ai-toolbar">';
		if ( $configured ) {
			printf(
				'<button type="button" class="button button-primary" id="aiaura-open-content-ai">%s</button>',
				esc_html__( 'Content AI', 'aiaura' )
			);
		} else {
			printf(
				'<button type="button" class="button button-primary" disabled>%s</button>',
				esc_html__( 'Content AI', 'aiaura' )
			);
		}

		echo '<p class="aiaura-editor-toolbar__hint">';
		echo esc_html__( 'Tạo mô tả dài, mô tả ngắn, tiêu đề SEO và mô tả meta từ link tham khảo (skill mô tả SEO).', 'aiaura' );
		echo '</p>';

		if ( ! $configured && current_user_can( 'manage_options' ) ) {
			printf(
				'<p class="aiaura-editor-toolbar__link"><a href="%1$s">%2$s</a></p>',
				esc_url( admin_url( 'admin.php?page=aiaura' ) ),
				esc_html__( 'Kết nối API key', 'aiaura' )
			);
		}

		echo '</div>';
	}

	/**
	 * Modal shell (states toggled in JS).
	 */
	public function render_modal() {
		if ( ! $this->is_product_edit_screen() ) {
			return;
		}
		?>
		<div id="aiaura-content-ai-root" class="aiaura-modal-root" hidden aria-hidden="true">
			<div class="aiaura-modal-overlay" id="aiaura-modal-overlay" tabindex="-1">
				<div class="aiaura-modal aiaura-modal--wide" role="dialog" aria-modal="true" aria-labelledby="aiaura-modal-title">
					<div class="aiaura-modal__head">
						<span id="aiaura-modal-title"><?php esc_html_e( 'Content AI — Mô tả & SEO sản phẩm', 'aiaura' ); ?></span>
						<button type="button" class="aiaura-modal__close" id="aiaura-modal-close" aria-label="<?php esc_attr_e( 'Đóng', 'aiaura' ); ?>">&times;</button>
					</div>
					<div class="aiaura-modal__body" id="aiaura-modal-body"></div>
					<div class="aiaura-modal__foot" id="aiaura-modal-foot"></div>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Long description HTML allowlist.
	 *
	 * @param string $html Raw HTML.
	 */
	public static function sanitize_html( $html ) {
		$allowed = array(
			'p'      => array(),
			'h2'     => array(),
			'h3'     => array(),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
			'strong' => array(),
			'em'     => array(),
		);

		return wp_kses( (string) $html, $allowed );
	}

	/**
	 * Short description allowlist (no headings).
	 *
	 * @param string $html Raw HTML.
	 */
	public static function sanitize_short_html( $html ) {
		$allowed = array(
			'p'      => array(),
			'ul'     => array(),
			'ol'     => array(),
			'li'     => array(),
			'strong' => array(),
			'em'     => array(),
		);

		return wp_kses( (string) $html, $allowed );
	}

	/**
	 * Only saved products on the classic edit screen.
	 */
	private function is_product_edit_screen() {
		if ( 'post.php' !== $GLOBALS['pagenow'] ) {
			return false;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || 'post' !== $screen->base || 'product' !== $screen->post_type ) {
			return false;
		}

		global $post;
		if ( ! $post instanceof WP_Post || $post->ID <= 0 ) {
			return false;
		}

		if ( in_array( $post->post_status, array( 'auto-draft' ), true ) ) {
			return false;
		}

		return true;
	}
}
