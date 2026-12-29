<?php
/**
 * PayNow（立吉富，REST API 體系 1）REST API client
 *
 * 四合一 client：對應 UNi Embed 的 TokenGetClient + MerchantTradeClient + UniDoActionClient +
 * UniQueryTradeClient 四個 client 的合併（PayNow 體系 1 為標準 REST，無對稱加密 / 三層握手，
 * 故得以單一 client 統包 PaymentIntent / Refund 全部端點）。
 *
 * Cycle 2：create_payment_intent / retrieve_payment_intent；
 * Cycle 4：refund（POST /payment-intents/:id/refunds）/ retrieve_refund（GET /refunds/:uuid）補上。
 *
 * 認證：Authorization: Bearer {PrivateKey}（payment-rest-api.md §1）。
 *   ⚠️ Bearer 一律用 PrivateKey（後端機密），非 PublicKey。
 *
 * 退款 / 補查 mock filter（測試以 named filter 攔截 HTTP，避免打真實 PayNow）：
 *   - `paynow_mock_refund_response`                  → refund() 回傳此外層 envelope（內取 result）
 *   - `paynow_mock_retrieve_refund_response`         → retrieve_refund() 回傳此外層 envelope
 *   - `paynow_mock_retrieve_payment_intent_response` → retrieve_payment_intent() 回傳此外層 envelope
 *   - `paynow_mock_refund_exception` (bool true)     → refund() 拋 RuntimeException
 *   - `paynow_mock_retrieve_exception` (bool true)   → retrieve_* 拋 RuntimeException
 *   未掛 filter 時一律走真實 request()（Cycle 2 既有 pre_http_request mock 不受影響）。
 *
 * 環境（concepts.md §10）：
 *   - sandbox → https://sandboxapi.paynow.com.tw
 *   - prod    → https://api.paynow.com.tw
 *   依建構子 $is_sandbox 切換（SettingsDTO mode='test' → true）。
 *
 * 統一回應守衛（request()，對齊 php-examples.md §1 turnkey；守衛順序為資安關鍵）：
 *   1) wp_remote_request → WP_Error → throw RuntimeException（連線層失敗）
 *   2) POST 收到轉址（3xx）→ 不跟隨，throw 且 uncertain=true（PayNow 可能已處理）
 *   3) body 非合法 JSON（json_decode 非陣列）→ throw RuntimeException（含空字串 / HTML 錯誤頁）
 *   4) 外層 type≠'success' 且 status≠200 → throw RuntimeException（業務層失敗）
 *   5) 通過 → 回完整 $data（呼叫端取 $data['result']）
 *
 * @see specs/open-issue/paynow-implementation-plan.md §Phase 06 步驟 13
 * @see .claude/skills/paynow/references/php-examples.md §1 PaynowRestClient（turnkey）
 * @see .claude/skills/paynow/references/payment-rest-api.md §4 PaymentIntent §5 Refund
 * @see \J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\MerchantTradeClient request 結構對照
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Http;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\RefundResult;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Exceptions\PaynowApiException;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowErrorMessage;
use J7\PowerCheckout\Shared\Errors\ErrorCode;

/**
 * PayNow REST API client（PaymentIntent + Refund）
 *
 * 認證：Authorization: Bearer {PrivateKey}。
 */
final class PaynowRestClient {

	/** @var string production 主機（concepts.md §10） */
	private const PROD_BASE = 'https://api.paynow.com.tw';

	/** @var string sandbox 主機（concepts.md §10） */
	private const SANDBOX_BASE = 'https://sandboxapi.paynow.com.tw';

	/** @var int HTTP 逾時秒數 */
	private const TIMEOUT = 30;

	/** @var string 退款回應 mock filter（測試攔截 refund HTTP） */
	public const FILTER_MOCK_REFUND = 'paynow_mock_refund_response';

	/** @var string 退款查詢回應 mock filter（測試攔截 retrieve_refund HTTP） */
	public const FILTER_MOCK_RETRIEVE_REFUND = 'paynow_mock_retrieve_refund_response';

	/** @var string 補查付款意圖回應 mock filter（測試攔截 retrieve_payment_intent HTTP） */
	public const FILTER_MOCK_RETRIEVE_INTENT = 'paynow_mock_retrieve_payment_intent_response';

