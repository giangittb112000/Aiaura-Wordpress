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

		$parsed = $this->input_from( $request );
		if ( $parsed instanceof WP_Error ) {
			return $parsed;
		}

		$result = Api_Client::from_settings()->start_run(
			(string) $request['slug'],
			$parsed['input'],
			$parsed['extra']
		);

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

		$result = Api_Client::from_settings()->get_run( (string) $request['id'] );

		return $this->proxy( $result );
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

			$text = sanitize_textarea_field( (string) $value );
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
}
