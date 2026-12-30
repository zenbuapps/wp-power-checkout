<?php

declare ( strict_types = 1 );

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentCapabilitiesDTO;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\ProviderMetaDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderCreationStrategy;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\PaymentMode;
use J7\PowerCheckout\Domains\Payment\Shared\Exceptions\DispatchException;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\EmbeddedPaymentPanel;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\BlocksIntegration;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Domains\Payment\Shared\Interfaces\IEmbeddedPaymentProvider;
use J7\PowerCheckout\Domains\Payment\Shared\Interfaces\IGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Utils\GatewayUtils;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\EmbeddedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\RedirectSettingsDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Payment\CreateSdkPaymentDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Payment\PaymentDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\ApiClient;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\WebHook;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\EmbeddedPendingManager;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\EmbeddedSyncManager;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\SlpReconcileJob;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Abstracts\PaymentGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\ErrorCode as SlpErrorCode;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\ResponseStatus;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Exceptions\RequestException;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedAttempt;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedReference;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Enums\Mode;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;

/**
 * SHOPLINE Payments 嵌入式（站內付，JS SDK + trade/payment/create）
 *
 * 流程（計劃流程 B）：
 *  1. process_payment：只寫 _pc_slp_embedded_pending，回 order-received（不打 API）
 *  2. order-received：localize SDK 掛載資料 → 前端 POST /pay/{id}/dispatch（init）取 SDK 初始化參數
 *  3. 顧客按付款 → SDK createPayment() 取 paySession → dispatch（confirm）→ 後端 trade/payment/create
 *     → 回 nextAction（原樣 JSON 字串，R6）→ 前端 payment.pay(nextAction) → 3DS / 導回 order-received
 *  4. 結果以 trade.* webhook（共用既有 /power-checkout/slp/webhook，ASM-3）或 order-received 主動查詢為準
 *
 * 商店憑證（merchantId / apiKey / clientKey / signKey / mode）共用導轉式 RedirectSettingsDTO（藍圖 §9 修正 3），
 * 本 gateway 設定只放顯示欄位（EmbeddedSettingsDTO）。第一版只開信用卡（含分期；ASM-4）。
 */
final class EmbeddedGateway extends PaymentGateway implements IGateway, IEmbeddedPaymentProvider {

	/** @var string 付款方式 ID */
	public const ID = 'shopline_payment_embedded';

	/**
	 * @var string SLP 官方 SDK CDN（藍圖 §9 修正 10）
	 * 官方只提供 major 版本路徑 /sdk/v1/，無法鎖定精確版本；刻意不改用 npm 打包（以官方 CDN 為準）。
	 * @see .claude/skills/shopline-payments-v1/references/embedded-sdk.md §1
	 */
	public const SDK_URL = 'https://cdn.shoplinepayments.com/sdk/v1/payment-web.js';

	/** @var string 前端 SDK 收銀台容器 id */
	public const CONTAINER_ID = 'pc-slp-embedded-container';

	/** @var string process_payment 已執行、等待前端 SDK 付款的標記 */
	public const PENDING_META_KEY = '_pc_slp_embedded_pending';

	/** @var string confirm 防雙擊鎖 transient 前綴 */
	public const LOCK_PREFIX = 'pc_slp_emb_lock_';

	/** @var int 交易建立後，多久內不可再送出（秒） */
	private const LOCK_TTL = 30;

	/** @var int 建立交易期間的鎖秒數，須大於 Requester 的請求逾時（60 秒），否則請求還沒結束就能再送一次 */
	private const SENDING_LOCK_TTL = 90;

	/** @var int paySession 長度上限（bytes） */
	public const MAX_PAY_SESSION_BYTES = 10240;

	/** @var int webhook 簽章 timestamp 容差（毫秒，與既有 WebHook 一致） */
	private const SIGNATURE_TOLERANCE_MS = 300000;

	/** @var string 前端 localize 物件名稱 */
	public const LOCALIZE_NAME = 'power_checkout_slp_embedded_data';

