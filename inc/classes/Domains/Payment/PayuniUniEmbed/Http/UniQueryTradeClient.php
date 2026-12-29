<?php
/**
 * PAYUNi UNi Embed V3 交易查詢 API client（對帳 / 補單用）
 *
 * ⚠️ 架構決策 D1（specs/open-issue/payuni-uni-embed-execution-plan.md）：
 *   本 client 為 Payuni\Http\QueryTradeClient 的「同源複製 + 換注入」版本——
 *   - 注入 {@see PayuniUniEmbedSettingsDTO}（讀 woocommerce_payuni_uni_embed_settings）。
 *   - 讀 _pc_payuni_uni_trade_no（透過 {@see PayuniUniEmbedMetaKeys}），非 UPP 的 _pc_payuni_trade_no。
 *   - 加密一律 use 既有 {@see PayuniCrypto}。
 *
 * 端點：/api/trade/query（POST form-urlencoded，Version=2.0，回應 JSON）。
 * 依 MerTradeNo 查 PAYUNi 交易狀態；已付款判定：TradeStatus=1 且 DataSource=A。
 *
 * 測試 mock：
 *  - filter `payuni_uni_embed_mock_query_response`：回傳陣列即作為查詢內層結果，跳過真 HTTP。
 *  - filter `payuni_uni_embed_mock_query_exception`：回 truthy 即拋例外。
 *
 * @see .claude/skills/payuni-upp-v2/references/api-reference.md §交易查詢 API
 * @see \J7\PowerCheckout\Domains\Payment\Payuni\Http\QueryTradeClient 同源藍本
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http;

use J7\PowerCheckout\Domains\Payment\Payuni\Http\QueryTradeClient;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniCrypto;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Plugin;

/** PAYUNi UNi Embed V3 交易查詢 API client */
final class UniQueryTradeClient {

	/** @var int HTTP 逾時秒數 */
	private const TIMEOUT = 60;

	/** @var string Version（查詢固定 2.0） */
	private const VERSION = '2.0';

	/** @var string 查詢路徑 */
	private const QUERY_PATH = '/api/trade/query';

	/** @var string 外層 / 內層成功狀態值 */
	private const STATUS_SUCCESS = 'SUCCESS';

	/** @var string 查無符合訂單資料（https://docs.payuni.com.tw/web/#/7/30） */
	private const STATUS_NOT_FOUND = 'QUERY03001';

	/** @var string 已付款 TradeStatus 值 */
	private const TRADE_STATUS_PAID = '1';

	/** @var string 注入 mock 回應的 filter（測試用；回傳陣列即作為內層查詢結果） */
	public const FILTER_MOCK_RESPONSE = 'payuni_uni_embed_mock_query_response';

	/** @var string 注入例外的 filter（測試用；回 truthy 即拋例外） */
	public const FILTER_MOCK_EXCEPTION = 'payuni_uni_embed_mock_query_exception';

	/** @var PayuniUniEmbedSettingsDTO 設定（D1：UNi Embed 專屬，非 UPP） */
	private readonly PayuniUniEmbedSettingsDTO $settings;

	/** @var bool 本次回應是否為測試注入（沒有加密層） */
	private bool $is_mocked = false;

	/** Constructor */
	public function __construct(
		/** @var \WC_Order 訂單（提供 MerTradeNo 與 order note） */
		private readonly \WC_Order $order,
	) {
		$this->settings = PayuniUniEmbedSettingsDTO::instance();
	}

	/**
	 * 依訂單 MerTradeNo 查詢 PAYUNi 交易資訊
	 *
	 * @param bool $note_failure 連線失敗是否寫訂單備註
	 * @return array<string, mixed> 查詢結果內層（含 TradeStatus / PaymentType / MerTradeNo / DataSource 等）
	 * @throws \Exception 缺 MerTradeNo / 連線失敗 / Status 非 SUCCESS / 驗章失敗
	 */
	public function query( bool $note_failure = true ): array {
		$mer_trade_no = $this->get_mer_trade_no();
		$outer        = $this->fetch( $mer_trade_no, self::TIMEOUT, $note_failure );

		// 外層 Status 非 SUCCESS → throw（含 Status 字串）
		if ( ! $this->is_mocked ) {
			$this->parse_outer_response( $outer );
		}

		return $this->open( $outer, $mer_trade_no );
	}

