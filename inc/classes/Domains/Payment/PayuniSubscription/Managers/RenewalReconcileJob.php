<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers;

use J7\PowerCheckout\Domains\Payment\Payuni\Http\QueryTradeClient;
use J7\PowerCheckout\Domains\Payment\Payuni\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Plugin;

/**
 * 續扣結果未知時的對帳（Action Scheduler `pc_payuni_sub_reconcile`）
 *
 * 以本次送出的 MerTradeNo 呼叫 /api/trade/query：
 *  - 已付款（TradeStatus=1 且 DataSource=A）→ StatusManager 入帳（金額 / MerID 防線）。
 *  - 查得到但未付款 / 查無交易 → 第 MAX_ROUNDS 次仍如此才轉 failed（PAYUNi 可能剛建立交易，先等等）。
 *  - 查詢失敗（連線 / 驗章）→ 再排下一次；超過次數轉 on-hold 並留言請人工確認（不轉 failed，避免實際已扣款又讓顧客再付）。
 *
 * NotifyURL 若先到，StatusManager 已入帳，本 job 看到訂單已付款即結束。
 */
final class RenewalReconcileJob {

	/** @var string Action Scheduler hook */
	public const HOOK = 'pc_payuni_sub_reconcile';

	/** @var string Action Scheduler group */
	public const GROUP = 'power_checkout';

	/** @var int 每次對帳間隔（秒） */
	public const DELAY = 600;

	/** @var int 最多對帳次數 */
	public const MAX_ROUNDS = 3;

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( self::HOOK, [ __CLASS__, 'run' ] );
	}

	/**
	 * 排下一次對帳
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function schedule( \WC_Order $order ): void {
		if ( ! \function_exists( 'as_schedule_single_action' ) || ! \function_exists( 'as_unschedule_all_actions' ) ) {
			return;
		}
		$args = [ 'order_id' => $order->get_id() ];
		\as_unschedule_all_actions( self::HOOK, $args, self::GROUP );

		/**
		 * 續扣對帳延遲秒數（下限 60）
		 *
		 * @param int       $delay 預設 600
		 * @param \WC_Order $order 訂單
		 */
		$delay = \apply_filters( 'power_checkout_payuni_subscription_reconcile_delay', self::DELAY, $order );
		$delay = \max( 60, \is_numeric( $delay ) ? (int) $delay : self::DELAY );

		\as_schedule_single_action( \time() + $delay, self::HOOK, $args, self::GROUP );
	}

	/**
	 * 執行對帳（永不拋例外）
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 */
	public static function run( mixed $order_id ): void {
		$order = \is_numeric( $order_id ) ? \wc_get_order( (int) $order_id ) : false;
		if ( ! $order instanceof \WC_Order || PayuniSubscriptionGateway::ID !== $order->get_payment_method() ) {
			return;
		}

		if ( 'yes' !== $order->get_meta( PayuniSubscriptionMetaKeys::CHARGE_UNKNOWN ) ) {
			return;
		}

		// 已取消的仍要查：扣款可能已經成功，查到就由 StatusManager 留備註請商家退款
		if ( ! $order->needs_payment() && ! $order->has_status( 'cancelled' ) ) {
			RenewalManager::release_lock( $order );
			return;
		}

		$round = (int) $order->get_meta( PayuniSubscriptionMetaKeys::RECONCILE_ROUND ) + 1;
		$order->update_meta_data( PayuniSubscriptionMetaKeys::RECONCILE_ROUND, (string) $round );
		$order->save_meta_data();

		try {
			$result      = ( new QueryTradeClient( $order ) )->query();
			$is_paid     = QueryTradeClient::is_paid( \is_scalar( $result['TradeStatus'] ?? null ) ? (string) $result['TradeStatus'] : '' );
			$is_complete = 'A' === (string) ( \is_scalar( $result['DataSource'] ?? null ) ? $result['DataSource'] : '' );
			if ( $is_paid && $is_complete ) {
				( new StatusManager( $result, $order ) )->update_order_status(); // 入帳沒有寫進資料庫時會丟例外，下一次再補
			}
		} catch ( \Throwable $e ) {
			Plugin::logger(
				'PAYUNi 定期定額續扣對帳失敗',
				'warning',
				[
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				]
				);
			if ( $round < self::MAX_ROUNDS ) {
				self::schedule( $order );
				return;
			}
			RenewalManager::release_lock( $order );
			$order->add_order_note( "⚠️ PAYUNi 定期定額續扣結果查詢 {$round} 次都失敗（{$e->getMessage()}），請到 PAYUNi 後台確認這筆交易是否扣款成功" );
			if ( $order->needs_payment() ) {
				$order->update_status( 'on-hold' );
			}
			return;
		}

		if ( $is_paid && $is_complete ) {
			$fresh = \wc_get_order( $order->get_id() );
			if ( $fresh instanceof \WC_Order ) {
				RenewalManager::release_lock( $fresh );
				if ( $fresh->needs_payment() ) {
					$fresh->add_order_note( '⚠️ PAYUNi 查詢顯示已付款，但未通過金額 / 商店代號檢查，請人工確認' );
					$fresh->update_status( 'on-hold' );
				}
			}
			return;
		}

		if ( $round < self::MAX_ROUNDS ) {
			self::schedule( $order );
			return;
		}

		RenewalManager::release_lock( $order );
		RenewalManager::mark_failed(
			$order,
			\sprintf(
				'PAYUNi 定期定額續扣查詢 %1$d 次仍未付款（TradeStatus：%2$s），轉為失敗',
				$round,
				\is_scalar( $result['TradeStatus'] ?? null ) ? (string) $result['TradeStatus'] : '查無'
			)
		);
	}
}