	/** @var string 付款方式 ID */
	public $id = self::ID;

	/** @var string 後台顯示付款方式標題 */
	public $method_title = 'SHOPLINE Payments（嵌入支付）';

	/** @var string 後台顯示付款方式描述 */
	public $method_description = '顧客於本站內以 SHOPLINE Payments 收銀台輸入信用卡完成付款（支援分期），商店憑證共用 SHOPLINE Payments（跳轉支付）設定';

	// region 可用性

	/**
	 * 是否可用：TWD + 導轉式商店憑證齊全 + 父類（啟用 / 金額範圍）
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( \is_admin() ) {
			return parent::is_available();
		}

		if ( 'TWD' !== \get_woocommerce_currency() || ! $this->has_store_credentials() ) {
			return false;
		}

		return parent::is_available();
	}

	/**
	 * 導轉式商店憑證是否齊全（merchantId / apiKey / clientKey）
	 *
	 * @return bool
	 */
	public function has_store_credentials(): bool {
		$settings = RedirectSettingsDTO::instance();
		return '' !== $settings->merchantId && '' !== $settings->apiKey && '' !== $settings->clientKey;
	}

	// endregion

	// region 付款流程

	/**
	 * 結帳：只標記待付款，回 order-received（SDK 在該頁掛載；不打 API）
	 *
	 * @param \WC_Order $order 訂單
	 * @return string
	 */
	protected function before_process_payment( \WC_Order $order ): string {
		$order->update_meta_data( self::PENDING_META_KEY, 'yes' );
		$order->save();

		return $this->get_return_url( $order );
	}

	/**
	 * 於 order-received 頁 render 前執行（before_page_render 已驗 order_key + needs_payment）
	 *
	 *  1. 已建立交易（伺服器端 _pc_payment_identity）→ 主動查詢一次補單（節流、never-throw）
	 *  2. 仍需付款 → localize 前端 SDK 掛載資料；最近一次查詢為處理中 → 標記 awaiting，前端不再渲染收銀台（防重複扣款）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	protected function before_order_received( \WC_Order $order ): void {
		$last_payment = null;
		try {
			$sync = new EmbeddedSyncManager( $this, $order );
			$sync->sync();
			$last_payment = $sync->last_payment;
		} catch ( \Throwable $e ) {
			$this->logger( "❌ {$this->title} order-received 主動查詢發生錯誤<br>{$e->getMessage()}", 'error', [], 5 );
		}

		$fresh = \wc_get_order( $order->get_id() );
		if ( ! $fresh instanceof \WC_Order || ! $fresh->needs_payment() ) {
			return;
		}

		if ( ! $this->has_store_credentials() ) {
			$this->logger( "⚠️ {$this->title} 商店憑證未設定（共用 SHOPLINE Payments 導轉式設定），無法渲染收銀台", 'warning', [], 0, false );
			return;
		}

		SettingTabService::enqueue_vue_app();
		\wp_localize_script(
			SettingTabService::$handle,
			self::LOCALIZE_NAME,
			[
				'dispatch_url'          => \get_rest_url( null, "power-checkout/v1/pay/{$fresh->get_id()}/dispatch" ),
				'order_id'              => (string) $fresh->get_id(),
				'order_key'             => $fresh->get_order_key(),
				'sdk_url'               => self::SDK_URL,
				'container_id'          => self::CONTAINER_ID,
				'order_received_url'    => $this->get_return_url( $fresh ),
				'awaiting_confirmation' => self::is_awaiting( $fresh, $last_payment ) ? 'yes' : 'no',
				'panel'                 => EmbeddedPaymentPanel::get_texts(),
			]
		);
	}

	/**
	 * 顧客付款期間訂單被逾時自動取消：回到訂單完成頁時仍要確認付款結果
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	protected function before_cancelled_order_received( \WC_Order $order ): void {
		$this->before_order_received( $order ); // 查詢後訂單仍不需付款，不會顯示付款表單
	}

	/**
	 * 兩段式 dispatch（由 PaymentDispatchApiService 呼叫；REST 層已驗 order_key / gateway / needs_payment）
	 *
	 * @param \WC_Order            $order   訂單
	 * @param array<string, mixed> $payload 前端參數（無 pay_session → init；有 → confirm；action=check → 查詢這次付款的結果）
	 * @return array<string, mixed>
	 * @throws DispatchException 參數錯誤（400）/ 重複送出（409）
	 * @throws \Throwable 憑證未設定等（REST 層回 500 通用訊息）
	 */
	public function dispatch( \WC_Order $order, array $payload ): array {
		if ( 'check' === ( $payload['action'] ?? '' ) ) {
			return $this->dispatch_check( $order );
		}

		if ( ! \array_key_exists( 'pay_session', $payload ) ) {
			return $this->dispatch_init( $order );
		}

		return $this->dispatch_confirm( $order, $payload['pay_session'] );
	}

