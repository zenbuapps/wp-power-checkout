<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentActions;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedAttempt;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use Tests\Integration\TestCase;

/**
 * 付款確認中時先不寄繳費提醒信（信裡有代碼，顧客照著繳就會付兩次）；沒付款成功再補寄剛好一封
 *
 * @group integration
 * @group payment
 */
final class ConfirmingDelaysReminderTest extends TestCase {
	use OrderStorageTestTrait;
	use PendingPaymentTestTrait;

	private const CODE = '9103522175887271';

	private const REF = 'REF1';

	/** @var array<int, array{subject: string, message: string}> 攔截到的提醒信 */
	private array $mails = [];

	protected function configure_dependencies(): void {
		$this->mails = [];
		\add_filter( 'pre_wp_mail', [ $this, 'catch_mail' ], 10, 2 );
		$this->enable_email( 'yes' );
	}

	public function tear_down(): void {
		\remove_filter( 'pre_wp_mail', [ $this, 'catch_mail' ] );
		\delete_option( 'woocommerce_pc_payment_reminder_settings' );
		\WC()->mailer()->init();
		parent::tear_down();
	}

	/** 只收提醒信；入帳等 WooCommerce 自己的信不算，但一樣不寄出 */
	public function catch_mail( mixed $pre, array $mail ): bool {
		if ( \str_contains( $mail['message'], self::CODE ) ) {
			$this->mails[] = $mail;
		}
		return true;
	}

	private function enable_email( string $enabled ): void {
		\update_option( 'woocommerce_pc_payment_reminder_settings', [ 'enabled' => $enabled ] );
		\WC()->mailer()->init();
	}

	/** 綠界 ATM 已取號、已到提醒時間 */
	private function create_due_order( int $expire_in = 20 * \HOUR_IN_SECONDS ): \WC_Order {
		$order = $this->create_pending_order( 'ecpay_aio' );
		$this->set_deadline( $order, $expire_in );
		return $this->reload( $order );
	}

	private function set_deadline( \WC_Order $order, int $expire_in ): void {
		$fresh = $this->reload( $order );
		$fresh->update_meta_data(
			'_pc_ecpay_payment_info',
			[
				'PaymentType' => 'ATM_TAISHIN',
				'BankCode'    => '812',
				'vAccount'    => self::CODE,
				'ExpireDate'  => (string) \wp_date( 'Y/m/d H:i:s', \time() + $expire_in, new \DateTimeZone( 'Asia/Taipei' ) ),
			]
		);
		$fresh->save();
	}

	/** @return array<int, int> 待執行排程的時間 */
	private function get_schedules( \WC_Order $order ): array {
		$actions = \as_get_scheduled_actions(
			[
				'hook'   => PaymentReminderJob::HOOK,
				'args'   => [ $order->get_id() ],
				'group'  => PaymentReminderJob::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			]
		);
		return \array_values( \array_map( static fn( $action ): int => $action->get_schedule()->get_date()->getTimestamp(), $actions ) );
	}

	/** 像 Action Scheduler 一樣執行：取走待執行的那筆，再觸發 hook */
	private function run_reminder( \WC_Order $order ): void {
		\as_unschedule_all_actions( PaymentReminderJob::HOOK, [ $order->get_id() ], PaymentReminderJob::GROUP );
		$this->reload( $order );
		\do_action( PaymentReminderJob::HOOK, $order->get_id() );
	}

	/** 沒寄、沒標記已寄、沒留備註，而且剛好排了一筆稍後再檢查 */
	private function assert_delayed( \WC_Order $order ): void {
		$this->assertCount( 0, $this->mails, '確認中不可寄出代碼' );
		$this->assertSame( '', $this->reload( $order )->get_meta( PaymentReminderJob::SENT_META_KEY ), '沒寄就不可標記已寄' );
		$this->assertSame( 0, $this->count_notes( $order, '繳費提醒信' ) );
		$schedules = $this->get_schedules( $order );
		$this->assertCount( 1, $schedules, '要留剛好一筆稍後再檢查' );
		$this->assertEqualsWithDelta( \time() + PaymentReminderJob::CONFIRMING_RETRY, $schedules[0], 5 );
	}

