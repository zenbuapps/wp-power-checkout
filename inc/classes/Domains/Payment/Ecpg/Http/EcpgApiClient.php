<?php
/**
 * 綠界站內付 2.0（ECPG）API client
 *
 * 三層請求結構：{ MerchantID, RqHeader{ Timestamp }, Data: AES-128-CBC 加密(JSON) }
 *  - 站內付 2.0 的 RqHeader 只有 Timestamp（Unix 秒），無 Revision（與發票 / 物流不同）。
 *  - MerchantID 外層與 Data 內層各一份，兩處皆須填。
 *  - Data 加密用 aesUrlEncode（urlencode，不做 lowercase / .NET 替換），標準 Base64 alphabet。
 *
 * 雙層錯誤檢查（AES-JSON 回應）：
 *  1. 傳輸層 TransCode（整數，外層）=== 1 才可解密 Data；非 1 → throw + order note。
 *  2. 業務層 RtnCode（整數，解密後 Data 內）=== 1 才視為成功；非 1 → throw + order note。
 *
 * 雙 Domain：
 *  - GetTokenbyTrade / CreatePayment 走 ecpg domain（$settings->tokenEndpoint）。
 *  - 查詢 / 退款走 ecpayment domain（階段四）。混用會 404。
 *
 * MOCK 模式（API_MODE=mock）回固定 fixture，不打真 API。
 *
 * @see .claude/skills/ECPay-API-Skill/guides/02-payment-ecpg.md
 * @see .claude/skills/ECPay-API-Skill/guides/14-aes-encryption.md
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Http;

use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\CreatePaymentParams;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\GetTokenParams;
use J7\PowerCheckout\Domains\Payment\Ecpg\Managers\OfflinePaymentManager;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Exceptions\EcpgRejectedException;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\ItemName;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\TradeNo;
use J7\PowerCheckout\Plugin;

/** 綠界站內付 2.0 API client */
final class EcpgApiClient {

	/** @var int HTTP 逾時秒數 */
	private const TIMEOUT = 60;

	/** @var string GetTokenbyTrade 端點路徑（ecpg domain） */
	private const PATH_GET_TOKEN = '/Merchant/GetTokenbyTrade';

	/** @var string CreatePayment 端點路徑（ecpg domain） */
	private const PATH_CREATE_PAYMENT = '/Merchant/CreatePayment';

	/** @var string 查詢訂單端點路徑（ecpayment domain） */
	private const PATH_QUERY_TRADE = '/1.0.0/Cashier/QueryTrade';

	/** @var int 查詢訂單逾時秒數（顧客在結帳頁等待） */
	private const QUERY_TIMEOUT = 8;

	/** @var string 信用卡請退款 DoAction 端點路徑（ecpayment domain，非 ecpg） */
	private const PATH_DO_ACTION = '/1.0.0/Credit/DoAction';

	/** @var int ATM 預設繳費有效天數（綠界 ATMInfo.ExpireDate，1~60，預設 3） */
	private const ATM_EXPIRE_DAYS = 3;

	/** @var int CVS 預設逾期分鐘數（綠界 CVSInfo.StoreExpireDate，預設 10080=7 天） */
	private const CVS_EXPIRE_MINUTES = 10080;

	/** @var int BARCODE 預設繳費有效天數（綠界 BarcodeInfo.StoreExpireDate，預設 7，最長 30） */
	private const BARCODE_EXPIRE_DAYS = 7;

	/** @var EcpgSettingsDTO 設定 */
	private readonly EcpgSettingsDTO $settings;

	/** @var AesCrypto 加解密器 */
	private readonly AesCrypto $crypto;

	/** Constructor */
	public function __construct(
		/** @var \WC_Order 訂單 */
		private readonly \WC_Order $order,
	) {
		$this->settings = EcpgSettingsDTO::instance();
		$this->crypto   = new AesCrypto( $this->settings->hashKey, $this->settings->hashIv );
	}