	/** @var string 退款例外 mock filter（測試令 refund 拋例外） */
	public const FILTER_MOCK_REFUND_EXCEPTION = 'paynow_mock_refund_exception';

	/** @var string 補查 / 退款查詢例外 mock filter（測試令 retrieve_* 拋例外） */
	public const FILTER_MOCK_RETRIEVE_EXCEPTION = 'paynow_mock_retrieve_exception';

	/**
	 * Constructor
	 *
	 * @param string $private_key PayNow PrivateKey（後端 Bearer Token 金鑰，不可公開）
	 * @param bool   $is_sandbox  是否使用 sandbox 主機（SettingsDTO mode='test' → true）
	 * @param int    $timeout     逾時秒數
	 */
	public function __construct(
		private readonly string $private_key,
		private readonly bool $is_sandbox = true,
		private readonly int $timeout = self::TIMEOUT,
	) {}

	/** @return string base_url（依 is_sandbox 切換 sandbox / prod 主機） */
	private function base_url(): string {
		return $this->is_sandbox ? self::SANDBOX_BASE : self::PROD_BASE;
	}

	/**
	 * 建立付款意圖 — POST /api/v1/payment-intents
	 *
	 * 成功回傳 result 內層（含 id（pp_xxx）/ secret（pp_xxx_st_xxx）/ status（draft）/ amount）。
	 * currency 未指定則補 TWD（PayNow 體系 1 僅支援 TWD）。
	 *
	 * @param array<string, mixed> $params 請求 body（amount/currency/description/webhookUrl/resultUrl/allowedPaymentMethods/allowInstallments/expireDays 等）
	 * @return array<string, mixed> result 內層（id / secret / status / amount）
	 * @throws \RuntimeException 連線失敗 / 非 JSON / type≠success
	 */
	public function create_payment_intent( array $params ): array {
		$params['currency'] ??= 'TWD';
		$res                  = $this->request( 'POST', '/api/v1/payment-intents', $params );

		$result = $res['result'] ?? null;
		return \is_array( $result ) ? $result : [];
	}

	/**
	 * 查詢付款意圖 — GET /api/v1/payment-intents/:id
	 *
	 * 優先 honor mock filter（測試 / 補單）：
	 *   - paynow_mock_retrieve_exception=true → 拋 RuntimeException（模擬連線失敗）
	 *   - paynow_mock_retrieve_payment_intent_response 回 array → 套回應守衛後回 result。
	 * 未掛 filter 時走真實 request()（Cycle 2 既有 pre_http_request mock 不受影響）。
	 *
	 * @param string $id PaymentIntentId（pp_xxx）
	 * @return array<string, mixed> result 內層（含 status，補單 / 退款查詢用）
	 * @throws \RuntimeException 連線失敗 / 非 JSON / type≠success
	 */
	public function retrieve_payment_intent( string $id ): array {
		$mocked = $this->resolve_mock(
			self::FILTER_MOCK_RETRIEVE_INTENT,
			self::FILTER_MOCK_RETRIEVE_EXCEPTION
		);
		if ( null !== $mocked ) {
			return $mocked;
		}

		$res = $this->request( 'GET', "/api/v1/payment-intents/{$id}" );

		$result = $res['result'] ?? null;
		return \is_array( $result ) ? $result : [];
	}

	/**
	 * 退款開立 — POST /api/v1/payment-intents/:id/refunds
	 *
	 * ATM 退款需於 $params 帶 bankCode / bankBranchCode / bankAccount（由呼叫端 RefundParams 守衛）。
	 * 退款狀態 result.type：success / failed / rejected（RejectReason）/ processing / validation_error。
	 *
	 * 優先 honor mock filter（測試）：
	 *   - paynow_mock_refund_exception=true → 拋 RuntimeException（模擬退款 API 失敗）。
	 *   - paynow_mock_refund_response 回 array → 套回應守衛後回 result。
	 * 未掛 filter 時走真實 request()。
	 *
	 * @param string               $payment_intent_id PaymentIntentId（pp_xxx）
	 * @param array<string, mixed> $params            退款 body（amount / reason / [bank 三欄]）
	 * @return array<string, mixed> result 內層（uuid / status / amount / [rejectReason]）
	 * @throws \RuntimeException 連線失敗 / 非 JSON / type≠success（PaynowApiException::$uncertain 表示 PayNow 可能已處理）
	 */
	public function refund( string $payment_intent_id, array $params ): array {
		$mocked = $this->resolve_mock(
			self::FILTER_MOCK_REFUND,
			self::FILTER_MOCK_REFUND_EXCEPTION
		);
		if ( null !== $mocked ) {
			return $mocked;
		}

		return self::refund_result( $this->request( 'POST', "/api/v1/payment-intents/{$payment_intent_id}/refunds", $params ) );
	}

