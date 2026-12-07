<?php
/**
 * REST routes the browser calls. The API key is added on the server.
 *
 * A long skill is two calls: POST a run, then GET that run until it finishes.
 * Neither call waits for the skill itself.
 *
 * @package AIAura
 */

namespace AIAura;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Proxy in front of the Public API.
 */
class Rest {

	const MAX_FIELDS = 30;
	const MAX_VALUE  = 20000;
	const MAX_EXTRA  = 500;

	/**
	 * Registers routes.
	 */
	public function boot() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
	}

	/**
	 * Route table.
	 */
	public function routes() {
		register_rest_route(
			'aiaura/v1',
			'/connection',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'connection' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			'aiaura/v1',
			'/products/(?P<product_id>\d+)/content-run',
			array(
				array(
					'methods'             => 'GET',
					'callback'            => array( $this, 'get_content_run' ),
					'permission_callback' => array( $this, 'can_use_skills' ),
				),
				array(
					'methods'             => 'DELETE',
					'callback'            => array( $this, 'delete_content_run' ),
					'permission_callback' => array( $this, 'can_use_skills' ),
				),
			)
		);

		register_rest_route(
			'aiaura/v1',
			'/skills/(?P<slug>[a-z0-9_-]{1,64})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_skill' ),
				'permission_callback' => array( $this, 'can_use_skills' ),
			)
		);

		register_rest_route(
			'aiaura/v1',
			'/skills/(?P<slug>[a-z0-9_-]{1,64})/runs',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'start_run' ),
				'permission_callback' => array( $this, 'can_use_skills' ),
			)
		);

		register_rest_route(
			'aiaura/v1',
			'/runs/(?P<id>[A-Za-z0-9_-]{1,64})',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_run' ),
				'permission_callback' => array( $this, 'can_use_skills' ),
			)
		);

		register_rest_route(
			'aiaura/v1',
			'/product/sanitize-html',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'sanitize_html' ),
				'permission_callback' => array( $this, 'can_use_skills' ),
			)
		);
	}

	/**
	 * Settings and the connection test.
	 */
	public function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Shop managers run skills on products. Administrators can too.
	 */
	public function can_use_skills() {
		return current_user_can( 'manage_options' ) || current_user_can( 'edit_products' );
	}

	/**
	 * Calls GET /api/v1/skills to verify the API key.
	 *
	 * Accepts optional JSON `api_base_url` and `api_key` to test before saving.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function connection( WP_REST_Request $request ) {
		if ( ! $this->can_manage() ) {
			return $this->forbidden();
		}

		$client = $this->client_for_connection( $request );
		if ( $client instanceof WP_Error ) {
			return $client;
		}

		$result = $client->list_skills();
		if ( ! $result['ok'] ) {
			return new WP_REST_Response(
				array(
					'ok'      => false,
					'message' => $this->connection_error_message( $result ),
				),
				$this->http_status( $result['status'] )
			);
		}

		$skills = isset( $result['data']['data'] ) && is_array( $result['data']['data'] ) ? $result['data']['data'] : array();

		return new WP_REST_Response(
			array(
				'ok'          => true,
				'message'     => sprintf(
					/* translators: %d: number of enabled skills */
					__( 'Kết nối được. Có %d skill đang bật.', 'aiaura' ),
					count( $skills )
				),
				'skill_count' => count( $skills ),
			),
			200
		);
	}

	/**
	 * Saved settings, or a one-off key from the settings form.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Api_Client|WP_Error
	 */
	private function client_for_connection( WP_REST_Request $request ) {
		$params     = $request->get_json_params();
		$connection = Settings::resolve_connection( is_array( $params ) ? $params : array(), Settings::saved_connection() );
		if ( is_wp_error( $connection ) ) {
			return $connection;
		}

		if ( '' === $connection['api_key'] ) {
			return new WP_Error(
				'aiaura_key',
				__( 'Hãy dán API key hoặc lưu key trước khi kiểm tra.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}

		return new Api_Client( $connection['api_base_url'], $connection['api_key'] );
	}

	/**
	 * @param array{ok: bool, status: int, data: array<mixed>|null, error: string} $result Client result.
	 */
	private function connection_error_message( array $result ) {
		$status = (int) $result['status'];
		if ( 401 === $status ) {
			return __( 'API key sai, đã bị thu hồi, hoặc tài khoản bị khoá. Tạo key mới trên aiaura.click.', 'aiaura' );
		}
		if ( 0 === $status ) {
			return $result['error'];
		}

		return $result['error'];
	}

	/**
	 * Starts a run and returns the Public API payload, which should include a run id.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function start_run( WP_REST_Request $request ) {
		if ( ! $this->can_use_skills() ) {
			return $this->forbidden();
		}

		$slug = (string) $request['slug'];
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}

		$product_id = isset( $params['product_id'] ) ? (int) $params['product_id'] : 0;
		if ( $product_id > 0 ) {
			$guard = $this->guard_product( $product_id );
			if ( $guard instanceof WP_Error ) {
				return $guard;
			}
			if ( $slug !== Settings::product_skill_slug() ) {
				return new WP_Error(
					'aiaura_slug',
					__( 'Skill không khớp cài đặt sản phẩm.', 'aiaura' ),
					array( 'status' => 403 )
				);
			}
		}

		$parsed = $this->input_from( $request );
		if ( $parsed instanceof WP_Error ) {
			return $parsed;
		}

		$idempotency = $request->get_header( 'idempotency-key' );
		if ( ! is_string( $idempotency ) || '' === trim( $idempotency ) ) {
			$idempotency = '';
		} else {
			$idempotency = substr( sanitize_text_field( $idempotency ), 0, 100 );
		}

		$result = Api_Client::from_settings()->start_run(
			$slug,
			$parsed['input'],
			$parsed['extra'],
			$idempotency
		);

		if ( $result['ok'] && $product_id > 0 ) {
			$payload = $this->unwrap_api_payload( $result['data'] );
			$run_id  = $this->run_id_from_payload( $payload );
			$status  = $this->status_from_payload( $payload, 'queued' );
			if ( '' === $run_id ) {
				return new WP_Error( 'aiaura_run_response', __( 'Máy chủ không trả mã lần chạy hợp lệ. Hãy thử lại cùng yêu cầu.', 'aiaura' ), array( 'status' => 502 ) );
			}
			$saved = Run_Repository::replace_for_product(
				$product_id,
				array(
					'skill_slug'      => $slug,
					'run_id'          => $run_id,
					'idempotency_key' => $idempotency,
					'status'          => $status,
				)
			);
			if ( ! $saved ) {
				return new WP_Error( 'aiaura_run_save', __( 'Đã nhận lần chạy nhưng chưa lưu được vào sản phẩm. Thử lại cùng yêu cầu để khôi phục.', 'aiaura' ), array( 'status' => 503 ) );
			}
		}

		return $this->proxy( $result );
	}

	/**
	 * Reads one run. The product screen will call this until the run finishes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_run( WP_REST_Request $request ) {
		if ( ! $this->can_use_skills() ) {
			return $this->forbidden();
		}

		$run_id     = (string) $request['id'];
		$product_id = (int) $request->get_param( 'product_id' );

		if ( $product_id > 0 ) {
			$guard = $this->guard_product( $product_id );
			if ( $guard instanceof WP_Error ) {
				return $guard;
			}

			$row = Run_Repository::get_for_product( $product_id );
			if ( ! is_array( $row ) || (string) $row['run_id'] !== $run_id ) {
				return new WP_Error(
					'aiaura_run',
					__( 'Run không khớp sản phẩm này.', 'aiaura' ),
					array( 'status' => 403 )
				);
			}
		}

		$result = Api_Client::from_settings()->get_run( $run_id );

		if ( $result['ok'] && $product_id > 0 ) {
			$payload = $this->unwrap_api_payload( $result['data'] );
			$status  = $this->status_from_payload( $payload, '' );
			if ( '' !== $status ) {
				if ( ! Run_Repository::update_status( $product_id, $status, $run_id ) ) {
					return new WP_Error( 'aiaura_run_save', __( 'Chưa lưu được trạng thái lần chạy. Hãy thử lại.', 'aiaura' ), array( 'status' => 503 ) );
				}
			}
		}

		return $this->proxy( $result );
	}

	/**
	 * Returns the active Content AI row for a product, or null.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_content_run( WP_REST_Request $request ) {
		if ( ! $this->can_use_skills() ) {
			return $this->forbidden();
		}

		$product_id = (int) $request['product_id'];
		$guard      = $this->guard_product( $product_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		$row = Run_Repository::get_for_product( $product_id );

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => '',
				'data'    => $row,
			),
			200
		);
	}

	/**
	 * Drops the stored run pointer (does not cancel upstream).
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_content_run( WP_REST_Request $request ) {
		if ( ! $this->can_use_skills() ) {
			return $this->forbidden();
		}

		$product_id = (int) $request['product_id'];
		$guard      = $this->guard_product( $product_id );
		if ( $guard instanceof WP_Error ) {
			return $guard;
		}

		if ( ! Run_Repository::delete_for_product( $product_id, (string) $request->get_param( 'run_id' ) ) ) {
			return new WP_Error( 'aiaura_run_delete', __( 'Chưa bỏ được run đã lưu. Hãy thử lại.', 'aiaura' ), array( 'status' => 503 ) );
		}

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => __( 'Đã bỏ run đã lưu.', 'aiaura' ),
				'data'    => null,
			),
			200
		);
	}

	/**
	 * Proxies skill metadata for the modal form.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_skill( WP_REST_Request $request ) {
		if ( ! $this->can_use_skills() ) {
			return $this->forbidden();
		}

		$result = Api_Client::from_settings()->get_skill( (string) $request['slug'] );

		return $this->proxy( $result );
	}

	/**
	 * Sanitizes HTML before filling classic editors.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function sanitize_html( WP_REST_Request $request ) {
		if ( ! $this->can_use_skills() ) {
			return $this->forbidden();
		}

		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}

		$html    = isset( $params['html'] ) ? (string) $params['html'] : '';
		$context = isset( $params['context'] ) ? (string) $params['context'] : 'long';

		if ( 'short' === $context ) {
			$clean = Product::sanitize_short_html( $html );
		} else {
			$clean = Product::sanitize_html( $html );
		}

		return new WP_REST_Response(
			array(
				'ok'      => true,
				'message' => '',
				'data'    => array( 'html' => $clean ),
			),
			200
		);
	}

	/**
	 * @param WP_REST_Request $request Request.
	 * @return array{input: array<string,string>, extra: string}|WP_Error
	 */
	private function input_from( WP_REST_Request $request ) {
		$params = $request->get_json_params();
		if ( ! is_array( $params ) ) {
			$params = array();
		}

		$raw_input = isset( $params['input'] ) ? $params['input'] : array();
		if ( ! is_array( $raw_input ) ) {
			return new WP_Error(
				'aiaura_input',
				__( 'Dữ liệu gửi lên phải là danh sách trường.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}

		if ( count( $raw_input ) > self::MAX_FIELDS ) {
			return new WP_Error(
				'aiaura_input',
				__( 'Quá nhiều trường.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}

		$input = array();
		foreach ( $raw_input as $name => $value ) {
			$key = (string) $name;
			if ( ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $key ) || ! is_scalar( $value ) ) {
				return new WP_Error(
					'aiaura_input',
					__( 'Có trường không hợp lệ.', 'aiaura' ),
					array( 'status' => 400 )
				);
			}

			if ( $this->is_url_field( $key ) ) {
				$text = esc_url_raw( (string) $value );
				if ( '' === $text && '' !== trim( (string) $value ) ) {
					return new WP_Error(
						'aiaura_input',
						__( 'Một link không hợp lệ.', 'aiaura' ),
						array( 'status' => 400 )
					);
				}
			} else {
				$text = sanitize_textarea_field( (string) $value );
			}
			if ( $this->text_length( $text ) > self::MAX_VALUE ) {
				return new WP_Error(
					'aiaura_input',
					__( 'Một trường quá dài.', 'aiaura' ),
					array( 'status' => 400 )
				);
			}
			$input[ $key ] = $text;
		}

		$extra = isset( $params['extra'] ) ? sanitize_textarea_field( (string) $params['extra'] ) : '';
		if ( $this->text_length( $extra ) > self::MAX_EXTRA ) {
			return new WP_Error(
				'aiaura_extra',
				__( 'Yêu cầu thêm tối đa 500 ký tự.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}

		return array(
			'input' => $input,
			'extra' => $extra,
		);
	}

	/**
	 * @param array{ok: bool, status: int, data: array<mixed>|null, error: string} $result Client result.
	 */
	private function proxy( array $result ) {
		return new WP_REST_Response(
			array(
				'ok'      => $result['ok'],
				'status'  => $result['ok'] ? 200 : $this->http_status( $result['status'] ),
				'message' => $result['error'],
				'data'    => $result['ok'] ? $result['data'] : null,
			),
			$result['ok'] ? 200 : $this->http_status( $result['status'] )
		);
	}

	/**
	 * Character length, so a Vietnamese field is not cut short by byte size.
	 *
	 * @param string $text Text.
	 */
	private function text_length( $text ) {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text, 'UTF-8' );
		}

		return strlen( $text );
	}

	/**
	 * @param int $status Upstream status, or 0 on a transport failure.
	 */
	private function http_status( $status ) {
		$status = (int) $status;
		if ( $status >= 400 && $status <= 599 ) {
			return $status;
		}

		return 502;
	}

	/**
	 * @return WP_Error
	 */
	private function forbidden() {
		return new WP_Error(
			'aiaura_forbidden',
			__( 'Bạn không có quyền làm việc này.', 'aiaura' ),
			array( 'status' => 403 )
		);
	}

	/**
	 * @param int $product_id Product post ID.
	 * @return true|WP_Error
	 */
	private function guard_product( $product_id ) {
		$product_id = (int) $product_id;
		if ( $product_id <= 0 ) {
			return new WP_Error(
				'aiaura_product',
				__( 'Sản phẩm không hợp lệ.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}

		if ( 'product' !== get_post_type( $product_id ) ) {
			return new WP_Error(
				'aiaura_product',
				__( 'Bài viết này không phải sản phẩm.', 'aiaura' ),
				array( 'status' => 400 )
			);
		}

		if ( ! current_user_can( 'edit_post', $product_id ) ) {
			return $this->forbidden();
		}

		return true;
	}

	/**
	 * @param string $key Field name.
	 */
	private function is_url_field( $key ) {
		if ( preg_match( '/^source_url(_\d+)?$/', $key ) ) {
			return true;
		}

		return (bool) preg_match( '/_url$/', $key );
	}

	/**
	 * @param array<mixed>|null $data Decoded Public API body.
	 * @return array<mixed>|null
	 */
	private function unwrap_api_payload( $data ) {
		if ( ! is_array( $data ) ) {
			return null;
		}

		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			return $data['data'];
		}

		return $data;
	}

	/**
	 * @param array<mixed>|null $payload Run object.
	 */
	private function run_id_from_payload( $payload ) {
		if ( ! is_array( $payload ) ) {
			return '';
		}

		if ( isset( $payload['id'] ) ) {
			return substr( (string) $payload['id'], 0, 64 );
		}

		if ( isset( $payload['run_id'] ) ) {
			return substr( (string) $payload['run_id'], 0, 64 );
		}

		return '';
	}

	/**
	 * @param array<mixed>|null $payload Run object.
	 * @param string            $fallback When status missing.
	 */
	private function status_from_payload( $payload, $fallback ) {
		if ( ! is_array( $payload ) || ! isset( $payload['status'] ) ) {
			return $fallback;
		}

		return substr( (string) $payload['status'], 0, 20 );
	}
}