	/**
	 * 開始一次新的付款嘗試：產生本訂單未用過的 MerchantTradeNo，寫為目前編號並加入歷史
	 *
	 * 綠界規格「特店訂單編號均為唯一值，不可重複使用」（https://developers.ecpay.com.tw/9040.md）。
	 * stage 實測：尚未 CreatePayment 的編號重送 GetTokenbyTrade 可過；但顧客刷卡失敗 / 3DS 中斷後回 order-pay 重付時，
	 * 該編號已建立過交易，依規格不可再用（AIO 同編號重送 stage 實測回 10300028 訂單編號重覆）。
	 * 故每次 process_payment 都換新編號；舊編號留在 _pc_ecpay_trade_no_history，遲到的 ReturnURL 仍反查得到本訂單，
	 * 付款成功時由 StatusManager 把成功的編號寫回 _pc_ecpay_trade_no（退款用）。
	 *
	 * @return string 本次送往綠界的 MerchantTradeNo
	 */
	private function start_trade_attempt(): string {
		$meta_keys = new EcpayMetaKeys( $this->order );
		$trade_no  = TradeNo::encode_unique( $this->order->get_id(), $meta_keys->get_used_trade_nos() );
		$meta_keys->start_trade_attempt( $trade_no );

		return $trade_no;
	}

	/**
	 * 呼叫 GetTokenbyTrade 取得交易 token
	 *
	 * 流程：每次付款嘗試產生新的 MerchantTradeNo（{@see self::start_trade_attempt()}）→ 組裝 Data（含 ConsumerInfo Email/Phone）→
	 * AES 加密送 ecpg domain → 雙層檢查（TransCode → RtnCode）→ 回傳解密後 Data（含 Token）。
	 *
	 * ConsumerInfo 缺 Email/Phone 時 GetTokenParams::validate() 會 throw。
	 *
	 * @return array<string, mixed> 解密後的 Data（含 Token / TokenExpireDate）
	 * @throws \Exception 取 token 失敗（傳輸層 / 業務層 / ConsumerInfo 缺漏）
	 */
	public function get_token(): array {
		$trade_no = $this->start_trade_attempt();

		$params = $this->build_get_token_params( $trade_no, OfflinePaymentManager::get_payments( $this->order ) );

		// MOCK 模式：不打真 API，回固定 fixture
		if (self::is_mock()) {
			return $this->mock_get_token_response( $trade_no );
		}

		$url       = $this->settings->tokenEndpoint . self::PATH_GET_TOKEN;
		$decrypted = $this->request( $url, $params->to_array() );

		$token = (string) ( $decrypted['Token'] ?? '' );
		if ('' === $token) {
			$msg = '綠界站內付 GetTokenbyTrade 回應缺少 Token';
			$this->order->add_order_note( "❌ {$msg}" );
			throw new \Exception( $msg );
		}

		return $decrypted;
	}

	/**
	 * 後端直接取號（ATM / CVS / BARCODE），不經過前端 SDK
	 *
	 * ⚠️ 綠界不接受這種用法：PayToken 必須由前端 SDK 的 getPayToken 取得（官方 9053），直接拿 GetTokenbyTrade 的 Token
	 * 送 CreatePayment 會回 5100058「找不到對應的Token資料」。付款流程已改由 SDK 取號（OfflinePaymentManager），
	 * 本方法只為既有客製程式保留。
	 *
	 * @deprecated 改用付款流程的 SDK 取號
	 *
	 * @param EcpayPaymentMethod $payment 付款方式（限 ATM / CVS / BARCODE）
	 *
	 * @return array<string, mixed> CreatePayment 解密後的 Data（含 ATMInfo / CVSInfo / BarcodeInfo + OrderInfo）
	 * @throws \Exception 非取號付款方式 / 取 token 失敗 / 取號失敗（傳輸層 / 業務層）
	 * @see .claude/skills/ECPay-API-Skill/guides/02b-ecpg-atm-cvs-spa.md
	 * @see https://developers.ecpay.com.tw/9053.md（CreatePayment 非信用卡取號回應欄位）
	 */
	public function get_code( EcpayPaymentMethod $payment ): array {
		if ( ! $payment->is_get_code_payment() ) {
			throw new \Exception( "綠界站內付幕後取號不支援付款方式：{$payment->value}" );
		}

		$trade_no = $this->start_trade_attempt();

		// 步驟 1：GetTokenbyTrade（帶非信用卡 ChoosePaymentList + 對應 Info）取得 Token
		$params = $this->build_get_token_params( $trade_no, [ $payment ] );

		// MOCK 模式：不打真 API，回固定取號 fixture
		if ( self::is_mock() ) {
			return $this->mock_get_code_response( $trade_no, $payment );
		}

		$token_url = $this->settings->tokenEndpoint . self::PATH_GET_TOKEN;
		$token_res = $this->request( $token_url, $params->to_array() );
		$token     = (string) ( $token_res['Token'] ?? '' );
		if ( '' === $token ) {
			$msg = '綠界站內付幕後取號 GetTokenbyTrade 回應缺少 Token';
			$this->order->add_order_note( "❌ {$msg}" );
			throw new \Exception( $msg );
		}

		// 步驟 2：CreatePayment（PayToken 直接用 GetToken 回傳的 Token，跳過 JS SDK）→ 取得取號資訊
		$create_params = new CreatePaymentParams(
			[
				'MerchantID'      => $this->settings->merchantId,
				'PayToken'        => $token,
				'MerchantTradeNo' => $trade_no,
			]
		);
		$create_url    = $this->settings->tokenEndpoint . self::PATH_CREATE_PAYMENT; // 同屬 ecpg domain
		return $this->request( $create_url, $create_params->to_array() );
	}

