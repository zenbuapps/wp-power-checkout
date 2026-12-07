<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Http;

use J7\PowerCheckout\Domains\Payment\Payuni\DTOs\PayuniSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniCrypto;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Enums\ChargeOutcome;
use J7\PowerCheckout\Plugin;

/**
 * PAYUNi 信用卡幕後授權（/api/credit，以 CreditHash 續扣）+ 信用卡 Token 查詢（/api/credit_bind/query）
 *
 * - 外層信封 MerID / Version / EncryptInfo / HashInfo（form-urlencoded，Header User-Agent: payuni），
 *   加解密沿用 PayuniCrypto（AES-256-GCM + SHA256 HashInfo），憑證沿用 payuni_upp 設定。
 * - /api/credit 不走 3D（背景排程沒有持卡人在場）。商店須向 PAYUNi 申請開通幕後授權並綁定伺服器 IP。
 * - 回應一律先驗 HashInfo 再解密；驗章失敗 / 連線失敗 / 逾時都視為「結果未知」，交給交易查詢對帳，
 *   絕不當成扣款失敗（否則 PAYUNi 其實扣到錢、網站卻讓顧客再付一次）。
 * - log 不寫卡片相關欄位（CreditHash 可直接拿來續扣，一律遮蔽）。
 */
final class CreditApiClient {

	/** @var string 信用卡幕後路徑 */
	private const CREDIT_PATH = '/api/credit';

	/** @var string 信用卡 Token 查詢路徑 */
	private const BIND_QUERY_PATH = '/api/credit_bind/query';

	/**
	 * @var string 信用卡幕後 Version
	 *
	 * 與 woomp 正式環境長期使用的版本相同；1.3 只多了優惠券欄位，續扣用不到。
	 */
	private const CREDIT_VERSION = '1.0';

	/** @var string Token 查詢 Version */
	private const BIND_QUERY_VERSION = '1.0';

	/** @var int 逾時秒數 */
	private const TIMEOUT = 60;

	/** @var array<int, string> log 時要遮蔽的欄位 */
	private const MASK_KEYS = [ 'CreditHash', 'CardNo', 'CardExp', 'CVC', 'Card6No' ];

	/** @var PayuniSettingsDTO 設定 */
	private readonly PayuniSettingsDTO $settings;

	/** Constructor */
	public function __construct() {
		$this->settings = PayuniSettingsDTO::instance();
	}

	/**
	 * 以 CreditHash 幕後授權（續扣）
	 *
	 * @param array<string, mixed> $inner 內層明文（MerID 由本方法補上）
	 * @return array{outcome: ChargeOutcome, data: array<string, mixed>, message: string}
	 */
	public function charge( array $inner ): array {
		$inner['MerID'] = $this->settings->merchant_id;

		try {
			$body = $this->post( self::CREDIT_PATH, self::CREDIT_VERSION, $inner );
		} catch ( \Throwable $e ) {
			return [
				'outcome' => ChargeOutcome::UNKNOWN,
				'data'    => [],
				'message' => $e->getMessage(),
			];
		}

		return $this->parse_charge_response( $body );
	}

