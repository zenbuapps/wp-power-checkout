<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers;

use J7\PowerCheckout\Domains\Payment\Payuni\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\ItemName;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniTradeNo;
use J7\PowerCheckout\Domains\Payment\Payuni\Http\PayuniCallback;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Http\CreditApiClient;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Enums\ChargeOutcome;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\OrderLock;
use J7\PowerCheckout\Plugin;

/**
 * 續期扣款（WCS 排程 `woocommerce_scheduled_subscription_payment_payuni_subscription` 觸發）
 *
 * 流程：守衛（仍需付款 / 不在途）→ 找 Token → 新 MerTradeNo（送出前寫歷史）→ /api/credit 幕後授權 → 依結果：
 *  - SUCCESS → 補 PaymentType=1 / TradeStatus=1 後交 StatusManager（同首期的金額 / MerID 防線）→ payment_complete。
 *  - FAILED  → 訂單 failed（WCS 依自己的規則把訂閱轉保留；有開 WCS 重試系統才由 WCS 重試，本外掛不自動重扣）。
 *  - UNKNOWN → 維持待付款，排 Action Scheduler 對帳（/api/trade/query）。對帳結束前不會再送第二次授權。
 *
 * 永不拋例外（排程不得 fatal）。
 */
final class RenewalManager {