	/**
	 * 呼叫 CreatePayment 以 token + 卡片綁定結果建立付款
	 *
	 * 前端站內付元件收集卡片後取得 PayToken，送回後端呼叫此方法。
	 * 解析回應的 ThreeDInfo.ThreeDURL：非空 → 回傳需前端導向 3DS 的結構；空 → 等 ReturnURL。
	 *
	 * @param string $pay_token        前端站內付元件取得的 PayToken
	 * @param string $merchant_trade_no 須與 GetTokenbyTrade 相同的 MerchantTradeNo
	 *
	 * @return array{three_d_url: string, need_3ds: bool, data: array<string, mixed>}
	 * @throws \Exception 建立付款失敗（傳輸層 / 業務層）
	 */
	public function create_payment( string $pay_token, string $merchant_trade_no ): array {
		$params = new CreatePaymentParams(
			[
				'MerchantID'      => $this->settings->merchantId,
				'PayToken'        => $pay_token,
				'MerchantTradeNo' => $merchant_trade_no,
			]
		);

		// MOCK 模式：不打真 API，回固定 fixture（預設帶 ThreeDURL，模擬 3DS 流程）
		if (self::is_mock()) {
			$decrypted = $this->mock_create_payment_response( $merchant_trade_no );
		} else {
			$url       = $this->settings->tokenEndpoint . self::PATH_CREATE_PAYMENT; // CreatePayment 同屬 ecpg domain
			$decrypted = $this->request( $url, $params->to_array() );
		}

		// ThreeDURL 為巢狀結構 data.ThreeDInfo.ThreeDURL（非扁平 data.ThreeDURL）
		$three_d_info = $decrypted['ThreeDInfo'] ?? [];
		$three_d_url  = \is_array( $three_d_info ) ? (string) ( $three_d_info['ThreeDURL'] ?? '' ) : '';

		return [
			'three_d_url' => $three_d_url,
			'need_3ds'    => '' !== $three_d_url,
			'data'        => $decrypted,
		];
	}

	/**
	 * 查詢訂單（POST {ecpayment}/1.0.0/Cashier/QueryTrade；唯讀，失敗不寫訂單備註）
	 *
	 * 回應與 ReturnURL 的 Data 同格式。OrderInfo.TradeStatus：1 已付款、0 未付款（含 3D 驗證中）；
	 * 沒有送出過 CreatePayment 的編號回 RtnCode 10000185。
	 *
	 * @param string $merchant_trade_no 特店交易編號
	 * @return array<string, mixed> 解密後的 Data
	 * @throws \Exception 連線失敗、回應無法解析或查詢失敗
	 * @see https://developers.ecpay.com.tw/9083.md
	 */
	public function query_trade( string $merchant_trade_no ): array {
		if ( self::is_mock() ) {
			return [];
		}

		$response = \wp_remote_post(
			$this->settings->paymentEndpoint . self::PATH_QUERY_TRADE,
			[
				'body'    => (string) \wp_json_encode(
					$this->build_envelope(
						[
							'MerchantID'      => $this->settings->merchantId,
							'MerchantTradeNo' => $merchant_trade_no,
						]
					)
				),
				'headers' => [ 'Content-Type' => 'application/json' ],
				'timeout' => self::QUERY_TIMEOUT,
			]
		);
		if ( \is_wp_error( $response ) ) {
			throw new \Exception( "綠界站內付查詢訂單連線失敗：{$response->get_error_message()}" );
		}

		$body = \json_decode( \wp_remote_retrieve_body( $response ), true );
		if ( ! \is_array( $body ) || 1 !== (int) ( $body['TransCode'] ?? 0 ) ) {
			throw new \Exception( '綠界站內付查詢訂單回應無法解析' );
		}
		$data = $this->crypto->decrypt( (string) ( $body['Data'] ?? '' ) );
		if ( 1 !== (int) ( $data['RtnCode'] ?? 0 ) ) {
			throw new \Exception( '綠界站內付查詢訂單失敗 RtnCode=' . (int) ( $data['RtnCode'] ?? 0 ) );
		}
		return $data;
	}