	/**
	 * 解析幕後授權回應（拆出供測試）
	 *
	 * @param string $body 原始回應
	 * @return array{outcome: ChargeOutcome, data: array<string, mixed>, message: string}
	 */
	public function parse_charge_response( string $body ): array {
		$outer = \json_decode( \trim( $body ), true );
		if ( ! \is_array( $outer ) ) {
			return [
				'outcome' => ChargeOutcome::UNKNOWN,
				'data'    => [],
				'message' => 'PAYUNi 幕後授權回應不是 JSON',
			];
		}

		$encrypt_info = \is_string( $outer['EncryptInfo'] ?? null ) ? $outer['EncryptInfo'] : '';
		$hash_info    = \is_string( $outer['HashInfo'] ?? null ) ? $outer['HashInfo'] : '';
		$outer_status = \is_scalar( $outer['Status'] ?? null ) ? (string) $outer['Status'] : '';

		if ( '' === $encrypt_info ) {
			// 沒有加密內容：無法確認是否扣款。外層明確報錯（例如參數錯誤、未開通）且沒有交易內容 → 失敗；其他 → 未知
			$message = \is_scalar( $outer['Message'] ?? null ) ? (string) $outer['Message'] : '';
			if ( '' !== $outer_status && 'SUCCESS' !== $outer_status && 'UNKNOWN' !== $outer_status ) {
				return [
					'outcome' => ChargeOutcome::FAILED,
					'data'    => [
						'Status'  => $outer_status,
						'Message' => $message,
					],
					'message' => "{$outer_status} {$message}",
				];
			}
			return [
				'outcome' => ChargeOutcome::UNKNOWN,
				'data'    => [],
				'message' => 'PAYUNi 幕後授權回應缺少 EncryptInfo',
			];
		}

		$crypto = new PayuniCrypto( $this->settings->hash_key, $this->settings->hash_iv );
		if ( ! $crypto->verify_hash( $encrypt_info, $hash_info ) ) {
			return [
				'outcome' => ChargeOutcome::UNKNOWN,
				'data'    => [],
				'message' => 'PAYUNi 幕後授權回應 HashInfo 驗章失敗',
			];
		}

		try {
			$inner = $crypto->decrypt( $encrypt_info );
		} catch ( \Throwable $e ) {
			return [
				'outcome' => ChargeOutcome::UNKNOWN,
				'data'    => [],
				'message' => 'PAYUNi 幕後授權回應解密失敗',
			];
		}

		$data = [];
		foreach ( $inner as $key => $value ) {
			$data[ (string) $key ] = $value;
		}

		Plugin::logger( 'PAYUNi 定期定額幕後授權回應', 'info', [ 'result' => self::mask( $data ) ] );

		$status  = \is_scalar( $data['Status'] ?? null ) ? (string) $data['Status'] : $outer_status;
		$message = \is_scalar( $data['Message'] ?? null ) ? (string) $data['Message'] : '';

		$outcome = match ( true ) {
			'SUCCESS' === $status => ChargeOutcome::SUCCESS,
			'UNKNOWN' === $status, '' === $status => ChargeOutcome::UNKNOWN,
			default => ChargeOutcome::FAILED,
		};

		return [
			'outcome' => $outcome,
			'data'    => $data,
			'message' => \trim( "{$status} {$message}" ),
		];
	}

	/**
	 * 以 CreditHash 查詢綁定資料（唯讀），回傳正常狀態的那一筆
	 *
	 * @param string $credit_hash CreditHash
	 * @return array<string, mixed>|null 找不到 / 查詢失敗回 null
	 */
	public function query_bind( string $credit_hash ): ?array {
		if ( '' === $credit_hash ) {
			return null;
		}

		try {
			$body  = $this->post(
				self::BIND_QUERY_PATH,
				self::BIND_QUERY_VERSION,
				[
					'MerID'      => $this->settings->merchant_id,
					'CreditHash' => $credit_hash,
					'Timestamp'  => \time(),
				]
			);
			$outer = \json_decode( \trim( $body ), true );
			if ( ! \is_array( $outer ) ) {
				return null;
			}
			$encrypt_info = \is_string( $outer['EncryptInfo'] ?? null ) ? $outer['EncryptInfo'] : '';
			$crypto       = new PayuniCrypto( $this->settings->hash_key, $this->settings->hash_iv );
			if ( '' === $encrypt_info || ! $crypto->verify_hash( $encrypt_info, \is_string( $outer['HashInfo'] ?? null ) ? $outer['HashInfo'] : '' ) ) {
				return null;
			}
			return self::pick_bind_row( $crypto->decrypt( $encrypt_info ), $credit_hash );
		} catch ( \Throwable $e ) {
			Plugin::logger( 'PAYUNi 信用卡 Token 查詢失敗', 'warning', [ 'error' => $e->getMessage() ] );
			return null;
		}
	}

