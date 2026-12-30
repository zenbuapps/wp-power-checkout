<?php

declare ( strict_types = 1 );

namespace J7\PowerCheckout\Domains\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Refund\CreateRefundDTO;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\OrderUtils;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/** ProviderRegister 註冊付款方式 */
final class ProviderRegister {

	/** @var array<string, string> $gateway_services [id, class] */
	private static array $gateway_services = [
		ShoplinePayment\Services\RedirectGateway::ID      => ShoplinePayment\Services\RedirectGateway::class,
		ShoplinePayment\Services\EmbeddedGateway::ID      => ShoplinePayment\Services\EmbeddedGateway::class,
		EcpayAIO\Services\AioRedirectGateway::ID          => EcpayAIO\Services\AioRedirectGateway::class,
		Ecpg\Services\EcpgGateway::ID                     => Ecpg\Services\EcpgGateway::class,
		NewebpayMpg\Services\MpgRedirectGateway::ID       => NewebpayMpg\Services\MpgRedirectGateway::class,
		Payuni\Services\PayuniUppGateway::ID              => Payuni\Services\PayuniUppGateway::class,
		PayuniUniEmbed\Services\PayuniUniEmbedGateway::ID => PayuniUniEmbed\Services\PayuniUniEmbedGateway::class,
		Paynow\Services\PaynowGateway::ID                 => Paynow\Services\PaynowGateway::class,
		TcatPay\Services\TcatPayGateway::ID               => TcatPay\Services\TcatPayGateway::class,
		Linepay\Services\LinepayGateway::ID               => Linepay\Services\LinepayGateway::class,
		PayuniSubscription\Services\PayuniSubscriptionGateway::ID => PayuniSubscription\Services\PayuniSubscriptionGateway::class,
	];