	/**
	 * 信用卡退款（DoAction Action=R，走 ecpayment domain）
	 *
	 * ⚠️ 雙 Domain：退款端點在 ecpayment domain（$settings->paymentEndpoint），非 ecpg，混用會 404。
	 * ⚠️ 金額一律來自呼叫端傳入的 WC refund 物件，非前端。TradeNo 為綠界回傳的交易編號，非 MerchantTradeNo。
	 *
	 * @param string $merchant_trade_no MerchantTradeNo（特店交易編號）
	 * @param string $trade_no          綠界交易編號 TradeNo
	 * @param float  $amount            欲退款金額（來自 WC refund 物件）
	 *
	 * @return array<string, mixed> 解密後的 Data（業務層成功，RtnCode=1）
	 * @throws \Exception 缺 TradeNo / 傳輸層 / 業務層失敗
	 */
	public function refund( string $merchant_trade_no, string $trade_no, float $amount ): array {
		return $this->do_action( 'R', $merchant_trade_no, $trade_no, $amount );
	}

	/**
	 * 信用卡放棄（DoAction Action=N）：關帳前取消授權，一律整筆（官方 9073）
	 *
	 * @param string $merchant_trade_no MerchantTradeNo
	 * @param string $trade_no          綠界交易編號 TradeNo
	 * @param float  $amount            授權金額
	 *
	 * @return array<string, mixed> 解密後的 Data
	 * @throws \Exception 缺 TradeNo / 傳輸層 / 業務層失敗
	 */
	public function cancel_auth( string $merchant_trade_no, string $trade_no, float $amount ): array {
		return $this->do_action( 'N', $merchant_trade_no, $trade_no, $amount );
	}

	/**
	 * 信用卡取消關帳（DoAction Action=E）：「要關帳」回到已授權（全額退款 = E 再 N）
	 *
	 * @param string $merchant_trade_no MerchantTradeNo
	 * @param string $trade_no          綠界交易編號 TradeNo
	 * @param float  $amount            關帳金額
	 *
	 * @return array<string, mixed> 解密後的 Data
	 * @throws \Exception 缺 TradeNo / 傳輸層 / 業務層失敗
	 */
	public function cancel_close( string $merchant_trade_no, string $trade_no, float $amount ): array {
		return $this->do_action( 'E', $merchant_trade_no, $trade_no, $amount );
	}

	/**
	 * 信用卡請退款 DoAction（ecpayment domain /1.0.0/Credit/DoAction）
	 *
	 * @param string $action            C 關帳 / R 退刷 / E 取消關帳 / N 放棄
	 * @param string $merchant_trade_no MerchantTradeNo
	 * @param string $trade_no          綠界交易編號 TradeNo
	 * @param float  $amount            金額（新台幣整數，無條件進位）
	 *
	 * @return array<string, mixed> 解密後的 Data（業務層成功，RtnCode=1）
	 * @throws \Exception 不支援的 Action / 缺 TradeNo / 傳輸層 / 業務層失敗
	 */
	public function do_action( string $action, string $merchant_trade_no, string $trade_no, float $amount ): array {
		$action_zh = match ( $action ) {
			'R' => '退款',
			'N' => '放棄（取消授權）',
			'E' => '取消關帳',
			'C' => '關帳（請款）',
			default => throw new \Exception( "綠界站內付 DoAction 不支援的 Action：{$action}" ),
		};

		if ( '' === $trade_no ) {
			$msg = "綠界站內付{$action_zh}缺少 TradeNo（綠界交易編號）";
			$this->order->add_order_note( "❌ {$msg}" );
			throw new \Exception( $msg );
		}

		$data = [
			'PlatformID'      => '', // 一般商店填空字串
			'MerchantID'      => $this->settings->merchantId,
			'MerchantTradeNo' => $merchant_trade_no,
			'TradeNo'         => $trade_no,
			'Action'          => $action,
			// 綠界僅收新台幣整數，無條件進位避免少退
			'TotalAmount'     => (int) \ceil( $amount ),
		];

		// MOCK 模式：不打真 API，回固定 fixture
		if ( self::is_mock() ) {
			return [
				'RtnCode'         => 1,
				'RtnMsg'          => 'Success',
				'MerchantID'      => $this->settings->merchantId,
				'MerchantTradeNo' => $merchant_trade_no,
				'TradeNo'         => $trade_no,
			];
		}

		// 請退款走 ecpayment domain（非 ecpg）
		$url = $this->settings->paymentEndpoint . self::PATH_DO_ACTION;
		return $this->request( $url, $data );
	}