	/** @var int 同一張續訂單兩次送出的最短間隔（秒），防止重複觸發造成重複扣款 */
	public const CHARGE_LOCK_SECONDS = 900;

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'woocommerce_scheduled_subscription_payment_' . PayuniSubscriptionGateway::ID, [ __CLASS__, 'handle_scheduled_payment' ], 10, 2 );
	}

	/**
	 * WCS 排程續扣
	 *
	 * @param mixed $amount        WCS 傳入金額（僅比對用；實際金額以續訂單總額為準）
	 * @param mixed $renewal_order 續訂單
	 * @return void
	 */
	public static function handle_scheduled_payment( mixed $amount, mixed $renewal_order ): void {
		if ( ! $renewal_order instanceof \WC_Order ) {
			return;
		}
		try {
			self::charge( $renewal_order );
		} catch ( \Throwable $e ) {
			$renewal_order->add_order_note( '❌ PAYUNi 定期定額續扣發生錯誤：' . $e->getMessage() );
			Plugin::logger(
				'PAYUNi 定期定額續扣例外',
				'error',
				[
					'order_id' => $renewal_order->get_id(),
					'error'    => $e->getMessage(),
				]
				);
		}
	}

	/**
	 * 對續訂單扣款
	 *
	 * @param \WC_Order $order 續訂單
	 * @return ChargeOutcome|null 未送出（守衛擋下）回 null
	 */
	public static function charge( \WC_Order $order ): ?ChargeOutcome {
		$order = \wc_get_order( $order->get_id() ) ?: $order; // 讀最新狀態（排程可能重疊）
		if ( ! $order instanceof \WC_Order ) {
			return null;
		}

		if ( ! $order->needs_payment() || $order->is_paid() ) {
			return null;
		}

		if ( self::is_locked( $order ) ) {
			$order->add_order_note( 'PAYUNi 定期定額：上一次扣款結果還在確認中，這次不重複送出（避免重複扣款）' );
			return null;
		}

		$amount = (int) \ceil( (float) $order->get_total() );
		if ( $amount <= 0 ) {
			// 0 元續訂（例如全額折抵）：不需要向 PAYUNi 授權
			$order->payment_complete();
			$order->add_order_note( 'PAYUNi 定期定額：本期金額為 0，直接完成，不向 PAYUNi 扣款' );
			return ChargeOutcome::SUCCESS;
		}

		$resolved = TokenResolver::resolve( $order );
		if ( null === $resolved ) {
			self::mark_failed( $order, 'PAYUNi 定期定額續扣失敗：找不到可用的信用卡 Token（請顧客付款這張訂單重新綁卡）' );
			return ChargeOutcome::FAILED;
		}

		$meta_keys = new PayuniMetaKeys( $order );
		$trade_no  = PayuniTradeNo::encode_unique( $order->get_id(), $meta_keys->get_used_trade_nos() );

		// 送出前先寫入編號歷史與鎖：即使逾時，PAYUNi 若已建立交易，通知 / 查詢都能對回這張訂單
		$meta_keys->start_payment_attempt( $trade_no );
		$order->update_meta_data( PayuniSubscriptionMetaKeys::CHARGE_STARTED_AT, (string) \time() );
		$order->delete_meta_data( PayuniSubscriptionMetaKeys::CHARGE_UNKNOWN );
		$order->delete_meta_data( PayuniSubscriptionMetaKeys::RECONCILE_ROUND );
		$order->save_meta_data();

		$token = $resolved['token'];
		$order->add_order_note(
			\sprintf(
				'PAYUNi 定期定額續扣送出：%1$d 元，MerTradeNo：%2$s，信用卡末四碼 %3$s（%4$s）',
				$amount,
				$trade_no,
				$token instanceof \WC_Payment_Token_CC ? $token->get_last4() : '----',
				$resolved['legacy'] ? "沿用 woomp 舊 Token #{$token->get_id()}" : "Token #{$token->get_id()}"
			)
		);

		$result = ( new CreditApiClient() )->charge(
			[
				'MerTradeNo'  => $trade_no,
				'TradeAmt'    => $amount,
				'Timestamp'   => \time(),
				'ProdDesc'    => ItemName::get( $order ),
				'UsrMail'     => (string) $order->get_billing_email(),
				'CreditToken' => $resolved['credit_token'],
				'CreditHash'  => (string) $token->get_token(),
				'NotifyURL'   => PayuniCallback::get_notify_url(),
			]
		);

		return self::apply_result( $order, $trade_no, $amount, $result );
	}

	/**
	 * 套用幕後授權結果
	 *
	 * @param \WC_Order                                                                  $order    續訂單
	 * @param string                                                                     $trade_no MerTradeNo
	 * @param int                                                                        $amount   金額
	 * @param array{outcome: ChargeOutcome, data: array<string, mixed>, message: string} $result 結果
	 * @return ChargeOutcome
	 */
	public static function apply_result( \WC_Order $order, string $trade_no, int $amount, array $result ): ChargeOutcome {
		$outcome = $result['outcome'];
		$data    = $result['data'];

		if ( ChargeOutcome::SUCCESS === $outcome ) {
			// 回應只對得上本次送出的編號才入帳（防止錯置的回應被套到別張訂單）
			$resp_trade_no = \is_scalar( $data['MerTradeNo'] ?? null ) ? (string) $data['MerTradeNo'] : $trade_no;
			if ( $resp_trade_no !== $trade_no ) {
				$outcome = ChargeOutcome::UNKNOWN;
			} else {
				$data['MerTradeNo']  = $trade_no;
				$data['PaymentType'] = $data['PaymentType'] ?? '1';
				$data['TradeStatus'] = $data['TradeStatus'] ?? '1';
				$data['TradeAmt']    = $data['TradeAmt'] ?? $amount;

				try {
					( new StatusManager( $data, $order ) )->update_order_status();
				} catch ( \Throwable $e ) {
					// 已扣款但入帳沒有寫進資料庫：當成結果未知，由對帳補完，期間不可重扣
					Plugin::logger( "PAYUNi 定期定額續扣入帳失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
					$outcome           = ChargeOutcome::UNKNOWN;
					$result['message'] = '已扣款，但訂單狀態沒有寫入成功';
				}

				if ( ChargeOutcome::SUCCESS === $outcome ) {
					$fresh = \wc_get_order( $order->get_id() );
					// 扣款期間訂單被取消或退款：StatusManager 已留備註請商家退款，不可再改狀態
					if ( $fresh instanceof \WC_Order && ( $fresh->is_paid() || $fresh->has_status( [ 'cancelled', 'refunded' ] ) ) ) {
						self::release_lock( $fresh );
						return ChargeOutcome::SUCCESS;
					}

					// StatusManager 擋下（金額 / MerID 不符）：已留言，轉人工確認，不重扣
					$order->add_order_note( 'PAYUNi 定期定額續扣回應未通過金額 / 商店代號檢查，請人工到 PAYUNi 後台確認' );
					$order->update_status( 'on-hold' );
					return ChargeOutcome::FAILED;
				}
			}
		}

		if ( ChargeOutcome::FAILED === $outcome ) {
			self::release_lock( $order );
			self::mark_failed( $order, 'PAYUNi 定期定額續扣失敗：' . ( '' !== $result['message'] ? $result['message'] : '未知原因' ) );
			return ChargeOutcome::FAILED;
		}

		// UNKNOWN：保持鎖，排對帳
		$order->update_meta_data( PayuniSubscriptionMetaKeys::CHARGE_UNKNOWN, 'yes' );
		$order->save_meta_data();
		$order->add_order_note( 'PAYUNi 定期定額續扣結果未知（' . $result['message'] . '），稍後自動向 PAYUNi 查詢交易結果，期間不會重複扣款' );
		RenewalReconcileJob::schedule( $order );
		return ChargeOutcome::UNKNOWN;
	}

	/**
	 * 是否有一次扣款還在途（剛送出，或結果未知等待對帳）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	public static function is_locked( \WC_Order $order ): bool {
		if ( 'yes' === $order->get_meta( PayuniSubscriptionMetaKeys::CHARGE_UNKNOWN ) ) {
			return true;
		}
		$started = $order->get_meta( PayuniSubscriptionMetaKeys::CHARGE_STARTED_AT );
		return \is_numeric( $started ) && ( \time() - (int) $started ) < self::CHARGE_LOCK_SECONDS;
	}

	/**
	 * 解除在途鎖
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function release_lock( \WC_Order $order ): void {
		$order->delete_meta_data( PayuniSubscriptionMetaKeys::CHARGE_STARTED_AT );
		$order->delete_meta_data( PayuniSubscriptionMetaKeys::CHARGE_UNKNOWN );
		$order->save_meta_data();
	}

	/**
	 * 訂單轉失敗；期間已付款、已取消或已退款的只留言（留言與狀態分開：已是 failed 時 WC 不會寫入狀態變更留言）
	 *
	 * @param \WC_Order $order 訂單
	 * @param string    $note  留言
	 * @return void
	 */
	public static function mark_failed( \WC_Order $order, string $note ): void {
		OrderLock::reload( $order );
		$order->add_order_note( $note );
		if ( ! $order->is_paid() && ! $order->has_status( [ 'cancelled', 'refunded' ] ) ) {
			$order->update_status( 'failed' );
		}
	}
}