	/**
	 * 退款查詢 — GET /api/v1/refunds/:uuid
	 *
	 * 優先 honor mock filter（測試）：
	 *   - paynow_mock_retrieve_exception=true → 拋 RuntimeException。
	 *   - paynow_mock_retrieve_refund_response 回 array → 套回應守衛後回 result。
	 * 未掛 filter 時走真實 request()。
	 *
	 * @param string $uuid 退款 uuid（refund id）
	 * @return array<string, mixed> result 內層（uuid / status / amount）
	 * @throws \RuntimeException 連線失敗 / 非 JSON / type≠success
	 */
	public function retrieve_refund( string $uuid ): array {
		$mocked = $this->resolve_mock(
			self::FILTER_MOCK_RETRIEVE_REFUND,
			self::FILTER_MOCK_RETRIEVE_EXCEPTION
		);
		if ( null !== $mocked ) {
			return $mocked;
		}

		$res = $this->request( 'GET', "/api/v1/refunds/{$uuid}" );

		$result = $res['result'] ?? null;
		return \is_array( $result ) ? $result : [];
	}

	/**
	 * 退款列表 — GET /api/v1/refunds（整個商店的退款，沒有依付款意圖篩選的參數）
	 *
	 * @param int $page  頁數（1 起算）
	 * @param int $limit 每頁筆數
	 * @return array{refunds: array<int, array<string, mixed>>, total_page: int, total_count: int, limit: int} 這一頁的退款、總頁數、總筆數與每頁筆數（未提供或不合理為 0：沙盒不論幾筆都回 0，不可據此判斷讀完了）
	 * @throws PaynowApiException 連線失敗 / 非 JSON / type≠success / 列表格式與預期不同（不可當成沒有退款）
	 */
	public function list_refunds( int $page, int $limit ): array {
		$res      = $this->request( 'GET', "/api/v1/refunds?Page={$page}&Limit={$limit}" );
		$paginate = \is_array( $res['paginate'] ?? null ) ? $res['paginate'] : [];
		$number   = static fn( string $key ): int => \is_numeric( $paginate[ $key ] ?? null ) ? \max( 0, (int) $paginate[ $key ] ) : 0;
		$items    = $res['result'] ?? null;
		// 官方文件沒寫列表格式：看不懂就當查詢失敗，否則會把已退款的訂單當成沒退過
		if ( ! \is_array( $items ) || ! \array_is_list( $items ) || ( [] === $items && $number( 'total_count' ) > ( $page - 1 ) * $limit ) ) {
			throw new PaynowApiException( 'PayNow 退款列表的格式與預期不同' );
		}

		$refunds = [];
		foreach ( $items as $item ) {
			$refund = \is_array( $item ) ? RefundResult::from( $item ) : null;
			if ( null === $refund || '' === $refund->uuid || '' === $refund->intent_id ) {
				throw new PaynowApiException( 'PayNow 退款列表的格式與預期不同（缺少退款編號或付款意圖編號）' );
			}
			/** @var array<string, mixed> $item */
			$refunds[] = $item;
		}

		return [
			'refunds'     => $refunds,
			'total_page'  => $number( 'total_page' ),
			'total_count' => $number( 'total_count' ),
			'limit'       => $number( 'limit' ),
		];
	}