	/** Register hooks */
	public static function register_hooks(): void {
		Shared\Services\PaymentApiService::register_hooks();
		Shared\Services\PaymentDispatchApiService::register_hooks();
		Shared\Services\PaymentInfoView::register_hooks();
		Shared\Helpers\EmbeddedPaymentPanel::register_hooks();
		Shared\Services\PaymentReminderJob::register_hooks();
		Shared\Services\UnexpiredCodeOrderKeeper::register_hooks();
		Shared\Services\TimeoutCancelManager::register_hooks();
		Shared\Services\PendingPaymentActions::register_hooks();
		ShoplinePayment\Managers\SlpReconcileJob::register_hooks();

		\add_filter( 'woocommerce_payment_gateways', [ __CLASS__, 'add_method' ] );
		\add_filter( 'option_woocommerce_gateway_order', [ __CLASS__, 'keep_slp_gateways_adjacent' ] );
		\add_action( 'woocommerce_refund_created', [ __CLASS__, 'default_refund_reason' ], 10, 2 );
		\add_action( 'woocommerce_order_refunded', [ __CLASS__, 'add_order_note__manual_refund' ], 100, 2 );
		\add_action( 'admin_enqueue_scripts', [ __CLASS__, 'refund_script' ], 20 );
		\add_action( 'wc_payment_gateways_initialized', [ __CLASS__, 'gateway_register_di' ], 20 );

		// PAYUNi UNi Embed：綁卡授權回傳寫入買方 Token（credit_hash / credit_life）——
		// 無條件註冊（不依賴 gateway 啟用 / 實例化時序），確保 merchant_trade 授權成功後
		// 於前端 create-payment 流程或對帳補單情境皆能寫入買方 Token meta（絕不存卡號 / CVC）。
		\add_action(
			'payuni_uni_embed_after_merchant_trade',
			[ PayuniUniEmbed\Services\PayuniUniEmbedGateway::class, 'handle_after_merchant_trade' ],
			10,
			2
		);

		// 改用其他付款方式前，先確認上一筆付款；PAYUNi UNi Embed 背景對帳 —— 無條件註冊，金流停用後在途付款仍要能確認
		Shared\Services\PendingPaymentGuard::register_hooks();
		\add_filter( Shared\Services\PendingPaymentGuard::FILTER, [ PayuniUniEmbed\Services\PayuniUniEmbedGateway::class, 'get_pending_message' ], 10, 3 );
		PayuniUniEmbed\Managers\ReconcileJob::register_hooks();
		Shared\Services\PendingPaymentReconcileJob::register_hooks(); // 綠界、PayNow 站內付沒收到付款通知時的背景查詢
		PayuniUniEmbed\Services\BlocksCheckoutDefault::register_hooks();
		PayuniUniEmbed\Http\PayuniUniEmbedReturn::register_hooks(); // 3D 驗證期間金流被停用，顧客仍要能回到商店

		// PayNow Webhook（payment_result）NotifyURL + block 結帳整合 —— 無條件註冊（不依賴 gateway 啟用）。
		// 理由：PayNow 為 server-to-server Webhook（source of truth），端點須恆常可達並 always 回 200
		// （HMAC 驗簽 + provider 啟用判定在 callback 內完成）；block 整合由 GatewayUtils 守衛，未啟用時 no-op。
		Paynow\Http\PaynowCallback::register_hooks();
		Paynow\Http\PaynowSubmittedApi::register_hooks();
		// 上一筆 PayNow 付款結果未定時，擋下改用別家付款
		Shared\Services\PendingPaymentWindow::register_hooks();
		// 退款存檔時先記下「經由 PayNow 退款」，送出前就中斷時才說得清楚
		\add_action( 'woocommerce_create_refund', [ Paynow\Managers\RefundManager::class, 'mark_requested' ], 10, 2 );
		\add_filter( Shared\Services\PendingPaymentGuard::FILTER, [ Paynow\Services\PaynowGateway::class, 'get_pending_message' ], 10, 3 );
		// woocommerce_blocks_loaded 已觸發（如測試 bootstrap 已載入 WC Blocks）則立即註冊，
		// 否則 defer 至該 action（production 正常路徑：register_hooks 早於 blocks_loaded）。
		if ( \did_action( 'woocommerce_blocks_loaded' ) ) {
			Paynow\Services\PaynowGateway::register_checkout_blocks();
		} else {
			\add_action(
				'woocommerce_blocks_loaded',
				[ Paynow\Services\PaynowGateway::class, 'register_checkout_blocks' ]
			);
		}

		// 綠界站內付 ReturnURL + ATM / 超商取號 —— 無條件註冊（gateway 停用後，已取號的訂單仍會收到繳費通知）。
		Ecpg\Http\EcpgCallback::register_hooks();
		Ecpg\Managers\OfflinePaymentManager::register_hooks();
		// 上一筆綠界站內付結果未定時，擋下改用別家付款
		Shared\Services\PendingPaymentWindow::register_hooks();
		\add_filter( Shared\Services\PendingPaymentGuard::FILTER, [ Ecpg\Managers\PendingManager::class, 'get_pending_message' ], 10, 3 );

		// 上一筆 SHOPLINE 站內付結果未定時，擋下改用別家付款（跳轉付款不擋）
		\add_filter( Shared\Services\PendingPaymentGuard::FILTER, [ ShoplinePayment\Managers\EmbeddedPendingManager::class, 'get_pending_message' ], 10, 3 );

		// 黑貓PAY APN 端點 + Action Scheduler 補單 hook + block 結帳整合 —— 無條件註冊（同 PayNow：server-to-server
		// 通知端點須恆常可達，gateway 停用期間在途訂單仍須能補單；入帳一律以平台查詢為準；block 整合由 GatewayUtils 守衛，未啟用時 no-op）。
		TcatPay\Http\TcatPayCallback::register_hooks();
		TcatPay\Managers\TcatPayReconcileJob::register_hooks();
		// 改選別家後舊分頁才刷完卡導回；早於各金流的 before_page_render（10），避免又把顧客導去付款
		\add_action( 'wp', [ TcatPay\Services\TcatPayGateway::class, 'handle_return_after_switch' ], 5 );
		// 上一筆黑貓PAY 刷卡結果未定時，擋下改用別家付款
		Shared\Services\PendingPaymentWindow::register_hooks();
		\add_filter( Shared\Services\PendingPaymentGuard::FILTER, [ TcatPay\Services\TcatPayGateway::class, 'get_pending_message' ], 10, 3 );
		if ( \did_action( 'woocommerce_blocks_loaded' ) ) {
			TcatPay\Services\TcatPayGateway::register_checkout_blocks();
		} else {
			\add_action( 'woocommerce_blocks_loaded', [ TcatPay\Services\TcatPayGateway::class, 'register_checkout_blocks' ] );
		}

		// LINE Pay 直連：confirmUrl / cancelUrl 導回端點 + Action Scheduler 補單 hook + block 結帳整合 —— 無條件註冊
		// （gateway 停用期間已送出的付款請求仍須能 confirm / 補單；block 整合由 GatewayUtils 守衛，未啟用時 no-op）。
		Linepay\Http\LinepayReturnController::register_hooks();
		Linepay\Managers\LinepayReconcileJob::register_hooks();
		Linepay\Managers\WoompCompat::register_hooks();
		if ( \did_action( 'woocommerce_blocks_loaded' ) ) {
			Linepay\Services\LinepayGateway::register_checkout_blocks();
		} else {
			\add_action( 'woocommerce_blocks_loaded', [ Linepay\Services\LinepayGateway::class, 'register_checkout_blocks' ] );
		}

		// PAYUNi 信用卡定期定額：存 Token（付款成功 action）、WCS 排程續扣、續扣對帳、woomp 訂閱遷移 —— 無條件註冊
		// （gateway 停用期間已在途的續扣仍須能對帳；WCS 未啟用時這些 hook 永遠不會被觸發，不會 fatal）。
		PayuniSubscription\Managers\TokenManager::register_hooks();
		PayuniSubscription\Managers\RenewalManager::register_hooks();
		PayuniSubscription\Managers\RenewalReconcileJob::register_hooks();
		PayuniSubscription\Managers\LegacyMigrationManager::register_hooks();
		if ( \did_action( 'woocommerce_blocks_loaded' ) ) {
			PayuniSubscription\Services\PayuniSubscriptionGateway::register_checkout_blocks();
		} else {
			\add_action( 'woocommerce_blocks_loaded', [ PayuniSubscription\Services\PayuniSubscriptionGateway::class, 'register_checkout_blocks' ] );
		}

		foreach ( self::$gateway_services as $gateway_id => $gateway_service ) {
			if ( !ProviderUtils::is_enabled( $gateway_id ) ) {
				continue;
			}

			if ( \method_exists( $gateway_service, 'init' ) ) {
				/** @var callable $callable */
				$callable = [ $gateway_service, 'init' ];
				\call_user_func( $callable );
			}
		}
	}