	/** 補寄剛好一封，之後再執行也不會重複 */
	private function assert_sent_once( \WC_Order $order ): void {
		$this->run_reminder( $order );
		$this->run_reminder( $order );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 1, $this->count_notes( $order, '已寄出繳費提醒信' ) );
		$this->assertSame( [], $this->get_schedules( $order ), '寄出後不再排程' );
	}

	/** @return array<string, array{string, bool}> */
	public static function provide_ends(): array {
		$cases = [];
		foreach ( [ '付款失敗', '過了等待時間', '商家放行' ] as $end ) {
			$cases[ "{$end}｜HPOS 開" ] = [ $end, true ];
			$cases[ "{$end}｜HPOS 關" ] = [ $end, false ];
		}
		return $cases;
	}

	/**
	 * @group security
	 * @dataProvider provide_ends
	 */
	public function test_確認中先不寄_沒付款成功就補寄剛好一封( string $end, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_due_order();
		$this->assert_stored( $order, $hpos );
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );

		// 重複執行也只留一筆排程（第二次不先取走待執行的那筆）
		$this->run_reminder( $order );
		\do_action( PaymentReminderJob::HOOK, $order->get_id() );
		$this->assert_delayed( $order );

		match ( $end ) {
			'付款失敗'   => PendingPaymentWindow::close( $order, self::REF ),
			'過了等待時間' => $this->travel( $order, PendingPaymentWindow::WAIT + 1 ),
			'商家放行'   => $this->release( $order ),
		};
		$this->assert_sent_once( $order );
	}

	/**
	 * @group security
	 * @dataProvider provide_storage
	 */
	public function test_確認後已付款或已取消就不寄也不再排程( bool $hpos ): void {
		$this->use_storage( $hpos );
		foreach ( [ 'processing', 'cancelled', 'on-hold' ] as $status ) {
			$order = $this->create_due_order();
			PendingPaymentWindow::open( $order, PaynowGateway::ID, self::REF );
			$this->run_reminder( $order );
			$this->assert_delayed( $order );

			$this->reload( $order )->update_status( $status );
			$this->mails = [];
			$this->run_reminder( $order );
			$this->assertCount( 0, $this->mails, $status );
			$this->assertSame( [], $this->get_schedules( $order ), $status );
		}
	}

	/**
	 * 四家站內付與「黑貓PAY 刷卡結果未定、已改選別家」都算
	 *
	 * @group happy
	 */
	public function test_各家付款確認中都先不寄(): void {
		foreach ( [ EcpgGateway::ID, PaynowGateway::ID, TcatPayGateway::ID ] as $gateway ) {
			$order = $this->create_due_order();
			PendingPaymentWindow::open( $order, $gateway, self::REF );
			$this->run_reminder( $order );
			$this->assert_delayed( $order );
		}

		$order = $this->create_due_order();
		$this->set_payuni_attempt( $order, '' );
		$this->run_reminder( $order );
		$this->assert_delayed( $order );

		$order = $this->create_due_order();
		$order->update_meta_data(
			EmbeddedAttempt::META_KEY,
			[
				'ref'    => self::REF,
				'trade'  => 'T1',
				'at'     => \time(),
				'status' => '',
			]
		);
		$order->save();
		$this->run_reminder( $order );
		$this->assert_delayed( $order );
	}

	/**
	 * PAYUNi 已查到付款但還沒入帳（沒有等待期限）：一直不寄，期限到了就停，不會無止盡排程
	 *
	 * @group edge
	 */
	public function test_沒有等待期限時只重查到繳費期限為止(): void {
		$order = $this->create_due_order();
		$this->set_payuni_attempt( $order, '1' );
		$this->assertTrue( PendingPaymentActions::should_hide_payment_entry( $this->reload( $order ) ), '前提：確認中' );
		$this->run_reminder( $order );
		$this->assert_delayed( $order );

		// 下次檢查時期限已過 → 不再排程
		$this->set_deadline( $order, PaymentReminderJob::CONFIRMING_RETRY - 5 );
		$this->run_reminder( $order );
		$this->assertSame( [], $this->get_schedules( $order ) );

		$this->set_deadline( $order, -5 );
		$this->run_reminder( $order );
		$this->assertSame( [], $this->get_schedules( $order ) );
		$this->assertCount( 0, $this->mails );
	}

	/**
	 * 已經寄過、信件沒開：確認中也不排程，和原本一樣
	 *
	 * @group edge
	 */
	public function test_已寄過或信件關閉時不另外排程(): void {
		$order = $this->create_due_order();
		$this->run_reminder( $order );
		$this->assertCount( 1, $this->mails );
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );
		$this->run_reminder( $order );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( [], $this->get_schedules( $order ) );

		$this->enable_email( 'no' );
		$order = $this->create_due_order();
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );
		$this->run_reminder( $order );
		$this->assertSame( [], $this->get_schedules( $order ) );
	}

	/**
	 * 還沒到提醒時間：排在原本的時間（期限前 24 小時），不受確認中影響
	 *
	 * @group happy
	 */
	public function test_還沒到提醒時間時排程不變(): void {
		$order = $this->create_due_order( 3 * \DAY_IN_SECONDS );
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );
		$this->run_reminder( $order );
		$schedules = $this->get_schedules( $order );
		$this->assertCount( 1, $schedules );
		$this->assertEqualsWithDelta( \time() + 2 * \DAY_IN_SECONDS, $schedules[0], 5 );
	}

	/**
	 * 其他程式直接呼叫信件的 trigger()：照舊寄出，內容不變
	 *
	 * @group edge
	 */
	public function test_直接觸發信件時照舊寄出(): void {
		$order = $this->create_due_order();
		PendingPaymentWindow::open( $order, EcpgGateway::ID, self::REF );
		$order = $this->reload( $order );
		$this->assertTrue( \WC()->mailer()->get_emails()['pc_payment_reminder']->trigger( $order->get_id(), $order ) );
		$this->assertCount( 1, $this->mails );
	}

	/** PAYUNi 站內付剛送出一筆付款；$status = 最後一次查到的狀態 */
	private function set_payuni_attempt( \WC_Order $order, string $status ): void {
		$fresh = $this->reload( $order );
		$fresh->update_meta_data(
			'_pc_payuni_uni_attempts',
			[
				[
					'no'          => "PCE{$order->get_id()}",
					'token_id'    => 'T',
					'token_at'    => \time(),
					'sent_at'     => \time(),
					'amount'      => 1000,
					'state'       => 'sent',
					'mer_id'      => 'M',
					'mode'        => 'test',
					'last_status' => $status,
				],
			]
		);
		$fresh->save();
	}
}