	/**
	 * 取出退款 result；狀態或原因只寫在外層時補進來
	 *
	 * 外層 type=success 只代表 API 有回應，不補成退款成功。
	 *
	 * @param array<string, mixed> $res 外層回應
	 * @return array<string, mixed>
	 */
	private static function refund_result( array $res ): array {
		$result = \is_array( $res['result'] ?? null ) ? $res['result'] : [];
		$type   = \is_string( $res['type'] ?? null ) ? $res['type'] : '';
		if ( 'success' === $type ) {
			return $result;
		}
		if ( ! isset( $result['status'] ) && ! isset( $result['type'] ) ) {
			$result['type'] = $type;
		}
		return $result + [ 'message' => $res['message'] ?? '' ];
	}

	/**
	 * 解析退款 / 補查 mock filter（測試以 named filter 攔截 HTTP）
	 *
	 * 守衛順序與真實 request() 一致（資安關鍵）：
	 *   1) exception filter 為 true → 立即 throw（模擬連線層失敗）。
	 *   2) response filter 回 array 且 type≠success 且 status≠200 → throw（業務層失敗）。
	 *   3) response filter 回 array 通過 → 回 result 內層。
	 *   4) 皆未掛 filter → 回 null（呼叫端走真實 request()）。
	 *
	 * @param non-empty-string $response_filter  回應 mock filter tag（class const，恆非空）
	 * @param non-empty-string $exception_filter 例外 mock filter tag（class const，恆非空）
	 * @return array<string, mixed>|null mock result（命中 filter）；未掛 filter 回 null
	 * @throws PaynowApiException Exception filter 為 true，或 mock envelope 業務層失敗時
	 */
	private function resolve_mock( string $response_filter, string $exception_filter ): ?array {
		// 1. 例外 mock（模擬連線層失敗）
		if ( true === \apply_filters( $exception_filter, false ) ) {
			throw new PaynowApiException( 'PayNow mock 連線失敗（測試）', never_sent: true );
		}

		// 2. 回應 mock（外層 envelope：{ status, type, message, result }）
		$mock = \apply_filters( $response_filter, null );
		if ( ! \is_array( $mock ) ) {
			return null; // 未掛 filter → 呼叫端走真實 request()
		}

		// 3. 套用與 request() 一致的業務層守衛（type≠success 且 status≠200 → throw）
		if ( 'success' !== ( $mock['type'] ?? '' ) && 200 !== (int) ( $mock['status'] ?? 0 ) ) {
			throw new PaynowApiException( 'PayNow API 錯誤（mock）：' . (string) ( $mock['message'] ?? '' ) );
		}

		$result = $mock['result'] ?? null;
		return \is_array( $result ) ? $result : [];
	}

