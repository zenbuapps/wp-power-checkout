<?php
/**
 * 綠界站內付 2.0（ECPG）ReturnURL 幕後通知接收
 *
 * 比照 AioCallback / ShoplinePayment\Http\WebHook 採 ApiBase + SingletonTrait。
 *
 * 協定鐵律（站內付 2.0 ReturnURL，官方規格 9058.md）：
 *  - ReturnURL 為 Server-to-Server JSON POST（Content-Type: application/json）。
 *  - 外層為三層結構 { MerchantID, RpHeader, TransCode, TransMsg, Data }，Data 為 AES-128-CBC 密文。
 *  - 雙層錯誤檢查：TransCode（整數，傳輸層）=== 1 → 解密 Data → RtnCode（整數，業務層）。
 *  - 以 MerchantTradeNo 反查訂單（含重試付款留下的歷史編號）；冪等：已入帳（已付款 / 已退款）則 skip，
 *    另一編號的付款成功只加註「疑似重複付款」。
 *  - AES 解密失敗 → 維持 pending，不更新明細，僅 log（仍回 1|OK 避免綠界重送風暴）。
 *  - 回應是純文字 `1|OK`，HTTP 200（非 JSON）；只有收款結果沒寫進我們的資料庫時回其他內容，
 *    綠界隔 5~15 分鐘重送，當天重送四次（背景查詢也會補，先到的先處理）。
 *
 * @see .claude/skills/ECPay-API-Skill/guides/02-payment-ecpg.md §步驟 3 處理回應
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Http;

use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Managers\OfflinePaymentManager;
use J7\PowerCheckout\Domains\Payment\Ecpg\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Managers\LatePaymentManager;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Exceptions\OrderNotSavedException;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Plugin;
use J7\WpUtils\Classes\ApiBase;
use J7\WpUtils\Traits\SingletonTrait;

/** 綠界站內付 2.0 ReturnURL 幕後通知接收 */
final class EcpgCallback extends ApiBase {
	use SingletonTrait;

	/** @var string 純文字成功回應（綠界協定） */
	private const RESPONSE_OK = '1|OK';

	/** @var string 收款結果沒有寫進我們的資料庫，請綠界重送（綠界只認 1|OK，其他內容都會重送） */
	private const RESPONSE_RETRY = '0|order not saved';

	/** @var string Namespace power-checkout/ecpay */
	protected $namespace = 'power-checkout/ecpay';

	/**
	 * APIs
	 *
	 * @var array<array{endpoint: string, method: string, permission_callback?: callable|null, callback?: callable|null, schema?: array<string, mixed>|null}> API 列表
	 */
	protected $apis = [
		[
			'endpoint'            => 'ecpg/return',
			'method'              => 'post',
			'permission_callback' => '__return_true',
		],
	];

	/** Register hooks @return void */
	public static function register_hooks(): void {
		self::instance();
	}

	// region REST callback（回純文字 1|OK）

