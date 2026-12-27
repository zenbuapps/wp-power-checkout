<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers;

use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Plugin;

/**
 * 送出授權後的背景對帳（Action Scheduler `pc_payuni_uni_reconcile`）
 *
 * NotifyURL 沒收到、顧客也沒回到完成頁時，仍能查到付款結果並結算。
 * 訂單已取消或已用別的方式付款時也會查：這時收到的款項要留備註請商家退款。
 */
final class ReconcileJob {

	/** @var string Action Scheduler hook */
	public const HOOK = 'pc_payuni_uni_reconcile';

	/** @var string Action Scheduler group */
	public const GROUP = 'power_checkout';

	/** @var array<int, int> 每次查詢前的等待秒數（送出後約 5、15、35、65、125、305 分鐘） */
	public const DELAYS = [ 300, 600, 1200, 1800, 3600, 10800 ];

	/** @var int 延遲下限秒數 */
	private const MIN_DELAY = 60;

	/** Register hooks（無條件註冊，金流停用後在途訂單仍可對帳） @return void */
	public static function register_hooks(): void {
		\add_action( self::HOOK, [ __CLASS__, 'run' ], 10, 1 );
	}

	/**
	 * 送出授權時排入第一次對帳（重置輪次；同一訂單只保留一筆排程）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function schedule( \WC_Order $order ): void {
		( new PayuniUniEmbedMetaKeys( $order ) )->update_reconcile_round( 0 );
		self::enqueue( $order->get_id(), 0 );
	}

	/**
	 * 確保有排程會接手（已經有就不動，不重置輪次）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function ensure_scheduled( \WC_Order $order ): void {
		if ( \function_exists( 'as_has_scheduled_action' ) && ! \as_has_scheduled_action( self::HOOK, [ 'order_id' => $order->get_id() ], self::GROUP ) ) {
			self::schedule( $order );
		}
	}

	/**
	 * 執行一次對帳（永不拋例外）
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 */
	public static function run( mixed $order_id ): void {
		$order = \is_numeric( $order_id ) ? \wc_get_order( (int) $order_id ) : false;
		if ( ! $order instanceof \WC_Order ) {
			return;
		}

		try {
			$attempts = new AttemptManager( $order );
			if ( ! $attempts->has_unresolved() ) {
				return;
			}

			// 先排下一次再查詢：查詢或結算途中行程被強制結束，下一次仍會接手
			$meta_keys = new PayuniUniEmbedMetaKeys( $order );
			$round     = $meta_keys->get_reconcile_round() + 1;
			$is_last   = $round >= \count( self::DELAYS );
			$meta_keys->update_reconcile_round( $round );
			if ( ! $is_last ) {
				self::enqueue( $order->get_id(), $round );
			}

			$attempts->check( true );
			if ( ! $attempts->has_unresolved() ) {
				self::cancel( $order->get_id() );
				return;
			}
			if ( $is_last && $attempts->is_blocked() ) {
				$order->add_order_note( \__( '⚠️ PAYUNi 站內付：多次查詢後仍無法確認上一次付款的結果，顧客暫時不能用 PAYUNi 重新付款。請到 PAYUNi 後台查詢這筆交易；確認沒有扣款後，可在「訂單動作」選擇「PAYUNi UNi Embed 允許重新付款」。', 'power_checkout' ) );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger(
				'PAYUNi UNi Embed 背景對帳失敗',
				'error',
				[
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				]
			);
		}
	}

	/**
	 * 排入單次任務（先清掉同訂單既有排程）
	 *
	 * @param int $order_id 訂單 ID
	 * @param int $round    已完成輪次
	 * @return void
	 */
	private static function enqueue( int $order_id, int $round ): void {
		if ( ! \function_exists( 'as_schedule_single_action' ) ) {
			return;
		}

		/**
		 * 對帳延遲秒數（下限 60）
		 *
		 * @param int $delay    預設延遲
		 * @param int $order_id 訂單 ID
		 * @param int $round    已完成輪次
		 */
		$delay = \apply_filters( 'power_checkout_payuni_uni_reconcile_delay', self::DELAYS[ $round ], $order_id, $round );
		$delay = \max( self::MIN_DELAY, \is_numeric( $delay ) ? (int) $delay : self::DELAYS[ $round ] );

		self::cancel( $order_id );
		\as_schedule_single_action( \time() + $delay, self::HOOK, [ 'order_id' => $order_id ], self::GROUP );
	}

	/**
	 * @param int $order_id 訂單 ID
	 * @return void
	 */
	private static function cancel( int $order_id ): void {
		if ( \function_exists( 'as_unschedule_all_actions' ) ) {
			\as_unschedule_all_actions( self::HOOK, [ 'order_id' => $order_id ], self::GROUP );
		}
	}
}