	/**
	 * Init 階段：回 SDK 初始化參數（不建單、不打 API；金額一律後端算）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed>
	 * @throws \RuntimeException 商店憑證未設定
	 */
	private function dispatch_init( \WC_Order $order ): array {
		if ( ! $this->has_store_credentials() ) {
			throw new \RuntimeException( 'SHOPLINE Payments 商店憑證未設定（merchantId / apiKey / clientKey）' );
		}

		$settings = RedirectSettingsDTO::instance();
		$sdk      = [
			'clientKey'         => $settings->clientKey,
			'merchantId'        => $settings->merchantId,
			'paymentMethod'     => CreateSdkPaymentDTO::PAYMENT_METHOD,
			'currency'          => 'TWD',
			'amount'            => CreateSdkPaymentDTO::to_cents( (float) $order->get_total() ),
			'env'               => Mode::TEST->value === $settings->mode ? 'sandbox' : 'production',
			'language'          => 'zh_TW' === \get_locale() ? 'zh-TW' : 'en',
			'installmentCounts' => self::get_installment_counts( $settings ),
		];
		if ( '' !== $settings->platformId ) {
			$sdk['platformId'] = $settings->platformId;
		}

		return [
			'mode'     => PaymentMode::CLIENT_SDK->value,
			'provider' => self::ID,
			'phase'    => 'init',
			'sdk'      => $sdk,
		];
	}

	/**
	 * Check 階段：付款元件回報錯誤時，向 SLP 確認這次付款實際的結果（元件的錯誤不代表沒有扣款，例：網路中斷）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed> state：done=訂單已不需付款、failed=明確失敗、unpaid=還沒扣款、waiting=結果未定
	 */
	private function dispatch_check( \WC_Order $order ): array {
		$status = $this->query_previous( $order );
		$state  = match ( true ) {
			! $order->needs_payment()                    => 'done',
			EmbeddedAttempt::is_failed_status( $status )  => 'failed',
			EmbeddedAttempt::is_payable_status( $status ) => 'unpaid',
			default                                      => 'waiting',
		};
		if ( \in_array( $state, [ 'failed', 'unpaid' ], true ) ) {
			\delete_transient( self::LOCK_PREFIX . $order->get_id() ); // 已知沒有扣款，不必等鎖過期
		}

		return [
			'mode'     => PaymentMode::CLIENT_SDK->value,
			'provider' => self::ID,
			'phase'    => 'check',
			'state'    => $state,
		];
	}