	/**
	 * 發送 AES-JSON 請求並做雙層錯誤檢查
	 *
	 * @param string               $url  端點 URL
	 * @param array<string, mixed> $data 內層 Data 明文
	 *
	 * @return array<string, mixed> 解密後的 Data
	 * @throws \Exception 傳輸層（TransCode≠1）或業務層（RtnCode≠1）失敗
	 */
	private function request( string $url, array $data ): array {
		$envelope = $this->build_envelope( $data );

		Plugin::logger(
			"綠界站內付 2.0 請求 #{$this->order->get_id()}",
			'info',
			[ 'url' => $url ]
		);

		$response = \wp_remote_post(
			$url,
			[
				'body'     => (string) \wp_json_encode( $envelope ),
				'headers'  => [ 'Content-Type' => 'application/json' ],
				'blocking' => true,
				'timeout'  => self::TIMEOUT,
			]
		);

		if (\is_wp_error( $response )) {
			$msg = "綠界站內付 2.0 連線失敗：{$response->get_error_message()}";
			$this->order->add_order_note( "❌ {$msg}" );
			// 被 WordPress 擋下、查不到網域或連線被拒：請求確定沒有送出
			$is_never_sent = 'http_request_not_executed' === $response->get_error_code() || 1 === \preg_match( '/cURL error (5|6|7):/', $response->get_error_message() );
			throw $is_never_sent ? new EcpgRejectedException( $msg, false ) : new \Exception( $msg );
		}

		/** @var array{TransCode?: int|string, TransMsg?: string, Data?: string} $body */
		$body = \json_decode( \wp_remote_retrieve_body( $response ), true, 512, JSON_THROW_ON_ERROR );

		return $this->parse_response( $body );
	}

	/**
	 * 解析回應：雙層錯誤檢查（TransCode 傳輸層 → 解密 Data → RtnCode 業務層）
	 *
	 * 拆為獨立方法以利測試（不需真 HTTP）。
	 *
	 * @param array{TransCode?: int|string, TransMsg?: string, Data?: string} $body 外層回應
	 *
	 * @return array<string, mixed> 解密後的 Data
	 * @throws \Exception 傳輸層或業務層失敗
	 */
	public function parse_response( array $body ): array {
		// 第一層：傳輸層 TransCode（整數 1=成功）
		$trans_code = (int) ( $body['TransCode'] ?? 0 );
		if (1 !== $trans_code) {
			$trans_msg = (string) ( $body['TransMsg'] ?? 'unknown' );
			$msg       = "綠界站內付傳輸層失敗 TransCode={$trans_code}：{$trans_msg}";
			$this->order->add_order_note( "❌ {$msg}" );
			throw 0 === $trans_code ? new \Exception( $msg ) : new EcpgRejectedException( $msg );
		}

		// 解密 Data
		$decrypted = $this->crypto->decrypt( (string) ( $body['Data'] ?? '' ) );

		// 第二層：業務層 RtnCode（整數 1=成功）
		$rtn_code = (int) ( $decrypted['RtnCode'] ?? 0 );
		if (1 !== $rtn_code) {
			$rtn_msg = (string) ( $decrypted['RtnMsg'] ?? 'unknown' );
			$msg     = "綠界站內付業務層失敗 RtnCode={$rtn_code}：{$rtn_msg}";
			$this->order->add_order_note( "❌ {$msg}" );
			throw 0 === $rtn_code ? new \Exception( $msg ) : new EcpgRejectedException( $msg );
		}

		return $decrypted;
	}