	/**
	 * 付款結果通知（ReturnURL，JSON POST）
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response 回應（純文字 1|OK；收款結果沒寫進資料庫時不是，綠界才會重送）
	 */
	public function post_ecpg_return_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$params = $request->get_params();
		try {
			$this->handle_return( $params );
		} catch ( OrderNotSavedException $e ) {
			Plugin::logger( '綠界站內付 2.0 已收款但沒有寫進資料庫，請綠界重送', 'error', [ 'error' => $e->getMessage() ] );
			return self::text_response( self::RESPONSE_RETRY );
		} catch ( \Throwable $e ) {
			Plugin::logger( '綠界站內付 2.0 ReturnURL 處理失敗', 'error', [ 'error' => $e->getMessage() ] );
		}
		return self::text_response();
	}

	// endregion

	// region 處理邏輯（可獨立測試）

	/**
	 * 處理付款結果通知（雙層錯誤檢查 + 冪等）
	 *
	 * 1. 傳輸層 TransCode（整數）=== 1 才繼續；非 1 → 記錄傳輸層失敗，維持狀態。
	 * 2. 解密 Data（AES-128-CBC）。解密失敗 → 維持 pending、不更新明細、log。
	 * 3. 以 MerchantTradeNo 反查訂單；冪等：已 processing 則 skip。
	 * 4. 交由 StatusManager 依 RtnCode（整數）更新狀態。
	 *
	 * @param array<string, mixed> $params ReturnURL 外層 JSON 通知參數
	 * @return void
	 * @throws \Exception 找不到訂單時
	 */
	public function handle_return( array $params ): void {
		// 第一層：傳輸層 TransCode（整數 1=成功）
		$trans_code = (int) ( $params['TransCode'] ?? 0 );
		if ( 1 !== $trans_code ) {
			$trans_msg = (string) ( $params['TransMsg'] ?? 'unknown' );
			Plugin::logger(
				'綠界站內付 2.0 ReturnURL 傳輸層失敗',
				'warning',
				[
					'TransCode' => $trans_code,
					'TransMsg'  => $trans_msg,
				]
			);
			$this->add_trans_fail_note( $params, $trans_code, $trans_msg );
			return;
		}

		// 安全：驗 MerchantID 為本商店（不符 → 安全 log 遮蔽憑證，不處理）。
		// 對齊物流貨態 callback 的 MerchantID 驗證模式；MerchantID 位於外層明文 envelope。
		// 維持原 callback 協定（呼叫端仍回 1|OK），避免綠界重送風暴。
		$settings             = EcpgSettingsDTO::instance();
		$incoming_merchant_id = (string) ( $params['MerchantID'] ?? '' );
		if ( $incoming_merchant_id !== $settings->merchantId ) {
			Plugin::logger(
				'綠界站內付 2.0 ReturnURL MerchantID 不符（疑似偽造）',
				'alert',
				[
					'incoming_merchant_id' => $incoming_merchant_id,
					// ⚠️ 安全：絕不記錄 HashKey / HashIV
				]
			);
			return;
		}

		// 解密 Data（失敗 → 維持 pending、不更新明細）
		$crypto = new AesCrypto( $settings->hashKey, $settings->hashIv );
		try {
			$decrypted = $crypto->decrypt( (string) ( $params['Data'] ?? '' ) );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				'綠界站內付 2.0 ReturnURL Data 解密失敗',
				'warning',
				[ 'error' => $e->getMessage() ]
			);
			return;
		}

		$trade_no = $this->extract_trade_no( $decrypted );
		$order    = EcpayMetaKeys::get_order_by_trade_no( $trade_no );
		if ( ! $order instanceof \WC_Order ) {
			throw new \Exception( "找不到訂單，MerchantTradeNo: {$trade_no}" );
		}

		PendingPaymentWindow::settle( $order, static fn() => self::apply( $order, $decrypted, $trade_no ) );
	}

	/**
	 * 鎖內依最新訂單內容處理付款結果（背景查詢查到已付款時也走這裡）
	 *
	 * @param \WC_Order            $order     訂單
	 * @param array<string, mixed> $decrypted 解密後的 Data
	 * @param string               $trade_no  MerchantTradeNo
	 * @return void
	 */
	public static function apply( \WC_Order $order, array $decrypted, string $trade_no ): void {
		LatePaymentManager::record_legacy_payment( $order );

		// 冪等：已入帳則不重複處理（重送不重複入帳；另一編號的付款成功則加註重複付款）
		if ( self::is_settled( $order ) ) {
			self::note_duplicate_payment( $order, $decrypted, $trade_no );
			return;
		}

		// 訂單已取消，或入帳後商家改了狀態：不改狀態，視需要留備註（取號通知不是付款結果，照舊處理）
		if (
			! OfflinePaymentManager::is_code_issued_notice( $decrypted )
			&& LatePaymentManager::handle( $order, EcpgGateway::ID, \__( '綠界站內付', 'power_checkout' ), $trade_no, $decrypted, self::is_paid_notice( $decrypted ) )
		) {
			if ( ! PendingPaymentWindow::is_held( $order, $trade_no ) ) {
				PendingPaymentWindow::close( $order, $trade_no );
			}
			return;
		}

		( new StatusManager( $decrypted, $order ) )->update_order_status();
	}

	/**
	 * 訂單是否已入帳（不得再由付款通知改寫狀態 / 明細）
	 *
	 * 已付款（processing / completed，即 is_paid）或已全額退款（refunded）。舊版只擋 processing，
	 * completed / refunded 訂單收到重送的成功通知會被改回 processing。比照 AioCallback::is_settled。
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function is_settled( \WC_Order $order ): bool {
		return $order->is_paid() || $order->has_status( OrderStatus::REFUNDED->value );
	}

	/**
	 * 已入帳訂單又收到「另一個 MerchantTradeNo」的付款成功通知 → 加註重複付款警告（不改狀態 / 明細）
	 *
	 * 情境：每次付款嘗試都換新編號，顧客在兩個分頁各刷一次卡，兩筆都成功。第二筆是真實扣款，
	 * 不能默默吞掉，須讓站方看到並至綠界後台核對 / 人工退款。同編號重送（即已記錄的付款編號）→ 正常冪等，不加註。
	 *
	 * @param \WC_Order            $order     訂單
	 * @param array<string, mixed> $decrypted ReturnURL 解密後的 Data
	 * @param string               $trade_no  通知的 MerchantTradeNo
	 * @return void
	 */
	private static function note_duplicate_payment( \WC_Order $order, array $decrypted, string $trade_no ): void {
		if ( self::is_paid_notice( $decrypted ) && ! self::note_paid_twice( $order, $trade_no ) ) {
			throw new OrderNotSavedException( "訂單 #{$order->get_id()} 的重複付款備註沒有寫進資料庫" );
		}
		PendingPaymentWindow::close( $order, $trade_no );
	}

	/**
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 通知的 MerchantTradeNo
	 * @return bool false = 該留的備註沒有寫進資料庫
	 */
	private static function note_paid_twice( \WC_Order $order, string $trade_no ): bool {

		$settled = ( new EcpayMetaKeys( $order ) )->get_trade_no();
		if ( EcpgGateway::ID !== $order->get_payment_method() ) {
			// 訂單已用別家付款：沒有這一筆的收款紀錄才提醒（有的話是商家事後改了付款方式）
			return self::is_recorded( $order, $trade_no ) || PendingPaymentWindow::note_extra_payment( $order, '綠界站內付', $trade_no );
		}
		if ( $trade_no === $settled || LatePaymentManager::is_handled( $order, $trade_no ) ) {
			return true;
		}

		// 備註已寫入但沒記成已處理（例：其他外掛在寫完備註後出錯）時，重送不再重複留
		$is_noted = LatePaymentManager::has_note( $order, '疑似重複付款', $trade_no ) || $order->add_order_note(
			\sprintf(
				/* translators: 1: 本次通知的 MerchantTradeNo, 2: 訂單已記錄的付款編號 */
				\__( '⚠️ 疑似重複付款：此訂單已入帳（付款編號 %2$s），又收到 MerchantTradeNo %1$s 的綠界站內付付款成功通知。訂單狀態與付款明細未變更，請至綠界廠商後台核對，必要時人工退款。', 'power_checkout' ),
				$trade_no,
				'' !== $settled ? $settled : '-'
			)
		);
		if ( ! $is_noted ) {
			return false;
		}
		( new EcpayMetaKeys( $order ) )->add_handled_trade_no( $trade_no );
		return true;
	}

	/**
	 * 是否為付款成功通知（取號通知不算）
	 *
	 * @param array<string, mixed> $decrypted ReturnURL 解密後的 Data
	 * @return bool
	 */
	private static function is_paid_notice( array $decrypted ): bool {
		return 1 === (int) ( $decrypted['RtnCode'] ?? 0 ) && ! OfflinePaymentManager::is_code_issued_notice( $decrypted );
	}

	/**
	 * 訂單上是否已有這一筆的收款紀錄
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no MerchantTradeNo
	 * @return bool
	 */
	public static function is_recorded( \WC_Order $order, string $trade_no ): bool {
		$detail   = ( new EcpayMetaKeys( $order ) )->get_payment_detail();
		$recorded = \is_array( $detail['OrderInfo'] ?? null ) ? ( $detail['OrderInfo']['MerchantTradeNo'] ?? '' ) : '';
		return 1 === (int) ( $detail['RtnCode'] ?? 0 ) && $trade_no === $recorded;
	}

	// endregion

	// region helpers

	/**
	 * 由解密後的 Data 取出 MerchantTradeNo（站內付為巢狀 OrderInfo.MerchantTradeNo，亦容錯扁平）
	 *
	 * @param array<string, mixed> $decrypted 解密後的 Data
	 * @return string MerchantTradeNo
	 */
	private function extract_trade_no( array $decrypted ): string {
		$order_info = $decrypted['OrderInfo'] ?? [];
		if ( \is_array( $order_info ) && isset( $order_info['MerchantTradeNo'] ) ) {
			return (string) $order_info['MerchantTradeNo'];
		}
		return (string) ( $decrypted['MerchantTradeNo'] ?? '' );
	}

	/**
	 * 傳輸層失敗時，若外層帶有可識別的 MerchantTradeNo 則記錄 order note
	 *
	 * 傳輸層失敗時 Data 通常無法解密，外層 JSON 可能含明文 MerchantTradeNo（容錯）。
	 *
	 * @param array<string, mixed> $params     外層參數
	 * @param int                  $trans_code TransCode
	 * @param string               $trans_msg  TransMsg
	 * @return void
	 */
	private function add_trans_fail_note( array $params, int $trans_code, string $trans_msg ): void {
		$trade_no = (string) ( $params['MerchantTradeNo'] ?? '' );
		if ( '' === $trade_no ) {
			return;
		}
		$order = EcpayMetaKeys::get_order_by_trade_no( $trade_no );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}
		$order->add_order_note(
			\sprintf( '綠界站內付傳輸層失敗，TransCode：%d，TransMsg：%s', $trans_code, $trans_msg )
		);
	}

	/** @return string ReturnURL（付款結果通知，JSON POST） */
	public static function get_return_url(): string {
		return \site_url( 'wp-json/power-checkout/ecpay/ecpg/return', 'https' );
	}

	/**
	 * 純文字回應（HTTP 200，非 JSON）
	 *
	 * 透過 rest_pre_echo_response 過濾把 body 直接輸出為純文字，避免 WP 序列化為 JSON。
	 *
	 * @param string $text 回應內容
	 * @return \WP_REST_Response
	 */
	private static function text_response( string $text = self::RESPONSE_OK ): \WP_REST_Response {
		$response = new \WP_REST_Response( $text, 200 );
		$response->header( 'Content-Type', 'text/plain; charset=utf-8' );
		\add_filter(
			'rest_pre_echo_response',
			static function ( $result, $server, $request ) use ( $text ) {
				$route = $request->get_route();
				if ( \is_string( $route ) && \str_contains( $route, 'power-checkout/ecpay/ecpg/' ) ) {
					echo $text; // phpcs:ignore
					return null;
				}
				return $result;
			},
			10,
			3
		);
		return $response;
	}

	// endregion
}