	/**
	 * Confirm 階段：以 paySession 建立付款交易，回 nextAction（原樣 JSON 字串）
	 *
	 * @param \WC_Order $order       訂單
	 * @param mixed     $pay_session SDK paySession（前端送來，未驗證）
	 * @return array<string, mixed>
	 * @throws DispatchException 參數錯誤（400）/ 已付款或重複送出 / 上一筆結果未定（409）/ SLP 拒絕或沒有明確結果（424）
	 * @throws RequestException 只在內部使用，會轉成 DispatchException
	 */
	private function dispatch_confirm( \WC_Order $order, mixed $pay_session ): array {
		if ( ! \is_string( $pay_session ) || '' === \trim( $pay_session ) || \strlen( $pay_session ) > self::MAX_PAY_SESSION_BYTES ) {
			throw new DispatchException(
				ErrorCode::VALIDATION,
				\__( '付款資料格式錯誤，請重新整理頁面後再試', 'power_checkout' ),
				400
			);
		}

		$this->assert_not_locked( $order );
		$this->assert_previous_resolved( $order );

		$this->record_exception_to_order_note( $order );
		[ $reference, $is_reused ] = $this->claim( $order );
		try {
			try {
				$result = $this->create_trade( $order, $pay_session, $reference );
			} catch ( RequestException $e ) {
				if ( ! self::is_duplicate_order_error( $e ) || ! $is_reused ) {
					throw $e;
				}
				// 沿用的編號對方已建立過交易，但 nextAction 沒收到、無法接續。扣款由瀏覽器 pay( nextAction ) 發起，那一筆不會扣款，改用新編號
				$order->add_order_note( "{$this->method_title} 上一次的交易其實已建立但沒有付款（referenceOrderId: {$reference}），改用新編號重新建立" );
				$reference = EmbeddedReference::next( $order );
				EmbeddedAttempt::save( $order, $reference );
				$result = $this->create_trade( $order, $pay_session, $reference );
			}
		} catch ( \Throwable $e ) {
			$this->fail_create( $order, $e );
		}

		// 官方：沒有 nextAction 代表建單失敗，不可呼叫 pay()
		if ( null === $result['next_action'] ) {
			$this->fail_without_next_action( $order, $reference, $result );
		}

		\set_transient( self::LOCK_PREFIX . $order->get_id(), 1, self::LOCK_TTL );
		$this->record_trade( $order, $reference, $result['trade_order_id'] );

		return [
			'mode'        => PaymentMode::CLIENT_SDK->value,
			'provider'    => self::ID,
			'phase'       => 'confirm',
			'next_action' => $result['next_action'],
		];
	}

	/**
	 * @param \WC_Order $order       訂單
	 * @param string    $pay_session SDK paySession
	 * @param string    $reference   referenceOrderId
	 * @return array{trade_order_id: string, status: string, next_action: string|null, payment_msg: string}
	 * @throws RequestException 請求失敗
	 */
	private function create_trade( \WC_Order $order, string $pay_session, string $reference ): array {
		return ( new ApiClient( $this, $order ) )->create_sdk_payment(
			CreateSdkPaymentDTO::create( $order, $pay_session, $this->get_return_url( $order ), $reference )
		);
	}

	/**
	 * 取得送出權並決定這次的 referenceOrderId（鎖內完成，兩個分頁同時按只有一個能送）
	 *
	 * SLP 拒絕重複單號（1001），所以每次付款都用新編號；只有上一次建立交易沒有收到明確結果時沿用原編號，
	 * 避免對方其實已建立、又多出一筆交易。
	 *
	 * @param \WC_Order $order 訂單（就地更新為最新內容）
	 * @return array{string, bool} referenceOrderId、是否沿用上一次的編號
	 * @throws DispatchException 已付款或重複送出（409）
	 */
	private function claim( \WC_Order $order ): array {
		EmbeddedPendingManager::reset( $order ); // 前面的付款都已確認過，這次重新計算等待時間
		return OrderLock::run(
			$order,
			OrderLock::PAYMENT,
			function () use ( $order ): array {
				$this->assert_not_locked( $order );
				// 已付款 / 無需付款的訂單不可再建交易（REST 層已擋；此處為 gateway 層防線，防過期分頁重複扣款）
				self::assert_payable( $order );
				\set_transient( self::LOCK_PREFIX . $order->get_id(), 1, self::SENDING_LOCK_TTL );

				$attempt   = EmbeddedAttempt::from_order( $order );
				$is_reused = $attempt->is_create_unknown();
				$reference = $is_reused ? $attempt->reference : EmbeddedReference::next( $order );
				EmbeddedAttempt::save( $order, $reference );
				return [ $reference, $is_reused ];
			}
		);
	}