	/**
	 * 組裝 GetTokenbyTrade 內層 Data 參數
	 *
	 * ChoosePaymentList 是 SDK 付款畫面列出的項目（可多個，逗號分隔），各付款方式另帶專屬 Info。
	 * 金額超出某個付款方式的上下限時綠界會自動不顯示該項，其他項目不受影響（stage 實測）。
	 *
	 * @param string                         $trade_no MerchantTradeNo
	 * @param array<int, EcpayPaymentMethod> $payments 付款畫面要列出的付款方式
	 *
	 * @return GetTokenParams
	 * @throws \Exception ConsumerInfo 缺 Email/Phone 時
	 * @see https://developers.ecpay.com.tw/9040.md
	 */
	private function build_get_token_params( string $trade_no, array $payments ): GetTokenParams {
		$data = [
			'MerchantID'        => $this->settings->merchantId,
			'RememberCard'      => 0,
			'PaymentUIType'     => 2,
			'ChoosePaymentList' => \implode( ',', \array_map( [ self::class, 'choose_payment_list' ], $payments ) ),
			'OrderInfo'         => [
				'MerchantTradeDate' => \wp_date( 'Y/m/d H:i:s' ) ?: \gmdate( 'Y/m/d H:i:s', \time() + 8 * 3600 ),
				'MerchantTradeNo'   => $trade_no,
				'TotalAmount'       => (int) \ceil( (float) $this->order->get_total() ),
				'ReturnURL'         => EcpgCallback::get_return_url(),
				'TradeDesc'         => "Order #{$this->order->get_id()}",
				'ItemName'          => ItemName::get( $this->order ),
			],
			'ConsumerInfo'      => $this->build_consumer_info(),
		];

		foreach ( $payments as $payment ) {
			$data += $this->build_payment_specific_info( $payment );
		}

		return new GetTokenParams( $data );
	}

	/**
	 * 由付款方式取得綠界 ChoosePaymentList 值（字串，非整數）
	 *
	 * @param EcpayPaymentMethod $payment 付款方式
	 *
	 * @return string '1'=信用卡 / '3'=ATM / '4'=CVS / '5'=BARCODE
	 * @see .claude/skills/ECPay-API-Skill/guides/02a-ecpg-quickstart.md §ChoosePaymentList
	 */
	private static function choose_payment_list( EcpayPaymentMethod $payment ): string {
		return match ( $payment ) {
			EcpayPaymentMethod::ATM => '3',
			EcpayPaymentMethod::CVS => '4',
			EcpayPaymentMethod::BARCODE => '5',
			default => '1', // 信用卡
		};
	}

	/**
	 * 組裝付款方式專屬欄位（CardInfo / ATMInfo / CVSInfo / BarcodeInfo）
	 *
	 * @param EcpayPaymentMethod $payment 付款方式
	 *
	 * @return array<string, mixed>
	 */
	private function build_payment_specific_info( EcpayPaymentMethod $payment ): array {
		return match ( $payment ) {
			EcpayPaymentMethod::ATM => [
				'ATMInfo' => [ 'ExpireDate' => self::ATM_EXPIRE_DAYS ],
			],
			EcpayPaymentMethod::CVS => [
				'CVSInfo' => [ 'StoreExpireDate' => self::CVS_EXPIRE_MINUTES ],
			],
			EcpayPaymentMethod::BARCODE => [
				'BarcodeInfo' => [ 'StoreExpireDate' => self::BARCODE_EXPIRE_DAYS ],
			],
			// 信用卡：3DS 完成後導回 order-received 頁
			default => [
				'CardInfo' => [ 'OrderResultURL' => $this->order->get_checkout_order_received_url() ],
			],
		};
	}

	/**
	 * 由訂單 billing 組裝 ConsumerInfo（Email / Phone 必填其一）
	 *
	 * @return array<string, mixed>
	 */
	private function build_consumer_info(): array {
		$consumer = [
			'Email'       => $this->order->get_billing_email(),
			'Phone'       => $this->order->get_billing_phone(),
			'Name'        => \trim( $this->order->get_billing_first_name() . $this->order->get_billing_last_name() ),
			'CountryCode' => '158', // 台灣（ISO 3166-1 numeric）
		];

		// 過濾空值（綠界不收空字串欄位；Email/Phone 由 GetTokenParams::validate 把關至少一個非空）
		return \array_filter( $consumer, static fn( $value ) => '' !== (string) $value );
	}

