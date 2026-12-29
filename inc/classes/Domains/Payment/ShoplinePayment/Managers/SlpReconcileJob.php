<?php
/** SHOPLINE Payments 背景付款查詢。 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\TimeoutCancelManager;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Payment\PaymentDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\ApiClient;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\RedirectGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\ResponseStatus;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\StatusSource;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedReference;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/** 以 WooCommerce Action Scheduler 補查已建立的付款。 */
final class SlpReconcileJob {

	private const HOOK           = 'power_checkout_slp_reconcile';
	private const GROUP          = 'power-checkout';
	private const ENABLED_OPTION = 'power_checkout_slp_reconcile_enabled';

	/**
	 * SHOPLINE 兩個金流的 ID。啟用外掛時 WooCommerce 可能還沒載入，
	 * 讀取 Gateway 類別的常數會連帶載入 WC_Payment_Gateway 而發生致命錯誤，所以直接寫 ID。
	 *
	 * @var string[]
	 */
	private const GATEWAY_IDS = [ 'shopline_payment_redirect', 'shopline_payment_embedded' ];

	/** @var int[] 每次查詢前的延遲，首輪 1 分鐘，最後一輪約 6 小時。 */
	private const DELAYS = [ 60, 240, 600, 2700, 7200, 10800 ];

	/** 註冊背景查詢。 */
	public static function register_hooks(): void {
		\add_action( self::HOOK, [ self::class, 'run' ], 10, 3 );
	}

	/** 新安裝啟用。保留既有站台及手動設定的預設值。此時 WooCommerce 可能未啟用，不可使用依賴 WooCommerce 的類別。 */
	public static function activate(): void {
		foreach ( self::GATEWAY_IDS as $gateway_id ) {
			if ( false !== \get_option( ProviderUtils::get_option_name( $gateway_id ) ) ) {
				return;
			}
		}
		\add_option( self::ENABLED_OPTION, 'yes', '', false );
	}

	/**
	 * 在付款交易識別碼寫入之後排程。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $identity 結帳 session ID 或嵌入式付款交易 ID。
	 */
	public static function schedule( \WC_Order $order, string $identity ): void {
		if ( '' !== $identity && self::can_query( $order ) && self::is_enabled() ) {
			self::schedule_attempt( $order->get_id(), $identity, 0 );
		}
	}

	/**
	 * 執行一輪查詢。已付款、已取消（庫存保留逾時自動取消的除外）、交易已過期或識別碼已換新時停止。
	 *
	 * @param int    $order_id 訂單 ID。
	 * @param string $identity 排程時儲存的 session 或交易 ID。
	 * @param int    $attempt 查詢輪次，從 0 起算。
	 */
	public static function run( int $order_id, string $identity, int $attempt ): void {
		if ( !isset( self::DELAYS[ $attempt ] ) || '' === $identity || !self::is_enabled() ) {
			return;
		}
		$order = \wc_get_order( $order_id );
		if ( !$order instanceof \WC_Order || !self::can_query( $order ) || self::identity( $order ) !== $identity ) {
			return;
		}

		try {
			$terminal = self::query( $order, $identity );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				"SLP 背景查詢失敗 #{$order_id}",
				'warning',
				[
					'error'   => $e->getMessage(),
					'attempt' => $attempt + 1,
				]
				);
			$terminal = false;
		}