	/** 將 Gateway 實例放到 ProviderUtils::$container 內 */
	public static function gateway_register_di( \WC_Payment_Gateways $gateways ): void {
		foreach ( self::$gateway_services as $gateway_id => $gateway_service ) {
			// 取得 WC_Payment_Gateways 單例
			$all_gateways = $gateways->payment_gateways();
			$gateway      = $all_gateways[ $gateway_id ] ?? null;
			// 同 id 可能是其他外掛的 gateway，或 filter 已移除，只放自家的
			if ( $gateway instanceof AbstractPaymentGateway && $gateway instanceof $gateway_service ) {
				ProviderUtils::$container[ $gateway_id ] = $gateway;
			} else {
				unset( ProviderUtils::$container[ $gateway_id ] );
			}
		}
	}

	/**
	 * 添加付款方式
	 *
	 * @param array<int|string, string> $methods 付款方式
	 * @return array<int|string, string>
	 */
	public static function add_method( array $methods ): array {
		foreach ( self::$gateway_services as $gateway_service ) {
			$methods[] = $gateway_service;
		}
		return $methods;
	}

	/**
	 * 讓 Shopline Payment 嵌入支付緊接在跳轉支付後面
	 *
	 * WC 依 option `woocommerce_gateway_order`（gateway id => 排序值）排列付款方式；
	 * 既有站台的排序裡沒有後來新增的嵌入式（會被排到最後），或被手動拖離。
	 * 讀取時把嵌入式移到跳轉式正後方並重新編號（0..n，避免同值互相覆蓋），
	 * 後台付款方式列表、WC 付款設定頁與結帳頁都會跟著相鄰。跳轉式不在排序裡時不動。
	 *
	 * @param mixed $ordering option 值
	 * @return mixed
	 */
	public static function keep_slp_gateways_adjacent( mixed $ordering ): mixed {
		$redirect_id = ShoplinePayment\Services\RedirectGateway::ID;
		$embedded_id = ShoplinePayment\Services\EmbeddedGateway::ID;

		if ( !\is_array( $ordering ) || !isset( $ordering[ $redirect_id ] ) || !\is_numeric( $ordering[ $redirect_id ] ) ) {
			return $ordering;
		}

		$numeric = \array_filter( $ordering, static fn ( $value ): bool => \is_numeric( $value ) );
		\asort( $numeric, SORT_NUMERIC );
		unset( $numeric[ $embedded_id ] );

		$result = [];
		$loop   = 0;
		foreach ( \array_keys( $numeric ) as $gateway_id ) {
			$result[ $gateway_id ] = $loop++;
			if ( $redirect_id === $gateway_id ) {
				$result[ $embedded_id ] = $loop++;
			}
		}

		// 非數值的值原樣保留（WC 只採用數值排序）
		foreach ( $ordering as $key => $value ) {
			if ( !\array_key_exists( $key, $result ) ) {
				$result[ $key ] = $value;
			}
		}

		return $result;
	}

