<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowCallback;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * PayNow：訂單取消、退款或完成後才收到款項，要在訂單留備註讓商家處理
 *
 * @group integration
 * @group paynow
 * @group payment
 */
final class PaynowPaymentAfterClosedTest extends TestCase {
	use PendingPaymentTestTrait;
	use OrderStorageTestTrait;

	private const PRIVATE_KEY = 'test_private_key_closed';

	private const INTENT_ID = 'pp_closed_001';

	/** @var string 備註的共同文字 */
	private const NOTE = '收到付款，請確認';

	protected function configure_dependencies(): void {
		\putenv( 'API_MODE=mock' );
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'public_key'  => 'test_public_key',
				'private_key' => self::PRIVATE_KEY,
			]
		);
		\add_filter(
			'paynow_mock_retrieve_payment_intent_response',
			static fn(): array => [
				'status' => 200,
				'type'   => 'success',
				'result' => [
					'id'      => self::INTENT_ID,
					'status'  => 'success',
					'amount'  => 1000,
					'payment' => [
						'paymentMethod' => 'CreditCard',
						'transactionNo' => 'TX1',
					],
				],
			]
		);
	}

	public function tear_down(): void {
		\putenv( 'API_MODE' );
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		parent::tear_down();
	}

	private function create_order( string $status = 'pending' ): \WC_Order {
		$order = $this->create_pending_order( PaynowGateway::ID );
		( new PaynowMetaKeys( $order ) )->update_payment_intent_id( self::INTENT_ID );
		if ( 'pending' !== $status ) {
			$order->update_status( $status );
		}
		return $order;
	}

	/** @param array<string, mixed> $extra 其他欄位 */
	private function notify( array $extra = [], string $key = self::PRIVATE_KEY ): void {
		$body = (string) \wp_json_encode(
			[
				'Status'          => 'Success',
				'Amount'          => '1000',
				'PaymentIntentId' => self::INTENT_ID,
				'PaymentType'     => 'CreditCard',
				'TransactionNo'   => 'TX1',
				...$extra,
			]
		);
		PaynowCallback::instance()->handle_notify( $body, \strtoupper( \hash_hmac( 'sha256', $body, $key ) ) );
	}

	private function total_notes( \WC_Order $order ): int {
		return \count( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_closed
	 */
	public function test_訂單結案後才收到款項_留一次備註_狀態不變( string $status, string $text ): void {
		$order = $this->create_order( $status );
		$this->notify();
		$this->notify();

		$this->assertSame( $status, $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, $text ) );
		$this->assertSame( 1, $this->count_notes( $order, 'TX1' ), '備註要有交易編號，同一筆只留一次' );
		$this->assertSame( 1, $this->count_notes( $order, self::INTENT_ID ) );
		$this->assertSame( 0, $this->count_notes( $order, '重放' ), '不可讓商家以為可以忽略' );
	}

	/** @return array<string, array{string, string}> */
	public static function provide_closed(): array {
		return [
			'已取消' => [ 'cancelled', '訂單已取消但收到付款，請確認並退款' ],
			'已退款' => [ 'refunded', '訂單已退款但又收到付款，請確認並退款' ],
			'已完成' => [ 'completed', '訂單已完成但又收到付款，請確認是否需要退款' ],
		];
	}

	/** @group happy */
	public function test_取消的訂單_記下付款資料_可在訂單頁退款(): void {
		$order = $this->create_order();
		$order->set_payment_method( 'bacs' ); // 區塊版在選付款方式時就會寫入
		$order->update_status( 'cancelled' );
		$this->notify();

		$fresh = $this->reload( $order );
		$this->assertSame( 'TX1', $fresh->get_transaction_id() );
		$this->assertSame( PaynowGateway::ID, $fresh->get_payment_method() );
		$this->assertSame( self::INTENT_ID, ( new PaynowMetaKeys( $fresh ) )->get_payment_detail()['PaymentIntentId'] ?? '' );
		$this->assertNotWPError( ( new PaynowGateway() )->process_refund( $fresh->get_id(), 1000.0, '' ) );
	}

	/** @group security */
	public function test_已由別家收款後取消_不蓋掉原本的交易編號(): void {
		$order = $this->create_order();
		$order->set_payment_method( 'bacs' );
		$order->payment_complete( 'OTHER1' );
		$order->update_status( 'cancelled' );
		$this->notify();

		$fresh = $this->reload( $order );
		$this->assertSame( 'OTHER1', $fresh->get_transaction_id() );
		$this->assertSame( 'bacs', $fresh->get_payment_method() );
		$this->assertSame( 1, $this->count_notes( $order, self::NOTE ) );
	}

	/**
	 * @group happy
	 * @dataProvider provide_status_after_paid
	 */
	public function test_已入帳的訂單收到同一筆重送_不誤報( string $status ): void {
		$order = $this->create_order();
		$this->notify();
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		if ( 'processing' !== $status ) {
			$this->reload( $order )->update_status( $status );
		}
		$before = $this->total_notes( $order );

		$this->notify();
		PaynowGateway::handle_query_action( $this->reload( $order ) );
		$this->assertSame( $status, $this->reload( $order )->get_status() );
		$this->assertSame( 0, $this->count_notes( $order, self::NOTE ) );
		$this->assertSame( 0, $this->count_notes( $order, '重放' ) );
		$this->notify();
		$this->assertLessThanOrEqual( $before + 1, $this->total_notes( $order ), '付款通知重送不留備註' );
	}

	/** @return array<string, array{string}> */
	public static function provide_status_after_paid(): array {
		return [
			'處理中' => [ 'processing' ],
			'已完成' => [ 'completed' ],
			'已退款' => [ 'refunded' ],
			'已取消' => [ 'cancelled' ],
		];
	}

	/**
	 * @group security
	 * @dataProvider provide_untrusted
	 * @param array<string, mixed> $extra 通知欄位
	 */
	public function test_簽章錯誤_失敗通知_不留備註( array $extra, string $key ): void {
		$order  = $this->create_order( 'cancelled' );
		$before = $this->total_notes( $order );
		$this->notify( $extra, $key );
		$fresh = $this->reload( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( '', $fresh->get_transaction_id() );
		$this->assertSame( $before, $this->total_notes( $order ) );
	}

	/** @return array<string, array{array<string, mixed>, string}> */
	public static function provide_untrusted(): array {
		return [
			'簽章錯誤而且金額不符' => [ [ 'Amount' => '900' ], 'wrong' ],
			'簽章錯誤' => [ [], 'wrong' ],
			'付款失敗' => [ [ 'Status' => 'Failed' ], self::PRIVATE_KEY ],
		];
	}

	/** @group happy */
	public function test_後台查詢也留同一則備註_之後通知不重複(): void {
		$order = $this->create_order( 'cancelled' );
		PaynowGateway::handle_query_action( $this->reload( $order ) );
		$this->notify();
		$this->assertSame( 'cancelled', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, self::NOTE ) );
	}

	/** @return array<string, array{string, bool}> */
	public static function provide_mismatch(): array {
		$cases = [];
		foreach ( [ 'processing', 'cancelled', 'refunded', 'completed' ] as $status ) {
			foreach ( self::provide_storage() as $label => [ $hpos ] ) {
				$cases[ "{$status}，{$label}" ] = [ $status, $hpos ];
			}
		}
		return $cases;
	}

	/**
	 * 結案後才收到、金額又不符的款項
	 *
	 * @group error
	 * @dataProvider provide_mismatch
	 */
	public function test_結案後收到金額不符的款項_留一次備註_狀態不變( string $status, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order( $status );
		$this->assert_stored( $order, $hpos );
		$this->notify( [ 'Amount' => '900' ] );
		$this->notify( [ 'Amount' => '900' ] );

		$fresh = $this->reload( $order );
		$this->assertSame( $status, $fresh->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '900 元' ), '要寫明實收金額，同一筆只留一次' );
		$this->assertSame( 1, $this->count_notes( $order, '訂單金額是 1000 元' ) );
		$this->assertSame( 1, $this->count_notes( $order, 'TX1' ) );
		$this->assertSame( 1, $this->count_notes( $order, '收到付款，請確認' ) );
		$this->assertSame( 'TX1', $fresh->get_transaction_id() );
		$is_refund = \in_array( $status, [ 'cancelled', 'refunded' ], true );
		$this->assertSame( 1, $this->count_notes( $order, $is_refund ? '請依實收金額退款' : '再決定補收或退款' ) );
		$this->assertSame( 0, $this->count_notes( $order, '不用處理' ), '金額不符一定要處理' );
	}

	/**
	 * 商家先把訂單改成「處理中」，款項才到
	 *
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_商家先改成處理中_款項才到_留一次備註並記下交易編號( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order( 'processing' );
		$this->assert_stored( $order, $hpos );
		$this->notify();
		$this->notify();
		PaynowGateway::handle_query_action( $this->reload( $order ) );

		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'TX1', $fresh->get_transaction_id() );
		$this->assertSame( self::INTENT_ID, ( new PaynowMetaKeys( $fresh ) )->get_payment_detail()['PaymentIntentId'] ?? '' );
		$this->assertSame( 1, $this->count_notes( $order, self::NOTE ) );
		$this->assertSame( 1, $this->count_notes( $order, '1000 元（交易編號 TX1' ) );

		// 之後商家出貨、改成已完成，同一筆重送也不再提醒
		$fresh->update_status( 'completed' );
		$this->notify();
		$this->assertSame( 1, $this->count_notes( $order, self::NOTE ) );
	}

	/** @group security */
	public function test_商家先改成處理中_已有別的交易編號時不覆蓋(): void {
		$order = $this->create_order();
		$order->payment_complete( 'MANUAL1' );
		$this->notify();
		$this->notify();

		$fresh = $this->reload( $order );
		$this->assertSame( 'MANUAL1', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, 'TX1' ) );
	}

	/** @group security */
	public function test_商家先改成處理中_偽造或失敗的通知不留備註(): void {
		$order  = $this->create_order( 'processing' );
		$before = $this->total_notes( $order );
		$this->notify( [], 'wrong' );
		$this->notify( [ 'Amount' => '900' ], 'wrong' );
		$this->notify( [ 'Status' => 'Failed' ] );
		$this->assertSame( $before, $this->total_notes( $order ) );
		$this->assertSame( '', $this->reload( $order )->get_transaction_id() );
	}

	/** @return array<string, array{string, bool}> */
	public static function provide_manual_status(): array {
		return [
			'保留，HPOS 開' => [ 'on-hold', true ],
			'保留，HPOS 關' => [ 'on-hold', false ],
			'等待付款'      => [ 'pending', true ],
			'失敗'          => [ 'failed', true ],
		];
	}

	/**
	 * 入帳後商家手動改狀態，同一筆通知重送不可改回處理中
	 *
	 * @group error
	 * @dataProvider provide_manual_status
	 */
	public function test_入帳後商家改了狀態_同一筆重送不變更( string $status, bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order();
		$this->notify();
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
		$this->reload( $order )->update_status( $status );
		$before = $this->total_notes( $order );

		$this->notify();
		$this->notify( [ 'Amount' => '900' ] );
		$this->assertSame( $status, $this->reload( $order )->get_status() );
		$this->assertSame( $before, $this->total_notes( $order ), '正常重送不可誤報' );
	}

	/**
	 * 還沒入帳過的訂單，商家先改成保留，第一次收到款項仍要入帳
	 *
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_保留中的訂單第一次收到款項_照常入帳( bool $hpos ): void {
		$this->use_storage( $hpos );
		$order = $this->create_order( 'on-hold' );
		$this->notify();
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( 'TX1', $fresh->get_transaction_id() );
	}

	/**
	 * 上一次入帳寫到一半中斷（有付款明細、沒有付款時間）：重送要補完入帳
	 *
	 * @group edge
	 */
	public function test_入帳中斷後重送_補完入帳(): void {
		$order = $this->create_order();
		( new PaynowMetaKeys( $order ) )->update_payment_detail(
			[
				'Status'          => 'Success',
				'PaymentIntentId' => self::INTENT_ID,
			]
		);
		$this->notify();
		$this->assertSame( 'processing', $this->reload( $order )->get_status() );
	}
}