	/**
	 * 共用請求；PayNow 外層回應固定 { status, type, message, result, requestId, paginate }
	 *
	 * ⚠️ 回應守衛順序（資安關鍵，對齊 php-examples.md §1 turnkey）：
	 *   1) WP_Error（連線層）→ throw（逾時等可能已送達者 uncertain=true）
	 *   2) POST 收到轉址 → throw（uncertain=true）
	 *   3) 非 JSON（含空字串 / HTML 錯誤頁）→ throw
	 *   4) type≠'success' 且 status≠200（業務層失敗）→ throw
	 *   5) 通過 → 回完整 $data
	 *
	 * @param 'GET'|'POST'              $method HTTP 方法
	 * @param string                    $path   端點路徑（含前導 /）
	 * @param array<string, mixed>|null $body   請求 body（GET 時為 null）
	 * @return array<string, mixed> 外層回應（含 result）
	 * @throws PaynowApiException 請求參數無法編碼 / 連線失敗 / 非 JSON / type≠success
	 */
	private function request( string $method, string $path, ?array $body = null ): array {
		$args = [
			'method'   => $method,
			'timeout'  => $this->timeout,
			'blocking' => true,
			'headers'  => [
				'Authorization' => 'Bearer ' . $this->private_key,
				'Accept'        => 'application/json',
			],
		];

		if ( null !== $body ) {
			$encoded = \wp_json_encode( $body );
			if ( false === $encoded ) {
				throw new PaynowApiException( 'PayNow 請求參數 JSON 編碼失敗', never_sent: true );
			}
			$args['headers']['Content-Type'] = 'application/json';
			$args['body']                    = $encoded;
		}

		// 會改變資料的請求不跟隨轉址：PayNow 收到後才回覆轉址時，下一站連不上或 404 會被當成沒有送出
		if ( 'POST' === $method ) {
			$args['redirection'] = 0;
		}

		// 統一以 wp_remote_request（pre_http_request filter 可攔截，測試 mock 用）
		$response = \wp_remote_request( $this->base_url() . $path, $args );

		// 守衛 1：連線層失敗（WP_Error）
		if ( \is_wp_error( $response ) ) {
			$reason     = $response->get_error_message();
			$never_sent = self::is_never_sent( $response );
			throw new PaynowApiException(
				'PayNow 連線失敗：' . PaynowErrorMessage::sanitize( $reason, $this->private_key ),
				ErrorCode::NETWORK,
				uncertain: ! $never_sent,
				never_sent: $never_sent
			);
		}

		$http_code = (int) \wp_remote_retrieve_response_code( $response );
		// 守衛 2：轉址。不論內容寫什麼都不採信，PayNow 可能已經處理
		if ( 'POST' === $method && $http_code >= 300 && $http_code < 400 ) {
			throw new PaynowApiException( "PayNow 回應轉址（HTTP {$http_code}）", ErrorCode::PROVIDER, (string) $http_code, true );
		}

		$raw  = \wp_remote_retrieve_body( $response );
		$data = \json_decode( $raw, true );
		// 4xx 是 PayNow 明確拒絕；其餘的錯誤回應可能已經處理
		$uncertain  = $http_code < 400 || $http_code >= 500 || 408 === $http_code;
		$error_code = 401 === $http_code ? ErrorCode::AUTH : ErrorCode::PROVIDER;

		// 守衛 3：回應非合法 JSON（含空字串 / HTML 錯誤頁）；內容不放進訊息，避免第三方頁面進到訂單備註
		if ( ! \is_array( $data ) ) {
			$hint = ErrorCode::AUTH === $error_code ? '，請檢查 PrivateKey' : '';
			throw new PaynowApiException( "PayNow 回應非 JSON（HTTP {$http_code}）{$hint}", $error_code, (string) $http_code, $uncertain );
		}

		// 守衛 4：業務層失敗（type≠success 且 status≠200，雙重條件）
		$status = \is_scalar( $data['status'] ?? null ) ? (int) $data['status'] : 0;
		if ( 'success' !== ( $data['type'] ?? '' ) && 200 !== $status ) {
			$reason = PaynowErrorMessage::explain( PaynowErrorMessage::from_response( $data, $this->private_key ) );
			$reason = '' !== $reason ? $reason : "PayNow 未提供原因（HTTP {$http_code}）";
			throw new PaynowApiException(
				( 'rejected' === ( $data['type'] ?? '' ) ? '退款遭拒絕：' : 'PayNow API 錯誤：' ) . $reason,
				$error_code,
				// 拒絕退款是 HTTP 200、外層 status 400，不可記成 200
				PaynowErrorMessage::reject_code( $reason ) ?? (string) ( $http_code < 400 && $status > 0 ? $status : $http_code ),
				// HTTP 200 但內容寫明失敗也是明確拒絕
				PaynowErrorMessage::is_undecided( $reason ) || ( $uncertain && ! ( $http_code < 500 && ( ( $status >= 400 && $status < 500 ) || self::is_rejected_type( $data['type'] ?? '' ) ) ) ),
				\is_array( $data['result'] ?? null ) ? $data['result'] : []
			);
		}

		/** @var array<string, mixed> $data */
		return $data;
	}

	/**
	 * 外層 type 是否明確表示失敗
	 *
	 * @param mixed $type 外層 type
	 * @return bool
	 */
	private static function is_rejected_type( mixed $type ): bool {
		return \in_array( $type, [ 'failed', 'rejected', 'validation_error', 'parameter_validation_error' ], true );
	}

	/**
	 * 這次請求是否確定沒有送到 PayNow（被 WordPress 擋下、找不到主機、連不上）
	 *
	 * @param \WP_Error $error 連線錯誤
	 * @return bool
	 */
	private static function is_never_sent( \WP_Error $error ): bool {
		return 'http_request_not_executed' === $error->get_error_code()
		|| 1 === \preg_match( '/cURL error (5|6|7):/', $error->get_error_message() );
	}
}
