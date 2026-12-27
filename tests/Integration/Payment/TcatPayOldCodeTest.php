<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\TcatPay\Http\TcatPayApiClient;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\TcatPayReconcileJob;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use Tests\Integration\Payment\Doubles\TcatPayTestTrait;
use Tests\Integration\TestCase;

/**
 * 黑貓PAY：取號後改刷卡，又去繳先前的 ATM 帳號 / ibon 代碼
 *
 * 模擬平台依規格書：繳費單只能用 CvsOrderQuery 查、刷卡單只能用 CocsOrderQuery 查，用錯指令回「找不到此筆代繳資訊」。
 *
 * @group integration
 * @group payment
 * @group tcat_pay
 */
final class TcatPayOldCodeTest extends TestCase {
	use TcatPayTestTrait;

	/** @var array<string, string> 模擬平台上的單：交易編號 => cvs | cocs */
	private array $platform = [];

	/** @var array<int, string> 已付款的交易編號 */
	private array $paid = [];

	protected function configure_dependencies(): void {
		$this->setup_tcat_pay();
		$this->platform = [];
		$this->paid     = [];

		$expire = (string) \wp_date( 'Y-m-d', \time() + 3 * DAY_IN_SECONDS );
		$this->fake_tcat_cmd( TcatPayApiClient::CMD_COCS_ORDER_APPEND, fn( array $body ): array => $this->append( 'cocs', 'cocs_order_append', $body ) );
		$this->fake_tcat_cmd( TcatPayApiClient::CMD_CVS_ORDER_APPEND, fn( array $body ): array => $this->append( 'cvs', 'cvs_order_append_atm', $body, [ 'expire_date' => $expire ] ) );
		$this->fake_tcat_cmd( TcatPayApiClient::CMD_COCS_ORDER_QUERY, fn( array $body ): array => $this->query( 'cocs', $body ) );
		$this->fake_tcat_cmd( TcatPayApiClient::CMD_CVS_ORDER_QUERY, fn( array $body ): array => $this->query( 'cvs', $body ) );
	}

	public function tear_down(): void {
		$this->reset_tcat_pay_http();
		unset( $_POST[ TcatPayGateway::FIELD_NAME ] );
		parent::tear_down();
	}

	/**
	 * 模擬平台建單
	 *
	 * @param string               $type      cvs | cocs
	 * @param string               $fixture   回應
	 * @param array<string, mixed> $body      請求
	 * @param array<string, mixed> $overrides 覆寫
	 * @return array<string, mixed>
	 */
	private function append( string $type, string $fixture, array $body, array $overrides = [] ): array {
		$trade_no                    = (string) $body['cust_order_no'];
		$this->platform[ $trade_no ] = $type;
		return $this->tcat_fixture( $fixture, $trade_no, $overrides );
	}

	/**
	 * 模擬平台查詢
	 *
	 * @param string               $type cvs | cocs
	 * @param array<string, mixed> $body 請求
	 * @return array<string, mixed>
	 */
	private function query( string $type, array $body ): array {
		$trade_no = (string) $body['cust_order_no'];
		if ( ( $this->platform[ $trade_no ] ?? '' ) !== $type ) {
			return [
				'status' => 'ERROR',
				'msg'    => '找不到此筆代繳資訊',
			];
		}
		$is_paid = \in_array( $trade_no, $this->paid, true );
		return 'cvs' === $type
		? $this->tcat_fixture(
			'cvs_order_query_paid',
			$trade_no,
			$is_paid ? [] : [
				'process_code' => 3,
				'pay_amount'   => 0,
			]
			)
		: $this->tcat_fixture( 'cocs_order_query_authorized', $trade_no, $is_paid ? [] : [ 'process_code' => 13 ] );
	}

	/** 顧客結帳選某個子方式 @return string 這次的交易編號 */
	private function pay( \WC_Order $order, string $method ): string {
		$_POST[ TcatPayGateway::FIELD_NAME ] = $method;
		( new TcatPayGateway() )->process_payment( $order->get_id() );
		return ( new TcatPayMetaKeys( $this->fresh( $order ) ) )->get_trade_no();
	}