		if ( !$terminal && isset( self::DELAYS[ $attempt + 1 ] ) ) {
			$fresh = \wc_get_order( $order_id );
			if ( $fresh instanceof \WC_Order && self::can_query( $fresh ) && self::identity( $fresh ) === $identity ) {
				self::schedule_attempt( $order_id, $identity, $attempt + 1 );
			}
		}
	}

	/**
	 * 查詢遠端交易並使用共用狀態管理器認列。
	 *
	 * @param \WC_Order $order 訂單。
	 * @param string    $identity 已儲存的交易識別碼。
	 * @return bool 是否已達遠端終態。
	 */
	private static function query( \WC_Order $order, string $identity ): bool {
		$is_redirect = RedirectGateway::ID === $order->get_payment_method();
		$client      = new ApiClient( $is_redirect ? new RedirectGateway() : new EmbeddedGateway(), $order );
		$trade_id    = $identity;

		if ( $is_redirect ) {
			$session = $client->get_session();
			if ( ( $session->sessionId ?? '' ) !== $identity || ( $session->referenceId ?? '' ) !== (string) $order->get_id() ) {
				return true;
			}
			if ( self::is_expired( $session->status ?? '' ) ) {
				return true;
			}
			$trade_id = '';
			foreach ( $session->paymentDetails ?? [] as $detail ) {
				if ( ResponseStatus::SUCCEEDED->value === ( $detail->status ?? '' ) ) {
					$trade_id = $detail->tradeOrderId ?? '';
					break;
				}
			}
			if ( '' === $trade_id ) {
				return false;
			}
		}

		$payment = $client->get_payment( $trade_id, 10 );
		if ( ( $payment->tradeOrderId ?? '' ) !== $trade_id || !self::belongs_to_order( $order, $payment, $is_redirect ) ) {
			return true;
		}
		$status = $payment->status ?? '';
		if ( ResponseStatus::SUCCEEDED->value === $status ) {
			( new StatusManager( $payment, $order, StatusSource::BACKGROUND ) )->reconcile( $identity );
		}

		return self::is_expired( $status );
	}

	/**
	 * 驗證查詢回應屬於排程的訂單。
	 *
	 * @param \WC_Order  $order 訂單。
	 * @param PaymentDTO $payment 付款查詢回應。
	 * @param bool       $is_redirect 是否為跳轉式。
	 */
	private static function belongs_to_order( \WC_Order $order, PaymentDTO $payment, bool $is_redirect ): bool {
		if ( $is_redirect ) {
			return OrderResolver::matches_redirect_order( $order, $payment );
		}

		return EmbeddedReference::matches_payment_reference( $order, $payment->referenceOrderId ?? '' );
	}

	/** @param \WC_Order $order 待查詢訂單。 */
	public static function can_query( \WC_Order $order ): bool {
		return \in_array( $order->get_payment_method(), [ RedirectGateway::ID, EmbeddedGateway::ID ], true )
		&& ( $order->has_status( [ 'pending', 'failed' ] ) || TimeoutCancelManager::is_timeout_cancelled( $order ) ) && !$order->is_paid();
	}

	/** @param \WC_Order $order 待查詢訂單。 */
	public static function identity( \WC_Order $order ): string {
		$meta = new MetaKeys( $order );
		return RedirectGateway::ID === $order->get_payment_method() ? $meta->get_identity() : $meta->get_payment_identity();
	}

	/** @param string $status SHOPLINE 付款狀態。 */
	private static function is_expired( string $status ): bool {
		return \in_array( $status, [ ResponseStatus::EXPIRED->value, ResponseStatus::CANCELLED->value ], true );
	}

	/** @return bool 是否啟用背景查單。 */
	private static function is_enabled(): bool {
		return 'yes' === \get_option( self::ENABLED_OPTION, 'no' );
	}

	/**
	 * 排程失敗時記錄原因，結帳仍可往金流頁繼續。
	 *
	 * @param int    $order_id 訂單 ID。
	 * @param string $identity 交易識別碼。
	 * @param int    $attempt 查詢輪次。
	 */
	private static function schedule_attempt( int $order_id, string $identity, int $attempt ): void {
		if ( !\function_exists( 'as_schedule_single_action' ) || !\function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}
		try {
			// Action Scheduler 的 unique 以 hook / group 為準，會擋掉其他訂單和正在執行工作所排的下一輪。
			$args = [ $order_id, $identity, $attempt ];
			if ( !\as_has_scheduled_action( self::HOOK, $args, self::GROUP ) ) {
				\as_schedule_single_action( \time() + self::DELAYS[ $attempt ], self::HOOK, $args, self::GROUP );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "SLP 背景查詢排程失敗 #{$order_id}", 'warning', [ 'error' => $e->getMessage() ] );
		}
	}
}