	/**
	 * 上一筆交易還沒有明確結果時不可再建立新交易
	 *
	 * 查不到結果時最多擋 EmbeddedAttempt::WAIT，避免把顧客卡住；已知處理中則等到有結果為止。
	 *
	 * @param \WC_Order $order 訂單（就地更新為最新內容）
	 * @return void
	 * @throws DispatchException 已付款或結果未定（409）
	 */
	private function assert_previous_resolved( \WC_Order $order ): void {
		self::assert_payable( $order );
		$trade   = ( new MetaKeys( $order ) )->get_payment_identity();
		$attempt = EmbeddedAttempt::from_order( $order );
		if ( '' === $trade || ( $trade === $attempt->trade && EmbeddedAttempt::is_failed_status( $attempt->status ) ) ) {
			return;
		}

		$status = $this->query_previous( $order );
		self::assert_payable( $order );
		if ( EmbeddedAttempt::is_payable_status( $status ) || ( '' === $status && ! ( $trade === $attempt->trade && $attempt->is_recent() ) ) ) {
			return;
		}
		throw new DispatchException(
			ErrorCode::CONFLICT,
			'' === $status
				? \__( '正在確認上一次付款的結果，這次沒有送出。請稍候幾分鐘後重新載入本頁，請勿重複付款。若一直沒有結果，約 30 分鐘後可重新付款。', 'power_checkout' )
				: \__( '正在確認上一次付款的結果，這次沒有送出。請稍候幾分鐘後重新載入本頁，請勿重複付款。', 'power_checkout' ),
			409
		);
	}

