<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

/** 站內付背景對帳的共用測試工具 */
trait PendingPaymentReconcileTestTrait {

	/** @return array<int, \ActionScheduler_Action> 這張訂單等待執行的對帳 */
	private function get_jobs( \WC_Order $order ): array {
		return \as_get_scheduled_actions(
			[
				'hook'     => 'pc_pending_payment_reconcile',
				'args'     => [ 'order_id' => $order->get_id() ],
				'group'    => 'power_checkout',
				'status'   => \ActionScheduler_Store::STATUS_PENDING,
				'per_page' => 10,
			]
		);
	}

	/** 這張訂單在排程資料表的列數（含已取消、已完成） */
	private function count_job_rows( \WC_Order $order ): int {
		return \count(
			\as_get_scheduled_actions(
				[
					'hook'     => 'pc_pending_payment_reconcile',
					'args'     => [ 'order_id' => $order->get_id() ],
					'group'    => 'power_checkout',
					'per_page' => 100,
				]
			)
		);
	}

	/** Action Scheduler 執行一次（執行中的任務已不在等待清單） */
	private function reconcile( \WC_Order $order ): void {
		\as_unschedule_all_actions( 'pc_pending_payment_reconcile', [ 'order_id' => $order->get_id() ], 'power_checkout' );
		\do_action( 'pc_pending_payment_reconcile', $order->get_id() );
	}

	/** 只有一筆排程，且在指定秒數之後（容許 5 秒誤差） */
	private function assert_next_job( \WC_Order $order, int $delay ): void {
		$jobs = $this->get_jobs( $order );
		$this->assertCount( 1, $jobs, '同一張訂單只能有一筆排程' );
		$this->assertEqualsWithDelta( \time() + $delay, \current( $jobs )->get_schedule()->get_date()->getTimestamp(), 5 );
	}

	/** @param callable(): int $count_queries 目前查詢次數 */
	private function assert_bounded( \WC_Order $order, callable $count_queries ): void {
		$delays = [];
		for ( $i = 0; $i < 20 && $this->get_jobs( $order ); $i++ ) {
			$delays[] = \current( $this->get_jobs( $order ) )->get_schedule()->get_date()->getTimestamp() - \time();
			$this->reconcile( $order );
		}
		$this->assertSame( 7, $count_queries(), '查詢次數有上限' );
		$sorted = $delays;
		\sort( $sorted );
		$this->assertSame( \array_map( static fn( int $s ): int => (int) \round( $s / 60 ), $sorted ), \array_map( static fn( int $s ): int => (int) \round( $s / 60 ), $delays ), '間隔漸進拉長' );
		$this->assertLessThan( \DAY_IN_SECONDS, \array_sum( $delays ), '一天內結束' );
	}

	/** 改成指定狀態（模擬商家手動改） */
	private function set_status( \WC_Order $order, string $status ): void {
		$this->reload( $order )->update_status( $status );
	}
}
