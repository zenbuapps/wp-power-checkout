<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Services;

use J7\PowerCheckout\Domains\Payment\Ecpg;
use J7\PowerCheckout\Domains\Payment\Paynow;
use J7\PowerCheckout\Plugin;

/**
 * 站內付送出後沒收到付款通知時，背景向金流查詢結果（Action Scheduler `pc_pending_payment_reconcile`）
 *
 * 只查 PendingPaymentWindow 裡結果未定的付款；有結果（付款成功、失敗、已取號）就停。
 * 只在新送出付款時排程，更新前的舊訂單不會補查。訂單已取消或已用別的方式付款時仍會查完：
 * 這時收到的款項要留備註請商家處理。
 */
final class PendingPaymentReconcileJob {

	/** @var string Action Scheduler hook */
	public const HOOK = 'pc_pending_payment_reconcile';

	/** @var string Action Scheduler group */
	public const GROUP = 'power_checkout';

	/** @var string 訂單 meta：已查詢幾輪 */
	private const ROUND_META = '_pc_pending_payment_reconcile_round';

	/**
	 * @var array<int, int> 每次查詢前的等待秒數（送出後約 10、20、40、80 分鐘，之後約 3、9、21 小時）
	 *                      綠界官方建議刷卡 10 分鐘後查詢，銀行尚未回覆時再等 10 分鐘 https://developers.ecpay.com.tw/9083.md
	 */
	private const DELAYS = [ 600, 600, 1200, 2400, 7200, 21600, 43200 ];

	/** @var int 延遲下限秒數 */
	private const MIN_DELAY = 60;

	/** Register hooks（無條件註冊，金流停用後在途付款仍要能確認） @return void */
	public static function register_hooks(): void {
		\add_action( self::HOOK, [ __CLASS__, 'run' ], 10, 1 );
	}

	/**
	 * 新送出一筆付款時排入第一次查詢（輪次重算；同一張訂單只保留一筆排程）
	 *
	 * 剛排好的沿用，不取消重排：顧客連按付款時，排程資料表才不會一直累積已取消的列。
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function schedule( \WC_Order $order ): void {
		try {
			self::save_round( $order, 0 );
			$delay = self::get_delay( $order->get_id(), 0 );
			$next  = \function_exists( 'as_next_scheduled_action' ) ? \as_next_scheduled_action( self::HOOK, [ 'order_id' => $order->get_id() ], self::GROUP ) : false;
			$wait  = \is_int( $next ) ? $next - \time() : 0; // true = 正在執行，仍要重排
			if ( $wait <= $delay && $wait >= $delay - \intdiv( $delay, 10 ) ) {
				return;
			}
			self::enqueue( $order->get_id(), 0 );
		} catch ( \Throwable $e ) { // 排程失敗不可影響顧客付款
			Plugin::logger( "站內付背景查詢排程失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 執行一次查詢（永不拋例外）
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 */
	public static function run( mixed $order_id ): void {
		try {
			$order = \is_numeric( $order_id ) && $order_id > 0 ? \wc_get_order( (int) $order_id ) : false;
			if ( ! $order instanceof \WC_Order || $order->has_status( 'trash' ) || ! self::has_unresolved( $order ) ) {
				return;
			}

			// 先排下一次再查詢：途中行程被強制結束，下一次仍會接手
			$round = self::get_round( $order ) + 1;
			self::save_round( $order, $round );
			if ( isset( self::DELAYS[ $round ] ) ) {
				self::enqueue( $order->get_id(), $round );
			}

			$unclear = [ ...Ecpg\Managers\PendingManager::reconcile( $order ), ...Paynow\Managers\PendingManager::reconcile( $order ) ];
			if ( ! self::has_unresolved( $order ) ) {
				self::cancel( $order->get_id() );
				return;
			}
			if ( ! isset( self::DELAYS[ $round ] ) && $unclear ) {
				$order->add_order_note(
					\sprintf(
						/* translators: %s: 金流與付款編號 */
						\__( '⚠️ 自動查詢多次仍查不到付款結果（%s），之後不再自動查詢。請到金流後台確認顧客是否已付款。', 'power_checkout' ),
						\implode( '、', $unclear )
					)
				);
			}
		} catch ( \Throwable $e ) {
			Plugin::logger(
				'站內付背景查詢失敗',
				'error',
				[
					'order_id' => $order_id,
					'error'    => $e->getMessage(),
				]
			);
		}
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function has_unresolved( \WC_Order $order ): bool {
		return [] !== PendingPaymentWindow::get_unresolved( $order, Ecpg\Services\EcpgGateway::ID )
		|| [] !== PendingPaymentWindow::get_unresolved( $order, Paynow\Services\PaynowGateway::ID );
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @return int 已查詢幾輪
	 */
	private static function get_round( \WC_Order $order ): int {
		$round = $order->get_meta( self::ROUND_META );
		return \is_numeric( $round ) ? (int) $round : 0;
	}

	/**
	 * @param \WC_Order $order 訂單
	 * @param int       $round 已查詢幾輪
	 * @return void
	 */
	private static function save_round( \WC_Order $order, int $round ): void {
		$order->update_meta_data( self::ROUND_META, (string) $round );
		$order->save_meta_data();
	}

	/**
	 * 排入單次任務（先清掉同訂單既有排程）
	 *
	 * @param int $order_id 訂單 ID
	 * @param int $round    已查詢幾輪
	 * @return void
	 */
	private static function enqueue( int $order_id, int $round ): void {
		if ( ! \function_exists( 'as_schedule_single_action' ) ) {
			return;
		}
		$delay = self::get_delay( $order_id, $round );
		self::cancel( $order_id );
		\as_schedule_single_action( \time() + $delay, self::HOOK, [ 'order_id' => $order_id ], self::GROUP );
	}

	/**
	 * @param int $order_id 訂單 ID
	 * @param int $round    已查詢幾輪
	 * @return int 下一次查詢的等待秒數
	 */
	private static function get_delay( int $order_id, int $round ): int {
		/**
		 * 下一次查詢的等待秒數（下限 60）
		 *
		 * @param int $delay    預設秒數
		 * @param int $order_id 訂單 ID
		 * @param int $round    已查詢幾輪
		 */
		$delay = \apply_filters( 'power_checkout_pending_payment_reconcile_delay', self::DELAYS[ $round ], $order_id, $round );
		return \max( self::MIN_DELAY, \is_numeric( $delay ) ? (int) $delay : self::DELAYS[ $round ] );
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