	/**
	 * 查詢上一筆交易並認列
	 *
	 * @param \WC_Order $order 訂單（就地更新為最新內容）
	 * @return string SLP 狀態；空字串 = 沒有交易或查不到結果
	 */
	private function query_previous( \WC_Order $order ): string {
		$sync = new EmbeddedSyncManager( $this, $order );
		$sync->sync( false );
		OrderLock::reload( $order );
		return $sync->last_payment->status ?? '';
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return void
	 * @throws DispatchException 訂單已付款或無需付款（409）
	 */
	private static function assert_payable( \WC_Order $order ): void {
		if ( self::ID !== $order->get_payment_method() || ! $order->needs_payment() ) {
			throw new DispatchException( ErrorCode::CONFLICT, \__( '訂單已付款或無需付款', 'power_checkout' ), 409 );
		}
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return void
	 * @throws DispatchException 剛送出過（409）
	 */
	private function assert_not_locked( \WC_Order $order ): void {
		if ( \get_transient( self::LOCK_PREFIX . $order->get_id() ) ) {
			throw new DispatchException( ErrorCode::CONFLICT, \__( '付款處理中，請勿重複送出', 'power_checkout' ), 409 );
		}
	}

	/**
	 * 建立交易失敗：釋放鎖、留備註，並區分「明確拒絕」與「沒有明確結果」
	 *
	 * 一律回 4xx：5xx 的內容可能被 CDN 換掉，前端也把 5xx 視為結果不明。
	 *
	 * @param \WC_Order  $order 訂單
	 * @param \Throwable $e     原因
	 * @return never
	 * @throws DispatchException 沒有明確結果（424 NETWORK）、對方已有這個編號（409 CONFLICT）或明確拒絕（424 PROVIDER）
	 */
	private function fail_create( \WC_Order $order, \Throwable $e ): never {
		\delete_transient( self::LOCK_PREFIX . $order->get_id() );
		if ( $e instanceof RequestException && $e->is_unknown ) {
			$order->add_order_note( "⚠️ {$this->method_title} 建立交易時沒有收到明確結果：{$e->getMessage()}。顧客再次付款時會沿用同一個編號，不會建立第二筆交易" );
			$error = self::unknown_result();
		} else {
			EmbeddedAttempt::clear( $order );
			$order->add_order_note( "❌ {$this->method_title} 建立交易失敗：{$e->getMessage()}" );
			$error = self::is_duplicate_order_error( $e ) ? new DispatchException(
				ErrorCode::CONFLICT,
				\__( '此訂單的付款交易已存在，請重新整理頁面後再試；若仍無法付款請聯繫商家', 'power_checkout' ),
				409
			) : self::rejected();
		}
		throw $error;
	}

	/**
	 * 回應沒有 nextAction：不可呼叫 pay()
	 *
	 * @param \WC_Order                                                                                    $order     訂單
	 * @param string                                                                                       $reference referenceOrderId
	 * @param array{trade_order_id: string, status: string, next_action: string|null, payment_msg: string} $result    建立結果
	 * @return never
	 * @throws DispatchException 一律拋出
	 */
	private function fail_without_next_action( \WC_Order $order, string $reference, array $result ): never {
		\delete_transient( self::LOCK_PREFIX . $order->get_id() );
		$order->add_order_note(
			\sprintf(
				'❌ %1$s 建立交易失敗：回應無 nextAction（tradeOrderId: %2$s，狀態: %3$s）%4$s',
				$this->method_title,
				$result['trade_order_id'],
				$result['status'],
				'' !== $result['payment_msg'] ? "<br>{$result['payment_msg']}" : ''
			)
		);
		if ( EmbeddedAttempt::is_payable_status( $result['status'] ) ) {
			EmbeddedAttempt::clear( $order );
			throw self::rejected();
		}

		// 回應不完整或狀態為處理中 / 成功：結果不明
		$this->record_trade( $order, $reference, $result['trade_order_id'] );
		throw self::unknown_result();
	}

	/**
	 * 建立後即寫入，供 webhook / order-received 主動查詢找單（伺服器端值，非前端帶入）
	 *
	 * @param \WC_Order $order     訂單
	 * @param string    $reference referenceOrderId
	 * @param string    $trade     tradeOrderId
	 * @return void
	 */
	private function record_trade( \WC_Order $order, string $reference, string $trade ): void {
		if ( '' === $trade ) {
			return;
		}
		( new MetaKeys( $order ) )->update_payment_identity( $trade );
		EmbeddedAttempt::save( $order, $reference, $trade );
		EmbeddedSyncManager::reset_throttle( $order->get_id() );
		SlpReconcileJob::schedule( $order, $trade );
		$order->add_order_note( "{$this->method_title} 交易已建立，等待顧客完成付款（tradeOrderId: {$trade}）" );
	}

	/** @return DispatchException 沒有收到明確結果；前端顯示「付款確認中」 */
	private static function unknown_result(): DispatchException {
		return new DispatchException( ErrorCode::NETWORK, \__( '沒有收到付款結果，正在確認中。請重新載入本頁查看訂單狀態，請勿重複付款。', 'power_checkout' ), 424 );
	}

	/** @return DispatchException SLP 明確拒絕（不外洩原始訊息，細節在訂單備註） */
	private static function rejected(): DispatchException {
		return new DispatchException( ErrorCode::PROVIDER, \__( '付款處理失敗，請稍後再試或聯繫商家', 'power_checkout' ), 424 );
	}

	/**
	 * 主動查詢交易並補單（後台 / 程式呼叫；不節流）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed> { result: ReturnSyncResult::value, status: SLP 付款狀態 }
	 */
	public function query_trade( \WC_Order $order ): array {
		$sync   = new EmbeddedSyncManager( $this, $order );
		$result = $sync->sync( false );

		return [
			'result' => $result->value,
			'status' => null !== $sync->last_payment && isset( $sync->last_payment->status ) ? $sync->last_payment->status : '',
		];
	}

	// endregion

	// region 退款（重用既有 ApiClient::create_refund；與導轉式同一套規則）

	/**
	 * 能否退款（admin 點退款時，WC 先呼叫此方法做能力檢查）
	 *
	 * @param int        $order_id 訂單 ID
	 * @param float|null $amount   退款金額
	 * @param string     $reason   退款原因
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|\WP_Error {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || ! $amount ) {
			return false;
		}

		try {
			return PaymentDTO::from_order( $order )->get_payment_method()->can_refund( $order, (float) $amount );
		} catch ( \Throwable $e ) {
			$this->logger( "❌ #{$order_id} 退款失敗： {$e->getMessage()}", 'error', [], 5, false );
			return NormalizedError::from(
				ErrorCode::UNKNOWN,
				\__( '退款失敗，詳情請查閱 log 紀錄', 'power_checkout' ),
				[
					'provider'    => $this->id,
					'raw_message' => $e->getMessage(),
				]
			);
		}
	}

	/**
	 * 退款 API 發送（woocommerce_order_refunded 觸發；失敗走共用 fail_gateway_refund）
	 *
	 * @param int $order_id  訂單 id
	 * @param int $refund_id 退款 id
	 * @return void
	 */
	public function process_gateway_refund( int $order_id, int $refund_id ): void {
		if ( ! $this->is_this_gateway( $order_id ) ) {
			return;
		}

		$refund = \wc_get_order( $refund_id );
		if ( ! $refund instanceof \WC_Order_Refund || ! $refund->get_refunded_payment() ) {
			return; // 手動退款不打 API
		}

		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		global $wpdb;
		try {
			$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore
			$reason       = $refund->get_reason();
			$response_dto = ( new ApiClient( $this, $order ) )->create_refund( (float) $refund->get_amount(), $reason );
			RedirectGateway::handle_refund_response( $response_dto, $order, $reason );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore
			$raw_code = 0 !== $e->getCode() ? (string) $e->getCode() : null;
			self::fail_gateway_refund( $order, $refund, $this->method_title, $e->getMessage(), $raw_code );
		}
	}

	// endregion

	// region webhook（ASM-3：共用既有 /power-checkout/slp/webhook；此處只提供契約一致的驗簽）

	/**
	 * 以導轉式 signKey 驗 SLP webhook 簽章（HMAC-SHA256 of "{timestamp}.{body}"，timestamp 容差 5 分鐘）
	 *
	 * Fail-closed：signKey / sign / timestamp 缺任一即 false；不因 local 環境略過。
	 *
	 * @param \WP_REST_Request $request 回呼請求
	 * @return bool
	 */
	public function verify_callback( \WP_REST_Request $request ): bool {
		$sign_key  = RedirectSettingsDTO::instance()->signKey;
		$timestamp = (string) $request->get_header( 'timestamp' );
		$sign      = (string) $request->get_header( 'sign' );
		if ( '' === $sign_key || '' === $sign || ! \ctype_digit( $timestamp ) ) {
			return false;
		}

		if ( \abs( \time() * 1000 - (int) $timestamp ) > self::SIGNATURE_TOLERANCE_MS ) {
			return false;
		}

		return \hash_equals( \hash_hmac( 'sha256', "{$timestamp}.{$request->get_body()}", $sign_key ), $sign );
	}

	// endregion

	// region 設定 / 註冊

	/**
	 * 設定（只有顯示欄位；憑證共用導轉式）
	 *
	 * @param bool $with_default 是否含預設值（嵌入式設定無憑證欄位，兩者相同）
	 * @return array<string, mixed>
	 */
	public static function get_settings( bool $with_default = true ): array {
		return [
			...EmbeddedSettingsDTO::instance()->to_array(),
			// 與導轉式共用同一個 SHOPLINE Payments icon
			'icon' => RedirectSettingsDTO::DEFAULT_ICON,
		];
	}

	/**
	 * Provider meta：client-sdk；refund / partial_refund / query（方法層級：覆寫 process_refund / query_trade）
	 *
	 * @return ProviderMetaDTO
	 */
	public function get_provider_meta(): ProviderMetaDTO {
		return new ProviderMetaDTO(
			id: self::ID,
			payment_mode: PaymentMode::CLIENT_SDK,
			order_creation_strategy: OrderCreationStrategy::PRE_CREATE_PENDING,
			capabilities: new PaymentCapabilitiesDTO(
				refund: true,
				partial_refund: true,
				capture: false,
				void: false,
				query: true,
				recurring: false,
			),
		);
	}

	/**
	 * 初始化（gateway 啟用時由 ProviderRegister 呼叫）
	 *
	 * 藍圖 §9 修正 2：既有 SLP webhook 只在 RedirectGateway::init() 註冊，只開嵌入式時端點會不存在；
	 * 此處也呼叫 WebHook::instance()（singleton，與導轉式同時啟用時冪等）。
	 *
	 * @return void
	 */
	public static function init(): void {
		WebHook::instance();

		if ( \did_action( 'woocommerce_blocks_loaded' ) ) {
			self::register_checkout_blocks();
		} else {
			\add_action( 'woocommerce_blocks_loaded', [ __CLASS__, 'register_checkout_blocks' ] );
		}
	}

	/**
	 * 註冊區塊結帳付款方式（block 階段只選付款方式；SDK 收銀台在 order-received 頁掛載）
	 *
	 * @return void
	 */
	public static function register_checkout_blocks(): void {
		\add_action(
			'woocommerce_blocks_payment_method_type_registration',
			function ( PaymentMethodRegistry $payment_method_registry ): void {
				if ( ! \class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
					return;
				}

				if ( ! \class_exists( GatewayUtils::class ) ) {
					require_once Plugin::$dir . '/inc/classes/Domains/Payment/Shared/Utils/GatewayUtils.php';
				}

				$gateway = GatewayUtils::get_gateway( self::ID );
				if ( $gateway instanceof AbstractPaymentGateway ) {
					$payment_method_registry->register( new BlocksIntegration( $gateway ) );
				}
			}
		);
	}

	// endregion

	/**
	 * SDK 分期期數（共用導轉式信用卡分期設定；"0" = 不分期）
	 *
	 * @param RedirectSettingsDTO $settings 導轉式設定
	 * @return array<int, string>
	 */
	private static function get_installment_counts( RedirectSettingsDTO $settings ): array {
		$counts = $settings->paymentMethodOptions['CreditCard']['installmentCounts'] ?? [ '0' ];
		$counts = \array_map( 'strval', $counts );
		return [] === $counts ? [ '0' ] : $counts;
	}

	/**
	 * SLP 是否回「重複下單」（1001 referenceOrderId 重複 / 1006 referenceId 重複）
	 *
	 * @param \Throwable $e 建立交易時的例外（Requester 以 SLP 錯誤碼為 exception code）
	 * @return bool
	 */
	private static function is_duplicate_order_error( \Throwable $e ): bool {
		return \in_array( (string) $e->getCode(), [ SlpErrorCode::E_1001->value, SlpErrorCode::E_1006->value ], true );
	}

	/**
	 * 上一筆付款的結果是否未定（此時不可再渲染收銀台，避免重複扣款）
	 *
	 * 節流跳過查詢時用上次查到的狀態；從來沒查到過（查詢失敗）則只在送出後的等待時間內視為未定。
	 *
	 * @param \WC_Order       $order   訂單
	 * @param PaymentDTO|null $payment 這次的查詢結果
	 * @return bool
	 */
	private static function is_awaiting( \WC_Order $order, ?PaymentDTO $payment ): bool {
		$attempt = EmbeddedAttempt::from_order( $order );
		$status  = $payment->status ?? $attempt->status;
		return '' === $status ? '' !== $attempt->trade && $attempt->is_recent() : ! EmbeddedAttempt::is_payable_status( $status );
	}
}
