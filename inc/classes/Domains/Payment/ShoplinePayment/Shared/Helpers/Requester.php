<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\RequestHeader;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\RedirectSettingsDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\ErrorCode;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Exceptions\RequestException;


/**
 * Requester 請求器
 * 用來發請求 & 格式化回應
 * 預先填好 Header
 *
 * @see https://docs.shoplinepayments.com/guide/session/
 *  */
final class Requester {

	private const API_VERSION = '/api/v1';

	private const TIMEOUT = 60;

	/** @var array<int, string> 寫入 log 前須遮罩的欄位（小寫比對；實際送出的 header / body 不受影響） */
	private const SECRET_KEYS = [ 'apikey', 'signkey', 'clientkey' ];

	/** @var int 遮罩後保留的尾碼數 */
	private const MASK_KEEP_TAIL = 4;

	/** @var array<int, ErrorCode> 對方系統或通路異常：請求可能已被處理，不能當成拒絕 */
	private const UNKNOWN_RESULT_CODES = [
		ErrorCode::E_1901,
		ErrorCode::E_1902,
		ErrorCode::E_1997,
		ErrorCode::E_1998,
		ErrorCode::E_1999,
		ErrorCode::E_2004,
		ErrorCode::E_4003,
		ErrorCode::E_4400,
		ErrorCode::E_4458,
		ErrorCode::E_SERVER_ERROR,
	];

	/** @var RedirectSettingsDTO 設定 */
	public RedirectSettingsDTO $settings;

	/**
	 * @var string 最近一次回應的原始 body
	 * 供需要「原樣轉傳」的欄位使用（例：內嵌式 nextAction，官方明示不可解析），
	 * 避免 json_decode(assoc) 再 encode 時把空物件 {} 變成 []
	 */
	public string $last_response_body = '';

	/** Constructor */
	public function __construct(
		private readonly AbstractPaymentGateway $gateway,
		private readonly \WC_Order $order
	) {
		$this->settings = RedirectSettingsDTO::instance();
		if (!$this->gateway->order) {
			$this->gateway->order = $this->order;
		}
	}

	/**
	 * 發送請求
	 *
	 *  @param string               $endpoint 端點
	 *  @param array<string, mixed> $request_body 請求參數
	 *  @param int|null             $timeout 逾時秒數，null 時使用預設值 self::TIMEOUT。
	 *                                       前台同步路徑（例如 order-received 導回查詢）必須傳入較短的
	 *                                       逾時，避免客戶盯著白畫面 60 秒。
	 *  @return array<string, mixed> Response Body
	 *  @throws RequestException 請求失敗（$is_unknown 區分明確拒絕與結果不明）
	 *  @throws \Exception 請求參數無法編碼
	 */
	public function post( string $endpoint, array $request_body = [], ?int $timeout = null ): array {
		$api_url = $this->get_endpoint( $endpoint );

		$request_header = RequestHeader::create( $this->order )->to_array();

		$json_body = \wp_json_encode( $request_body );
		if (!\is_string($json_body)) {
			throw new \Exception('Failed to encode request body');
		}
		$response = \wp_remote_post(
			$api_url,
			[
				'body'     => $json_body,
				'headers'  => $request_header,
				'blocking' => true,
				'timeout'  => $timeout ?? self::TIMEOUT,
			]
			);

		if ( \is_wp_error( $response ) ) {
			throw new RequestException( $response->get_error_message(), 0, ! self::is_never_sent( $response ) );
		}

		$this->last_response_body = \wp_remote_retrieve_body( $response );

		$http_code = (int) \wp_remote_retrieve_response_code( $response );
		/** @var array<string, mixed>|array{code: int, msg: string}|null $response_body */
		$response_body = \json_decode( $this->last_response_body, true );
		// LOG 記錄
		$this->gateway->logger(
				"{$this->gateway->title} {$endpoint} 請求參數 #{$this->order->get_id()}",
				'info',
				self::mask_secrets(
					[
						'api_url'        => $api_url,
						'request_header' => $request_header,
						'request_body'   => $request_body,
					]
				),
				);

		if ( ! \is_array( $response_body ) ) {
			$this->gateway->logger( "❌ {$this->gateway->title} {$endpoint} 回應無法解析 #{$this->order->get_id()}（HTTP {$http_code}）", 'error' );
			throw new RequestException( "SHOPLINE Payments 回應無法解析（HTTP {$http_code}）", 0, true );
		}

		if ( isset( $response_body['code'] ) ) {
			$error = ErrorCode::tryFrom( (string) $response_body['code'] );
			$this->gateway->logger(
				"❌ {$this->gateway->title} {$endpoint} 請求失敗 #{$this->order->get_id()}",
				'error',
				$error ? [
					'code' => $error->value,
					'msg'  => $error->label(),
				] : self::mask_secrets( $response_body )
				);

			throw new RequestException(
				(string) ( $error ? $error->label() : ( $response_body['msg'] ?? $response_body['code'] ) ),
				(int) ( $error ? $error->value : $response_body['code'] ),
				$error ? \in_array( $error, self::UNKNOWN_RESULT_CODES, true ) : $http_code >= 500
			);
		}

		$this->gateway->logger(
				"✅ {$this->gateway->title} {$endpoint} 發送請求成功 #{$this->order->get_id()}",
				'info',
				self::mask_secrets( $response_body )
				);

		return $response_body;
	}

	/**
	 * 請求確定沒有送到對方（被 WordPress 擋下、查不到網域或連線被拒）
	 *
	 * @param \WP_Error $error 連線錯誤
	 * @return bool
	 */
	private static function is_never_sent( \WP_Error $error ): bool {
		return 'http_request_not_executed' === $error->get_error_code() || 1 === \preg_match( '/cURL error (5|6|7):/', $error->get_error_message() );
	}

	/**
	 * 遮罩 log 內容中的密鑰（apiKey / signKey / clientKey，鍵名不分大小寫、遞迴），只留後 4 碼
	 *
	 * WC log 可被有 WooCommerce 狀態頁權限的人讀取，商店密鑰不可完整寫入（P8 fix #2）。
	 *
	 * @param array<mixed> $data 要寫進 log 的資料
	 * @return array<mixed> 遮罩後的副本
	 */
	public static function mask_secrets( array $data ): array {
		foreach ( $data as $key => $value ) {
			if ( \is_array( $value ) ) {
				$data[ $key ] = self::mask_secrets( $value );
				continue;
			}

			if ( \is_string( $key ) && \in_array( \strtolower( $key ), self::SECRET_KEYS, true ) && \is_scalar( $value ) ) {
				$data[ $key ] = self::mask_value( (string) $value );
			}
		}

		return $data;
	}

	/**
	 * 單一密鑰遮罩：長度 ≤ 8 全遮（避免短值被反推），其餘保留後 4 碼
	 *
	 * @param string $value 密鑰
	 * @return string
	 */
	private static function mask_value( string $value ): string {
		if ( '' === $value ) {
			return '';
		}

		if ( \strlen( $value ) <= self::MASK_KEEP_TAIL * 2 ) {
			return '****';
		}

		return '****' . \substr( $value, -self::MASK_KEEP_TAIL );
	}

	/** 取得 API 端點 @param string $endpoint 端點 /trade/payment/create @return string 端點 */
	public function get_endpoint( string $endpoint ): string {
		return $this->settings->apiUrl . self::API_VERSION . $endpoint;
	}
}