	/** 平台收到款項並通知 @return \WP_REST_Response */
	private function receive( string $trade_no, bool $is_cvs = true ): \WP_REST_Response {
		$this->paid[] = $trade_no;
		\delete_transient( 'pc_tcat_pay_apn_' . (int) \substr( $trade_no, 3 ) );
		return $this->post_tcat_apn( $this->tcat_apn_payload( $trade_no, 'B', $is_cvs ) );
	}

	private function fresh( \WC_Order $order ): \WC_Order {
		\clean_post_cache( $order->get_id() );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	private function count_notes( \WC_Order $order, string $text ): int {
		return \count( \array_filter( $this->tcat_order_notes( $order ), static fn( string $note ): bool => \str_contains( $note, $text ) ) );
	}

	/** 斷言以指定的舊代碼入帳一次 */
	private function assert_settled_by_code( \WC_Order $order, string $trade_no, string $method = 'atm' ): void {
		$fresh = $this->fresh( $order );
		$meta  = new TcatPayMetaKeys( $fresh );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( $trade_no, $fresh->get_transaction_id() );
		$this->assertSame( $trade_no, $meta->get_trade_no() );
		$this->assertSame( $method, $meta->get_method(), '實際收款的是取號，之後退款才不會送刷卡退款' );
		$this->assertSame( 1, $this->count_notes( $order, '黑貓PAY 付款成功' ) );
		$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
		$this->assertInstanceOf( \WP_Error::class, ( new TcatPayGateway() )->process_refund( $order->get_id(), 100.0 ) );
	}

	/** @group happy */
	public function test_取號後改刷卡_繳舊代碼可入帳(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$new   = $this->pay( $order, 'credit' );
		$this->assertNotSame( $old, $new );

		$response = $this->receive( $old );

		$this->assertSame( 'OK', $response->get_data() );
		$this->assert_settled_by_code( $order, $old );
	}

	/** @group edge */
	public function test_舊代碼入帳後_平台重送與補單都不重複入帳(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$this->pay( $order, 'credit' );
		$this->receive( $old );
		$this->receive( $old );
		TcatPayReconcileJob::run( $order->get_id() );
		$this->assert_settled_by_code( $order, $old );
	}

	/** @group security */
	public function test_刷卡已付款後又繳舊代碼_只留重複付款提醒(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$new   = $this->pay( $order, 'credit' );
		$this->receive( $new, false );
		$this->assertSame( $new, $this->fresh( $order )->get_transaction_id() );

		$this->receive( $old );
		$this->receive( $old );

		$fresh = $this->fresh( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( $new, $fresh->get_transaction_id() );
		$this->assertSame( 'credit', ( new TcatPayMetaKeys( $fresh ) )->get_method() );
		$this->assertSame( $new, ( new TcatPayMetaKeys( $fresh ) )->get_trade_no() );
		$this->assertSame( 1, $this->count_notes( $order, '黑貓PAY 付款成功' ) );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** @group security */
	public function test_舊代碼已入帳後刷卡又成功_只留重複付款提醒(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$new   = $this->pay( $order, 'credit' );
		$this->receive( $old );
		$this->receive( $new, false );

		$fresh = $this->fresh( $order );
		$this->assertSame( $old, $fresh->get_transaction_id() );
		$this->assertSame( 'atm', ( new TcatPayMetaKeys( $fresh ) )->get_method() );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/** 偽造的通知（checksum 沒有金鑰）：平台說沒付款就不入帳，之後真的付款仍可入帳 @group security */
	public function test_偽造舊代碼通知不入帳(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$this->pay( $order, 'credit' );

		$this->assertSame( 503, $this->post_tcat_apn( $this->tcat_apn_payload( $old, 'B', true ) )->get_status() );
		$this->assertSame( 'pending', $this->fresh( $order )->get_status() );

		$this->receive( $old );
		$this->assert_settled_by_code( $order, $old );
	}

	/** 兩次取號之後改刷卡，繳的是第一組 @group edge */
	public function test_多次取號後改刷卡_繳最早的代碼可入帳(): void {
		$order = $this->make_tcat_order();
		$first = $this->pay( $order, 'atm' );
		$this->pay( $order, 'cvs_ibon' );
		$this->pay( $order, 'credit' );
		$this->receive( $first );
		$this->assert_settled_by_code( $order, $first );
	}

	/** 升級前就取號又改刷卡的訂單沒有逐筆紀錄：看取號資訊上的編號，再不然看通知的類別 @group edge */
	public function test_升級前的訂單也可入帳(): void {
		foreach ( [ true, false ] as $has_info ) {
			$order = $this->make_tcat_order();
			$old   = $this->pay( $order, 'atm' );
			$this->pay( $order, 'credit' );
			$order = $this->fresh( $order );
			$order->delete_meta_data( '_pc_tcat_pay_code_history' );
			if ( ! $has_info ) {
				$order->delete_meta_data( TcatPayMetaKeys::PAYMENT_INFO_KEY );
			}
			$order->save();

			$this->receive( $old );
			$this->assert_settled_by_code( $order, $old );
		}
	}

	/** 刷卡在前、取號在後：刷卡通知與導轉回報要用刷卡查詢 @group edge */
	public function test_刷卡後改取號_先前的刷卡成功仍可入帳(): void {
		$order = $this->make_tcat_order();
		$card  = $this->pay( $order, 'credit' );
		$this->pay( $order, 'atm' );
		$this->receive( $card, false );

		$fresh = $this->fresh( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( $card, $fresh->get_transaction_id() );
		$this->assertSame( 'credit', ( new TcatPayMetaKeys( $fresh ) )->get_method() );
	}

	/** 通知漏接：自動補單也會查還沒到期的舊代碼 @group happy */
	public function test_通知漏接_自動補單查到舊代碼已繳費(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$this->pay( $order, 'credit' );

		// 刷卡的查詢次數用完後，仍要繼續查舊代碼，而且不留「停止補單」備註
		for ( $i = 0; $i < 7; $i++ ) {
			TcatPayReconcileJob::run( $order->get_id() );
		}
		$this->assertSame( 0, $this->count_notes( $order, '停止自動補單' ) );
		$next = \as_next_scheduled_action( TcatPayReconcileJob::HOOK, [ 'order_id' => $order->get_id() ], TcatPayReconcileJob::GROUP );
		$this->assertIsInt( $next );
		$this->assertEqualsWithDelta( \time() + TcatPayReconcileJob::CVS_INTERVAL, $next, 60 );

		$this->paid[] = $old;
		TcatPayReconcileJob::run( $order->get_id() );
		$this->assert_settled_by_code( $order, $old );
	}

	/** 刷卡建單失敗：目前這筆在平台上不存在，不可因此放棄查舊代碼 @group error */
	public function test_改刷卡建單失敗_仍查得到舊代碼(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$meta  = new TcatPayMetaKeys( $this->fresh( $order ) );
		$meta->update_method( 'credit' );
		$meta->start_attempt( 'PCT' . $order->get_id() . '-FAIL0', 1000 );

		for ( $i = 0; $i < 6; $i++ ) {
			TcatPayReconcileJob::run( $order->get_id() );
		}
		$this->assertSame( 0, $this->count_notes( $order, '已放棄自動重試' ) );
		$this->paid[] = $old;
		TcatPayReconcileJob::run( $order->get_id() );
		$this->assert_settled_by_code( $order, $old );
	}

	/** 舊代碼過期（加一天寬限）後就不再查，刷卡照原本的次數停止 @group edge */
	public function test_舊代碼過期後不再查詢(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$this->pay( $order, 'credit' );
		$fresh = $this->fresh( $order );
		$fresh->delete_meta_data( '_pc_tcat_pay_code_history' );
		$fresh->add_meta_data(
			'_pc_tcat_pay_code_history',
			[
				'trade_no'    => $old,
				'method'      => 'atm',
				'expire_date' => (string) \wp_date( 'Y-m-d', \time() - 3 * DAY_IN_SECONDS ),
			]
		);
		$fresh->save();

		for ( $i = 0; $i < 5; $i++ ) {
			TcatPayReconcileJob::run( $order->get_id() );
		}
		$this->assertSame( [], $this->tcat_collect_requests( TcatPayApiClient::CMD_CVS_ORDER_QUERY ) );
		$this->assertSame( 1, $this->count_notes( $order, '停止自動補單' ) );
	}

	/** 後台「重新查詢付款狀態」也查舊代碼 @group happy */
	public function test_後台查詢補單可查到舊代碼已繳費(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$this->pay( $order, 'credit' );
		$this->paid[] = $old;
		TcatPayGateway::handle_query_action( $this->fresh( $order ) );
		$this->assert_settled_by_code( $order, $old );
	}

	/** 改刷卡前訂單金額變了：舊代碼收的是舊金額 → 轉保留請商家處理，不可當成付清 @group security */
	public function test_舊代碼金額與訂單不同_轉保留(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$fresh = $this->fresh( $order );
		$fresh->set_total( '1200' );
		$fresh->save();
		$this->pay( $order, 'credit' );
		$this->receive( $old );

		$this->assertSame( 'on-hold', $this->fresh( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符' ) );
	}

	// region 訂單已取消或已退款後才收到款項

	/** @return array<string, array{string, string, string}> [子方式, 訂單狀態, 備註裡的付款方式] */
	public static function provide_closed_orders(): array {
		return [
			'已取消後繳 ATM'  => [ 'atm', 'cancelled', 'ATM 虛擬帳號轉帳' ],
			'已取消後繳 ibon' => [ 'cvs_ibon', 'cancelled', 'ibon 超商代碼繳費' ],
			'已取消後刷卡成功'  => [ 'credit', 'cancelled', '信用卡' ],
			'已退款後繳 ATM'  => [ 'atm', 'refunded', 'ATM 虛擬帳號轉帳' ],
		];
	}

	/**
	 * @group error
	 * @dataProvider provide_closed_orders
	 */
	public function test_已取消或已退款後收到款項_留一次備註且不改狀態( string $method, string $status, string $label ): void {
		$order    = $this->make_tcat_order();
		$trade_no = $this->pay( $order, $method );
		$this->fresh( $order )->update_status( $status );

		$is_cvs = 'credit' !== $method;
		$this->assertSame( 'OK', $this->receive( $trade_no, $is_cvs )->get_data() );
		$this->receive( $trade_no, $is_cvs );
		\delete_transient( 'pc_tcat_pay_apn_' . $order->get_id() );
		$this->post_tcat_apn( $this->tcat_apn_payload( $trade_no, 'E', $is_cvs ) ); // 同一筆的撥款 / 請款通知
		TcatPayGateway::handle_query_action( $this->fresh( $order ) );

		$this->assertSame( $status, $this->fresh( $order )->get_status() );
		$this->assertSame( 0, $this->count_notes( $order, '付款成功' ) );
		$notes = \array_values( \array_filter( $this->tcat_order_notes( $order ), static fn( string $note ): bool => \str_contains( $note, '收到款項' ) ) );
		$this->assertCount( 1, $notes );
		foreach ( [ '1000 元', $label, $trade_no, '退款' ] as $text ) {
			$this->assertStringContainsString( $text, $notes[0] );
		}
	}

	/** 審查報告的重現：刷卡付款 → 退款 → 舊代碼又繳費 @group error */
	public function test_刷卡退款後又繳舊代碼_留備註_原本那筆的後續通知不留(): void {
		$order = $this->make_tcat_order();
		$old   = $this->pay( $order, 'atm' );
		$paid  = $this->pay( $order, 'credit' );
		$this->receive( $paid, false );
		$this->fresh( $order )->update_status( 'refunded' );

		\delete_transient( 'pc_tcat_pay_apn_' . $order->get_id() );
		$this->post_tcat_apn( $this->tcat_apn_payload( $paid, 'E' ) );
		$this->assertSame( 0, $this->count_notes( $order, '收到款項' ), '原本那筆的請款通知不是新的款項' );

		$this->receive( $old );
		$this->assertSame( 1, $this->count_notes( $order, '收到款項' ) );
		$this->assertSame( 1, $this->count_notes( $order, $old . '）' ) );
		$this->assertSame( 'refunded', $this->fresh( $order )->get_status() );
	}

	/** @group security */
	public function test_已取消的訂單收到偽造通知_不留收款備註(): void {
		$order    = $this->make_tcat_order();
		$trade_no = $this->pay( $order, 'atm' );
		$this->fresh( $order )->update_status( 'cancelled' );
		$this->post_tcat_apn( $this->tcat_apn_payload( $trade_no, 'B', true ) );
		$this->assertSame( 0, $this->count_notes( $order, '收到款項' ) );
	}

	// endregion
}