	/**
	 * 依指定的 MerTradeNo 查詢（重新付款前確認上一筆用；連線失敗不寫訂單備註）
	 *
	 * @param string $mer_trade_no MerTradeNo
	 * @param int    $timeout      逾時秒數
	 * @return array<string, mixed>|null 交易內容；null = PAYUNi 明確回覆查無此交易
	 * @throws \Exception 連線失敗 / 其他錯誤代碼 / 驗章失敗 / 回應的編號不是這一筆
	 */
	public function find( string $mer_trade_no, int $timeout ): ?array {
		$outer = $this->fetch( $mer_trade_no, $timeout, false );
		if ( self::STATUS_NOT_FOUND === ( $outer['Status'] ?? '' ) ) {
			return null;
		}
		$this->parse_outer_response( $outer );

		$trade = $this->open( $outer, $mer_trade_no );
		if ( $mer_trade_no !== ( $trade['MerTradeNo'] ?? '' ) ) {
			throw new \Exception( 'PAYUNi UNi Embed 交易查詢回應的 MerTradeNo 不是查詢的編號' );
		}
		return $trade;
	}

	/**
	 * 送出查詢並取得外層回應
	 *
	 * @param string $mer_trade_no MerTradeNo
	 * @param int    $timeout      逾時秒數
	 * @param bool   $note_failure 連線失敗是否寫訂單備註
	 * @return array<string, mixed> 外層回應
	 * @throws \Exception 連線失敗 / 回應非 JSON
	 */
	private function fetch( string $mer_trade_no, int $timeout, bool $note_failure ): array {
		// 測試注入例外
		if ( \apply_filters( self::FILTER_MOCK_EXCEPTION, false ) ) {
			throw new \Exception( 'PAYUNi UNi Embed 交易查詢失敗（mock exception）' );
		}

		// 測試注入 mock 回應（陣列）→ 跳過真 HTTP
		$mock_response   = \apply_filters( self::FILTER_MOCK_RESPONSE, null, $mer_trade_no );
		$this->is_mocked = \is_array( $mock_response );
		if ( \is_array( $mock_response ) ) {
			/** @var array<string, mixed> $mock_response */
			return $mock_response;
		}

		// MOCK 模式沒有注入 fixture → 不打真 API（視同查詢失敗，呼叫端沿用原本流程）
		if ( self::is_mock() ) {
			throw new \Exception( 'PAYUNi UNi Embed 交易查詢：MOCK 模式未提供查詢 fixture' );
		}

		$crypto       = new PayuniCrypto( $this->settings->hash_key, $this->settings->hash_iv );
		$encrypt_info = $crypto->encrypt(
			[
				'MerID'      => $this->settings->merchant_id,
				'MerTradeNo' => $mer_trade_no,
				'Timestamp'  => \time(),
			]
		);

		$response_json = $this->request(
			[
				'MerID'       => $this->settings->merchant_id,
				'Version'     => self::VERSION,
				'EncryptInfo' => $encrypt_info,
				'HashInfo'    => $crypto->hash_info( $encrypt_info ),
			],
			$timeout,
			$note_failure
		);
		$decoded       = \json_decode( \trim( $response_json ), true );
		if ( ! \is_array( $decoded ) ) {
			throw new \Exception( 'PAYUNi UNi Embed 交易查詢回應解析失敗（非 JSON）' );
		}

		// 正規化為 array<string, mixed>（json_decode 可能產生 int key）
		$outer = [];
		foreach ( $decoded as $key => $value ) {
			$outer[ (string) $key ] = $value;
		}
		return $outer;
	}

	/**
	 * 驗章、解密並攤平交易明細
	 *
	 * @param array<string, mixed> $outer        外層回應
	 * @param string               $mer_trade_no MerTradeNo
	 * @return array<string, mixed>
	 * @throws \Exception 驗章失敗 / 解密失敗
	 */
	private function open( array $outer, string $mer_trade_no ): array {
		// 測試注入的回應沒有加密層，直接攤平 Result
		if ( $this->is_mocked ) {
			return QueryTradeClient::flatten_result( $outer, $mer_trade_no );
		}

		$encrypt_info = \is_scalar( $outer['EncryptInfo'] ?? null ) ? (string) $outer['EncryptInfo'] : '';
		$hash_info    = \is_scalar( $outer['HashInfo'] ?? null ) ? (string) $outer['HashInfo'] : '';

		// 驗章（不符 throw）→ 解密內層
		$this->verify_hash_info( $encrypt_info, $hash_info );
		$crypto = new PayuniCrypto( $this->settings->hash_key, $this->settings->hash_iv );

		// 沙盒實測：解密後交易明細在 Result[n]（與 UPP 相同），攤平到最上層，呼叫端才讀得到 TradeStatus / CloseStatus
		return QueryTradeClient::flatten_result( $crypto->decrypt( $encrypt_info ), $mer_trade_no );
	}