	/**
	 * 修改預設的退款原因
	 *
	 * @param int                  $refund_id 退款ID
	 * @param array<string, mixed> $args      參數
	 */
    public static function default_refund_reason( int $refund_id, array $args ): void { // phpcs:ignore
		/** @var \WC_Order_Refund $refund */
		$refund = \wc_get_order( $refund_id );
		$reason = $refund->get_reason();

		if ( $reason ) {
			return;
		}

		$new_reason = CreateRefundDTO::get_default_reason( (float) $refund->get_amount() );

		$refund->set_reason( $new_reason );
		$refund->save();
	}


	/**
	 * 退款的 script
	 *
	 * @param string $hook 頁面 hook
	 */
	public static function refund_script( string $hook ): void {
		if ( !OrderUtils::is_order_detail( $hook ) ) {
			return;
		}
		SettingTabService::enqueue_vue_app();

		$order_id = OrderUtils::get_order_id( $hook );
		$order    = \wc_get_order( $order_id );
		if ( !$order instanceof \WC_Order ) {
			return;
		}

		// 要額外給前端的資料
		$obj_name = Plugin::$snake . '_order_data'; // power_checkout_order_data
		\wp_localize_script(
			SettingTabService::$handle,
			$obj_name,
			[
				'gateway' => [
					'id'              => $order->get_payment_method(),
					'method_title'    => $order->get_payment_method_title(),
					// 只有本外掛金流（AbstractPaymentGateway，含 woomp 相容的 LINE Pay 訂單）能線上退款；
					// 其他金流（cod、bacs…）前端不攔截，交回 WooCommerce 原生流程（issue #82）。
					'can_auto_refund' => self::can_auto_refund( $order ),
				],
				'order'   => [
					'id'                      => (string) $order->get_id(),
					'total'                   => \wc_price( (float) $order->get_total() ),
					'remaining_refund_amount' => \wc_price(
						(float) $order->get_remaining_refund_amount()
					),
				],

			]
		);
	}


	/**
	 * 訂單是否能由本外掛發動線上（自動）退款
	 *
	 * 與 REST /refund 的判斷一致：付款 gateway 必須是 AbstractPaymentGateway。
	 * woomp 建立的 LINE Pay 訂單 payment_method 同為 linepay，會解析到本外掛的 LinepayGateway。
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function can_auto_refund( \WC_Order $order ): bool {
		try {
			return \wc_get_payment_gateway_by_order( $order ) instanceof AbstractPaymentGateway;
		} catch ( \Throwable $e ) {
			return false;
		}
	}

	/**
	 * 手動退款就打 Order Note
	 *
	 * @param int $order_id  訂單 id
	 * @param int $refund_id 退款 id
	 *
	 * @return void
	 */
	public static function add_order_note__manual_refund( int $order_id, int $refund_id ): void {
		$refund = \wc_get_order( $refund_id );
		if ( !$refund instanceof \WC_Order_Refund ) {
			return;
		}
		if ( !$refund->get_refunded_payment() ) {
			$order = \wc_get_order( $order_id );
			if ( !$order instanceof \WC_Order ) {
				return;
			}
			$refund_amount = \wc_price( (float) $refund->get_amount() );
			$order->add_order_note( "手動退款 {$refund_amount} 元" );
		}
	}
}
