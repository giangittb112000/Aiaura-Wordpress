<?php
/**
 * Calls the AI Aura Public API. The API key stays in this process.
 *
 * Long skills return a run id from start_run(). The browser then polls
 * get_run() through the plugin REST proxy. This client never waits on a
 * finished article: each request is capped at 20 seconds.
 *
 * @package AIAura
 */

namespace AIAura;

defined( 'ABSPATH' ) || exit;

/**
 * HTTP wrapper around wp_remote_request.
 */
class Api_Client {

	const TIMEOUT_CAP = 20;

	/**
	 * Base URL without a trailing slash.
	 *
	 * @var string
	 */
	private $base_url;

	/**
	 * Bearer token. Never echo or log this value.
	 *
	 * @var string
	 */
	private $api_key;

	/**
	 * @param string $base_url Public API origin.
	 * @param string $api_key  Raw bearer token.
	 */
	public function __construct( $base_url, $api_key ) {
		$this->base_url = untrailingslashit( (string) $base_url );
		$this->api_key  = (string) $api_key;
	}

	/**
	 * Builds a client from the saved option.
	 */
	public static function from_settings() {
		$settings = get_option( AIAURA_OPTION, array() );
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$base_url = isset( $settings['api_base_url'] ) ? (string) $settings['api_base_url'] : '';
		$api_key  = isset( $settings['api_key'] ) ? (string) $settings['api_key'] : '';

		return new self( $base_url, $api_key );
	}

	/**
	 * Whether both URL and key are present and the URL is allowed.
	 */
	public function is_configured() {
		return self::is_allowed_base_url( $this->base_url ) && '' !== $this->api_key;
	}

	/**
	 * Https everywhere. Http is only for this machine, so local app/ can be used.
	 *
	 * @param string $url Origin, no path.
	 */
	public static function is_allowed_base_url( $url ) {
		$parts = wp_parse_url( (string) $url );
		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return false;
		}

		if ( ! empty( $parts['user'] ) || ! empty( $parts['pass'] ) || ! empty( $parts['query'] ) || ! empty( $parts['fragment'] ) ) {
			return false;
		}

		$path = isset( $parts['path'] ) ? (string) $parts['path'] : '';
		if ( '' !== $path && '/' !== $path ) {
			return false;
		}

		$scheme = strtolower( (string) $parts['scheme'] );
		$host   = strtolower( (string) $parts['host'] );

		if ( 'https' === $scheme ) {
			return true;
		}

		return 'http' === $scheme && in_array( $host, array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * GET /api/v1/skills
	 *
	 * @return array{ok: bool, status: int, data: array<mixed>|null, error: string}
	 */
	public function list_skills() {
		return $this->request( 'GET', '/api/v1/skills' );
	}

	/**
	 * POST /api/v1/skills/{slug}/runs
	 *
	 * The Public API is expected to return a run id and finish the work in
	 * the background. Call get_run() until that run is finished.
	 *
	 * @param string               $slug  Skill slug.
	 * @param array<string,string> $input Customer fields.
	 * @param string               $extra Extra instruction, at most 500 characters.
	 * @return array{ok: bool, status: int, data: array<mixed>|null, error: string}
	 */
	public function start_run( $slug, array $input, $extra = '' ) {
		if ( ! preg_match( '/^[a-z0-9_-]{1,64}$/', (string) $slug ) ) {
			return $this->fail( __( 'Mã skill không hợp lệ.', 'aiaura' ), 400 );
		}

		return $this->request(
			'POST',
			'/api/v1/skills/' . rawurlencode( (string) $slug ) . '/runs',
			array(
				'input' => $input,
				'extra' => (string) $extra,
			)
		);
	}

	/**
	 * GET /api/v1/runs/{id}
	 *
	 * @param string $id Run id from start_run().
	 * @return array{ok: bool, status: int, data: array<mixed>|null, error: string}
	 */
	public function get_run( $id ) {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,64}$/', (string) $id ) ) {
			return $this->fail( __( 'Mã lần chạy không hợp lệ.', 'aiaura' ), 400 );
		}

		return $this->request( 'GET', '/api/v1/runs/' . rawurlencode( (string) $id ) );
	}

	/**
	 * Sends one short request. Paths are chosen by this class, not by the browser.
	 *
	 * @param string                    $method GET or POST.
	 * @param string                    $path   Absolute path on the Public API.
	 * @param array<string,mixed>|null $body   JSON body.
	 * @return array{ok: bool, status: int, data: array<mixed>|null, error: string}
	 */
	private function request( $method, $path, $body = null ) {
		if ( ! $this->is_configured() ) {
			return $this->fail( __( 'Hãy lưu URL và API key trước.', 'aiaura' ), 400 );
		}

		$args = array(
			'method'  => $method,
			'timeout' => $this->timeout(),
			'headers' => array(
				'Authorization' => 'Bearer ' . $this->api_key,
				'Accept'        => 'application/json',
			),
		);

		if ( null !== $body ) {
			$encoded = wp_json_encode( $body );
			if ( ! is_string( $encoded ) ) {
				return $this->fail( __( 'Không gửi được dữ liệu.', 'aiaura' ), 400 );
			}
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $encoded;
		}

		$response = wp_remote_request( $this->base_url . $path, $args );
		if ( is_wp_error( $response ) ) {
			return $this->fail( $response->get_error_message(), 0 );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );

		if ( ! is_array( $data ) ) {
			if ( $status >= 200 && $status < 300 ) {
				return $this->fail( __( 'Máy chủ trả dữ liệu không đọc được.', 'aiaura' ), $status );
			}

			return $this->fail( __( 'Máy chủ AI Aura trả lỗi.', 'aiaura' ), $status );
		}

		if ( $status < 200 || $status >= 300 ) {
			$message = $this->upstream_message( $data );
			return $this->fail( $message, $status );
		}

		return array(
			'ok'     => true,
			'status' => $status,
			'data'   => $data,
			'error'  => '',
		);
	}

	/**
	 * Caps the timeout so a skill run cannot pin an admin request.
	 */
	private function timeout() {
		$timeout = (int) apply_filters( 'aiaura_http_timeout', 15 );
		return min( self::TIMEOUT_CAP, max( 5, $timeout ) );
	}

	/**
	 * @param array<mixed> $data Decoded error body.
	 */
	private function upstream_message( array $data ) {
		if ( isset( $data['message'] ) && is_string( $data['message'] ) && '' !== $data['message'] ) {
			return $data['message'];
		}

		if ( isset( $data['error'] ) && is_string( $data['error'] ) && '' !== $data['error'] ) {
			return $data['error'];
		}

		return __( 'Máy chủ AI Aura trả lỗi.', 'aiaura' );
	}

	/**
	 * @param string $message Safe to show to an admin.
	 * @param int    $status  HTTP status, or 0 when the request never completed.
	 * @return array{ok: bool, status: int, data: null, error: string}
	 */
	private function fail( $message, $status ) {
		$message = wp_strip_all_tags( (string) $message );
		if ( '' !== $this->api_key ) {
			$message = str_replace( $this->api_key, '***', $message );
		}
		if ( function_exists( 'mb_substr' ) ) {
			$message = mb_substr( $message, 0, 300 );
		} else {
			$message = substr( $message, 0, 300 );
		}

		return array(
			'ok'     => false,
			'status' => (int) $status,
			'data'   => null,
			'error'  => $message,
		);
	}
}