	/**
	 * 組裝三層請求結構
	 *
	 * 站內付 2.0 的 RqHeader 只有 Timestamp（Unix 秒），無 Revision。
	 *
	 * @param array<string, mixed> $data 內層 Data 明文
	 *
	 * @return array<string, mixed>
	 */
	private function build_envelope( array $data ): array {
		return [
			'MerchantID' => $this->settings->merchantId,
			'RqHeader'   => [
				'Timestamp' => \time(),
			],
			'Data'       => $this->crypto->encrypt( $data ),
		];
	}

	/** @return bool 是否為 MOCK 模式（測試用，不打真 API） */
	private static function is_mock(): bool {
		$mode = \str_replace( ' ', '', \getenv( 'API_MODE' ) ?: '' );
		return 'mock' === \strtolower( $mode );
	}

	/**
	 * MOCK：GetTokenbyTrade 回應（固定 fixture）
	 *
	 * @param string $trade_no MerchantTradeNo
	 *
	 * @return array<string, mixed>
	 */
	private function mock_get_token_response( string $trade_no ): array {
		return [
			'RtnCode'         => 1,
			'RtnMsg'          => 'Success',
			'MerchantID'      => $this->settings->merchantId,
			'MerchantTradeNo' => $trade_no,
			'Token'           => 'mock_token_' . $trade_no,
			'TokenExpireDate' => \gmdate( 'Y/m/d H:i:s', \time() + 3600 ),
		];
	}

	/**
	 * MOCK：CreatePayment 回應（固定 fixture，預設帶 ThreeDURL 模擬 3DS）
	 *
	 * @param string $trade_no MerchantTradeNo
	 *
	 * @return array<string, mixed>
	 */
	private function mock_create_payment_response( string $trade_no ): array {
		return [
			'RtnCode'    => 1,
			'RtnMsg'     => 'Success',
			'MerchantID' => $this->settings->merchantId,
			'OrderInfo'  => [
				'MerchantTradeNo' => $trade_no,
			],
			'ThreeDInfo' => [
				'ThreeDURL' => "https://ecpayment-stage.ecpay.com.tw/Cashier/3DVerify?tk=mock_{$trade_no}",
			],
		];
	}

	/**
	 * MOCK：非信用卡幕後取號回應（固定 fixture，依付款方式回對應取號資訊）
	 *
	 * 對齊官方規格 9053.md CreatePayment 非信用卡回應的巢狀結構：
	 *  - ATM：ATMInfo{BankCode, vAccount, ExpireDate}
	 *  - CVS：CVSInfo{PaymentNo, ExpireDate}
	 *  - BARCODE：BarcodeInfo{Barcode1, Barcode2, Barcode3, ExpireDate}
	 *
	 * @param string             $trade_no MerchantTradeNo
	 * @param EcpayPaymentMethod $payment  付款方式（ATM / CVS / BARCODE）
	 *
	 * @return array<string, mixed>
	 */
	private function mock_get_code_response( string $trade_no, EcpayPaymentMethod $payment ): array {
		$base = [
			'RtnCode'    => 1, // 取號成功（非付款成功）
			'RtnMsg'     => '取號成功',
			'MerchantID' => $this->settings->merchantId,
			'OrderInfo'  => [
				'MerchantTradeNo' => $trade_no,
				'TradeNo'         => 'mock' . \substr( $trade_no, -10 ),
				'TradeAmt'        => (int) \ceil( (float) $this->order->get_total() ),
				'PaymentType'     => $payment->value,
			],
		];

		$specific = match ( $payment ) {
			EcpayPaymentMethod::ATM => [
				'ATMInfo' => [
					'BankCode'   => '812',
					'vAccount'   => '9103522850',
					'ExpireDate' => \gmdate( 'Y/m/d', \time() + self::ATM_EXPIRE_DAYS * 86400 ),
				],
			],
			EcpayPaymentMethod::CVS => [
				'CVSInfo' => [
					'PaymentNo'  => 'LLL' . \substr( $trade_no, -8 ),
					'ExpireDate' => \gmdate( 'Y/m/d H:i:s', \time() + self::CVS_EXPIRE_MINUTES * 60 ),
				],
			],
			EcpayPaymentMethod::BARCODE => [
				'BarcodeInfo' => [
					'Barcode1'   => '110501',
					'Barcode2'   => '3453010377003472',
					'Barcode3'   => '040000000100000',
					'ExpireDate' => \gmdate( 'Y/m/d H:i:s', \time() + self::BARCODE_EXPIRE_DAYS * 86400 ),
				],
			],
			default => [],
		};

		return \array_merge( $base, $specific );
	}
}
