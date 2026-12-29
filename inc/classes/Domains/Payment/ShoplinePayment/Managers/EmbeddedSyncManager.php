<?php
/**
 * EmbeddedSyncManager（SLP 嵌入式：主動查詢付款結果並認列）
 *
 * 嵌入式沒有 session，付款結果原則上來自 trade.* webhook；本類別在兩個時機主動以
 * POST /trade/payment/get 查詢一次補單：
 *  1. 顧客 3DS / pay() 完成後回到 order-received（EmbeddedGateway::before_order_received，節流 30 秒）
 *  2. 後台 query_trade()（不節流）
 *
 * 與導轉式 ReturnSyncManager 的差異（資安）：
 *  - tradeOrderId 只取伺服器端 confirm 階段寫入的 _pc_payment_identity，**不讀 $_GET**——
 *    嵌入式的 returnUrl 是我方自訂的 order-received，網址上的參數一律不可信。
 *  - 查詢結果 referenceOrderId 必須屬於本訂單：新格式（每次嘗試唯一，EmbeddedReference）須存在於本訂單
 *    reference 歷史 meta；升級前建立的交易沿用舊規則（數字型 = 本訂單 ID）。
 *  - 認列交給既有 StatusManager（冪等 / 終態 / 幣別 / 金額四道守衛）。
 *
 * never-throw：所有失敗以 ReturnSyncResult 表達，thankyou 頁絕不可 500。
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers;

use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\TimeoutCancelManager;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Payment\PaymentDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\ApiClient;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\ResponseStatus;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\ReturnSyncResult;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\StatusSource;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedAttempt;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedReference;

/** SLP 嵌入式主動查詢與認列 */
final class EmbeddedSyncManager {

	/** @var int 前台同步查詢逾時秒數 */
	private const TIMEOUT = 10;

	/** @var int 節流秒數 */
	private const THROTTLE_SEC = 30;

	/** @var string 節流 transient 前綴 */
	private const THROTTLE_PREFIX = 'pc_slp_emb_sync_';

	/** @var PaymentDTO|null 最近一次查詢結果（供呼叫端判斷交易狀態） */
	public ?PaymentDTO $last_payment = null;

	/**
	 * Constructor
	 *
	 * @param AbstractPaymentGateway $gateway 付款閘道（logger 與 API 用）
	 * @param \WC_Order              $order   訂單
	 */
	public function __construct(
		private readonly AbstractPaymentGateway $gateway,
		private readonly \WC_Order $order,
	) {
	}

	/**
	 * 查詢並認列（never-throw）
	 *
	 * @param bool $throttle 是否套用 30 秒節流（前台回訪 true；後台查詢 false）
	 * @return ReturnSyncResult
	 */
	public function sync( bool $throttle = true ): ReturnSyncResult {
		$trade_order_id = ( new MetaKeys( $this->order ) )->get_payment_identity();
		if ( '' === $trade_order_id ) {
			return ReturnSyncResult::SKIPPED_NO_TRADE_ID;
		}

		if ( ! $this->order->has_status( [ OrderStatus::PENDING->value, OrderStatus::FAILED->value ] ) && ! TimeoutCancelManager::is_timeout_cancelled( $this->order ) ) {
			return ReturnSyncResult::SKIPPED_NOT_PENDING;
		}

		if ( $throttle ) {
			$throttle_key = self::THROTTLE_PREFIX . $this->order->get_id();
			if ( \get_transient( $throttle_key ) ) {
				return ReturnSyncResult::SKIPPED_THROTTLED;
			}
			\set_transient( $throttle_key, 1, self::THROTTLE_SEC );
		}

		return $this->query( $trade_order_id ) ?? $this->settle();
	}

	/**
	 * 顧客要改用別家付款前查詢這筆交易；只認列付款成功，其他結果不動訂單狀態（never-throw）
	 *
	 * @param string $trade_order_id tradeOrderId（伺服器端紀錄）
	 * @return string SLP 狀態；空字串 = 查不到結果
	 */
	public function check( string $trade_order_id ): string {
		if ( null !== $this->query( $trade_order_id ) ) {
			return '';
		}
		$status = $this->last_payment->status ?? '';
		if ( ResponseStatus::SUCCEEDED->value === $status ) {
			$this->settle();
		}
		return $status;
	}

	/**
	 * 查詢並確認交易屬於本訂單，結果放在 $last_payment
	 *
	 * @param string $trade_order_id tradeOrderId
	 * @return ReturnSyncResult|null 失敗原因；null = 查詢成功
	 */
	private function query( string $trade_order_id ): ?ReturnSyncResult {
		try {
			$payment_dto = ( new ApiClient( $this->gateway, $this->order ) )->get_payment( $trade_order_id, $this->get_timeout() );
		} catch ( \Throwable $e ) {
			$this->gateway->logger(
				"❌ {$this->gateway->title} 主動查詢付款結果失敗 #{$this->order->get_id()}<br>{$e->getMessage()}",
				'error',
				[ 'tradeOrderId' => $trade_order_id ],
				5
			);
			return ReturnSyncResult::API_FAILED;
		}

		// 查詢結果必須屬於本訂單：新格式須在本訂單 reference 歷史內；舊版交易（升級前）為數字型 = 訂單 ID
		$reference_order_id = isset( $payment_dto->referenceOrderId ) ? $payment_dto->referenceOrderId : '';
		if ( !EmbeddedReference::matches_payment_reference( $this->order, $reference_order_id ) ) {
			$this->gateway->logger(
				"❌ {$this->gateway->title} 主動查詢結果不屬於本訂單 #{$this->order->get_id()}",
				'error',
				[
					'tradeOrderId'     => $trade_order_id,
					'referenceOrderId' => $reference_order_id,
				],
				5
			);
			return ReturnSyncResult::MISMATCHED_ORDER;
		}

		$this->last_payment = $payment_dto;
		EmbeddedAttempt::save_status( $this->order, $trade_order_id, $payment_dto->status ?? '' );
		return null;
	}

	/** @return ReturnSyncResult 認列 $last_payment 的結果 */
	private function settle(): ReturnSyncResult {
		if ( null === $this->last_payment ) {
			return ReturnSyncResult::API_FAILED;
		}
		try {
			( new StatusManager( $this->last_payment, $this->order, StatusSource::RETURN_SYNC ) )->update_order_status();
		} catch ( \Throwable $e ) {
			$this->gateway->logger(
				"❌ {$this->gateway->title} 主動查詢成功但認列失敗 #{$this->order->get_id()}<br>{$e->getMessage()}",
				'error',
				[ 'tradeOrderId' => $this->last_payment->tradeOrderId ?? '' ],
				5
			);
			return ReturnSyncResult::SETTLE_FAILED;
		}

		return ReturnSyncResult::UPDATED;
	}

	/**
	 * 建立新交易後取消節流：顧客付完款回到完成頁時要能立刻查詢
	 *
	 * @param int $order_id 訂單 ID
	 * @return void
	 */
	public static function reset_throttle( int $order_id ): void {
		\delete_transient( self::THROTTLE_PREFIX . $order_id );
	}

	/** @return int 同步查詢逾時秒數（與導回同步共用 filter） */
	private function get_timeout(): int {
		return (int) \apply_filters( 'power_checkout_slp_return_query_timeout', self::TIMEOUT );
	}
}