	/**
	 * 從 Token 查詢結果挑出對應 CreditHash 的那一筆（Result 可能是陣列、物件或扁平欄位）
	 *
	 * @param array<mixed> $inner       解密後內層
	 * @param string       $credit_hash CreditHash
	 * @return array<string, mixed>|null
	 */
	public static function pick_bind_row( array $inner, string $credit_hash ): ?array {
		$rows = [];
		if ( isset( $inner['Result'] ) && \is_array( $inner['Result'] ) ) {
			$result = $inner['Result'];
			$rows   = \array_is_list( $result ) ? $result : [ $result ];
		} else {
			$rows = [ $inner ];
		}

		foreach ( $rows as $row ) {
			if ( ! \is_array( $row ) ) {
				continue;
			}
			$hash = \is_scalar( $row['CreditHash'] ?? null ) ? (string) $row['CreditHash'] : '';
			if ( '' !== $hash && ! \hash_equals( $credit_hash, $hash ) ) {
				continue;
			}
			$normalized = [];
			foreach ( $row as $key => $value ) {
				$normalized[ (string) $key ] = $value;
			}
			return $normalized;
		}

		return null;
	}

	/**
	 * 加密並 POST，回傳原始 body
	 *
	 * @param string               $path    API 路徑
	 * @param string               $version Version
	 * @param array<string, mixed> $inner   內層明文
	 * @return string
	 * @throws \RuntimeException 連線失敗 / HTTP 5xx
	 */
	private function post( string $path, string $version, array $inner ): string {
		$crypto       = new PayuniCrypto( $this->settings->hash_key, $this->settings->hash_iv );
		$encrypt_info = $crypto->encrypt( $inner );

		$endpoint = $this->get_host() . $path;
		Plugin::logger(
			'PAYUNi 定期定額 API 請求',
			'info',
			[
				'endpoint' => $endpoint,
				'params'   => self::mask( $inner ),
			]
			);

		$response = \wp_remote_post(
			$endpoint,
			[
				'body'     => [
					'MerID'       => $this->settings->merchant_id,
					'Version'     => $version,
					'EncryptInfo' => $encrypt_info,
					'HashInfo'    => $crypto->hash_info( $encrypt_info ),
				],
				'headers'  => [ 'User-Agent' => 'payuni' ],
				'blocking' => true,
				'timeout'  => self::TIMEOUT,
			]
		);

		if ( \is_wp_error( $response ) ) {
			throw new \RuntimeException( 'PAYUNi 連線失敗：' . $response->get_error_message() );
		}

		$code = (int) \wp_remote_retrieve_response_code( $response );
		if ( $code >= 500 ) {
			throw new \RuntimeException( "PAYUNi 回應 HTTP {$code}" );
		}

		return (string) \wp_remote_retrieve_body( $response );
	}

	/** @return string API host（依 payuni_upp 測試 / 正式模式） */
	private function get_host(): string {
		return (string) \wp_parse_url( $this->settings->api_url, PHP_URL_SCHEME )
		. '://'
		. (string) \wp_parse_url( $this->settings->api_url, PHP_URL_HOST );
	}

	/**
	 * 遮蔽敏感欄位（只留末 4 碼）
	 *
	 * @param array<string, mixed> $data 資料
	 * @return array<string, mixed>
	 */
	public static function mask( array $data ): array {
		foreach ( self::MASK_KEYS as $key ) {
			if ( isset( $data[ $key ] ) && \is_scalar( $data[ $key ] ) ) {
				$value        = (string) $data[ $key ];
				$data[ $key ] = \strlen( $value ) > 4 ? \str_repeat( '*', 8 ) . \substr( $value, -4 ) : '****';
			}
		}
		return $data;
	}
}