	/** @return bool 是否為 MOCK 模式（API_MODE=mock） */
	private static function is_mock(): bool {
		$mode = \str_replace( ' ', '', \getenv( 'API_MODE' ) ?: '' );
		return 'mock' === \strtolower( $mode );
	}

	/**
	 * 判定 TradeStatus 是否為已付款（TradeStatus=1）
	 *
	 * @param string|int $trade_status 交易狀態值
	 * @return bool
	 */
	public static function is_paid( string|int $trade_status ): bool {
		return self::TRADE_STATUS_PAID === (string) $trade_status;
	}

	/**
	 * 驗證查詢回應外層 Status；非 SUCCESS（如 ERROR）→ throw
	 *
	 * @param array<string, mixed> $outer 外層回應陣列（含 Status）
	 * @return void
	 * @throws \Exception Status 非 SUCCESS（訊息含 Status 字串）
	 */
	public function parse_outer_response( array $outer ): void {
		$status = (string) ( $outer['Status'] ?? '' );
		if ( self::STATUS_SUCCESS !== $status ) {
			$message = (string) ( $outer['Message'] ?? '' );
			throw new \Exception( "PAYUNi UNi Embed 交易查詢回應 Status={$status}：{$message}" );
		}
	}

	/**
	 * 驗證查詢回應 HashInfo（timing-safe）；不符 → throw（防竄改）
	 *
	 * @param string $encrypt_info EncryptInfo（hex 字串）
	 * @param string $hash_info    對方帶來的 HashInfo
	 * @return void
	 * @throws \Exception HashInfo 不一致（訊息含 'HashInfo'）
	 */
	public function verify_hash_info( string $encrypt_info, string $hash_info ): void {
		$crypto = new PayuniCrypto( $this->settings->hash_key, $this->settings->hash_iv );
		if ( ! $crypto->verify_hash( $encrypt_info, $hash_info ) ) {
			throw new \Exception( 'PAYUNi UNi Embed 交易查詢回應 HashInfo 驗章失敗（疑似竄改）' );
		}
	}

	/**
	 * 取得訂單 MerTradeNo（自 _pc_payuni_uni_trade_no）
	 *
	 * D1：讀 UNi Embed meta（_pc_payuni_uni_trade_no），絕不讀 UPP 的 _pc_payuni_trade_no。
	 *
	 * @return string MerTradeNo
	 * @throws \Exception 缺 MerTradeNo
	 */
	private function get_mer_trade_no(): string {
		$mer_trade_no = ( new PayuniUniEmbedMetaKeys( $this->order ) )->get_trade_no();
		if ( '' === $mer_trade_no ) {
			$msg = 'PAYUNi UNi Embed 交易查詢缺少 MerTradeNo';
			$this->order->add_order_note( "❌ {$msg}" );
			throw new \Exception( $msg );
		}
		return $mer_trade_no;
	}

	/**
	 * 發送 POST 請求（form-urlencoded，Header User-Agent: payuni），回傳原始 body 字串
	 *
	 * @param array<string, string> $body         外層信封（MerID / Version / EncryptInfo / HashInfo）
	 * @param int                   $timeout      逾時秒數
	 * @param bool                  $note_failure 連線失敗是否寫訂單備註
	 * @return string 原始回應 body（JSON）
	 * @throws \Exception 連線失敗
	 */
	private function request( array $body, int $timeout, bool $note_failure ): string {
		Plugin::logger(
			"PAYUNi UNi Embed 交易查詢請求 #{$this->order->get_id()}",
			'info',
			[ 'endpoint' => $this->get_endpoint() ]
		);

		$response = \wp_remote_post(
			$this->get_endpoint(),
			[
				'body'     => $body,
				'headers'  => [ 'User-Agent' => 'payuni' ],
				'blocking' => true,
				'timeout'  => $timeout,
			]
		);

		if ( \is_wp_error( $response ) ) {
			$msg = "PAYUNi UNi Embed 交易查詢連線失敗：{$response->get_error_message()}";
			if ( $note_failure ) {
				$this->order->add_order_note( "❌ {$msg}" );
			}
			throw new \Exception( $msg );
		}

		return (string) \wp_remote_retrieve_body( $response );
	}

	/**
	 * 取得查詢端點（依 mode 切換 sandbox / prod host + 查詢路徑）
	 *
	 * 由 settings->token_get_url（已含 sandbox / prod 主機）取 host 部分，再串接查詢路徑。
	 *
	 * @return string 完整端點 URL
	 */
	private function get_endpoint(): string {
		$host = (string) \wp_parse_url( $this->settings->token_get_url, PHP_URL_SCHEME )
		. '://'
		. (string) \wp_parse_url( $this->settings->token_get_url, PHP_URL_HOST );
		return $host . self::QUERY_PATH;
	}
}
