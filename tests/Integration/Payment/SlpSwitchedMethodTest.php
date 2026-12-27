<?php
/**
 * 顧客在 SHOPLINE 付款後，訂單的付款方式被改成別的（區塊結帳切換選項時 WooCommerce 會立刻改訂單），付款通知仍要入帳
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\WebHook;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\OrderResolver;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\RedirectGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedReference;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 * @group shopline
 */
final class SlpSwitchedMethodTest extends TestCase {

	/** @var string|null 原始環境 */
	private ?string $original_env = null;

	/** @var int 模擬 SHOPLINE 建立過幾次結帳 */
	private int $sessions = 0;

	/** 只允許模擬的「建立結帳」，其餘對外請求一律擋下 */
	protected function configure_dependencies(): void {
		$this->original_env = Plugin::$env;
		\add_filter( 'pre_http_request', [ $this, 'mock_http' ], 1, 3 );
		foreach ( [ RedirectGateway::ID, EmbeddedGateway::ID ] as $id ) {
			ProviderUtils::update_option(
				$id,
				[
					'enabled'    => 'yes',
					'mode'       => 'test',
					'merchantId' => 'm',
					'apiKey'     => 'a',
					'clientKey'  => 'c',
					'signKey'    => 's',
				]
			);
		}
	}

	/** 還原環境 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 1 );
		if ( null !== $this->original_env ) {
			Plugin::$env = $this->original_env;
		}
		parent::tear_down();
	}

	/**
	 * @param mixed  $preempt 攔截結果
	 * @param mixed  $args    請求參數
	 * @param string $url     網址
	 * @return mixed
	 */
	public function mock_http( mixed $preempt, mixed $args, string $url ): mixed {
		if ( ! \str_ends_with( $url, '/sessions/create' ) ) {
			return new \WP_Error( 'http_request_blocked', '測試中不允許對外請求' );
		}
		$body = \json_decode( (string) $args['body'], true );
		$id   = 'se_' . $body['referenceId'] . '_' . ( ++$this->sessions );
		return [
			'headers'  => [],
			'cookies'  => [],
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'body'     => (string) \wp_json_encode(
				[
					'sessionId'  => $id,
					'status'     => 'CREATED',
					'sessionUrl' => 'https://example.com/pay',
					'createTime' => \time() * 1000,
				] + $body
			),
		];
	}

	/** 導轉式下單一次，回傳 sessionId */
	private function pay_by_redirect( \WC_Order $order ): string {
		$order->set_payment_method( RedirectGateway::ID );
		$order->save();
		$result = ( new RedirectGateway() )->process_payment( $order->get_id() );
		$this->assertSame( 'success', $result['result'] ?? '' );
		return 'se_' . $order->get_id() . '_' . $this->sessions;
	}

	/** 建立待付款訂單 */
	private function make_order(): \WC_Order {
		$order = \wc_create_order();
		$order->set_currency( 'TWD' );
		$order->set_billing_email( 't@example.com' );
		$order->set_total( '100' );
		$order->save();
		return $order;
	}

	/** 顧客改選別的付款方式 */
	private function switch_to( \WC_Order $order, string $method, string $title, string $status = '' ): void {
		$fresh = $this->fresh( $order );
		$fresh->set_payment_method( $method );
		$fresh->set_payment_method_title( $title );
		if ( '' !== $status ) {
			$fresh->set_status( $status );
		}
		$fresh->save();
	}

	/** 重讀訂單 */
	private function fresh( \WC_Order $order ): \WC_Order {
		\clean_post_cache( $order->get_id() );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/** 送付款通知，回傳錯誤訊息（空字串 = 正常處理） */
	private function notify( string $trade, string $reference, string $session = '', string $status = 'SUCCEEDED', int $cents = 10000 ): string {
		Plugin::$env = 'local';
		$amount      = [
			'value'    => $cents,
			'currency' => 'TWD',
		];
		$data        = [
			'referenceOrderId' => $reference,
			'tradeOrderId'     => $trade,
			'status'           => $status,
			'order'            => [
				'merchantId'       => 'm',
				'referenceOrderId' => $reference,
				'createTime'       => \time(),
				'amount'           => $amount,
				'customer'         => [
					'referenceCustomerId' => 'c',
					'customerId'          => 'sc',
				],
			],
			'payment'          => [
				'paymentMethod'   => 'CreditCard',
				'paymentBehavior' => 'Regular',
				'paidAmount'      => $amount,
			],
		] + ( '' !== $session ? [ 'sessionId' => $session ] : [] );
		$request     = new \WP_REST_Request( 'POST', '/power-checkout/slp/webhook' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body(
			(string) \wp_json_encode(
				[
					'id'      => 'EVT' . \wp_rand(),
					'type'    => 'SUCCEEDED' === $status ? 'trade.succeeded' : 'trade.failed',
					'created' => \time(),
					'data'    => $data,
				]
			)
		);
		$response = WebHook::instance()->post_webhook_callback( $request );
		$this->assertSame( 200, $response->get_status() );
		return (string) ( $response->get_data()['message'] ?? '' );
	}

	/** @return string[] 訂單備註 */
	private function notes( \WC_Order $order ): array {
		return \array_map( static fn( $n ): string => (string) $n->content, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}

	/** 含某段文字的備註數 */
	private function count_notes( \WC_Order $order, string $text ): int {
		return \count( \array_filter( $this->notes( $order ), static fn( string $n ): bool => \str_contains( $n, $text ) ) );
	}

	/** @return array<string, array{string, string}> 改選的付款方式與當下狀態 */
	public function provide_switched(): array {
		return [
			'只切換選項，還沒下單' => [ 'bacs', 'pending' ],
			'切到 PayNow'  => [ PaynowGateway::ID, 'pending' ],
			'已改用銀行轉帳下單'  => [ 'bacs', 'on-hold' ],
			'付款失敗後切換'    => [ 'cheque', 'failed' ],
		];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider provide_switched
	 */
	public function test_導轉付款後切走_通知仍入帳並改回SHOPLINE( string $method, string $status ): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$this->switch_to( $order, $method, '別的方式', $status );

		$this->assertSame( '', $this->notify( 'T1', 'RL1', $session ) );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ 'processing', RedirectGateway::ID, 'T1' ], [ $fresh->get_status(), $fresh->get_payment_method(), $fresh->get_transaction_id() ] );
		$this->assertSame( 1, $this->count_notes( $order, '改回' ) );

		$before = $this->notes( $order );
		$this->assertSame( '', $this->notify( 'T1', 'RL1', $session ) );
		$this->assertSame( $before, $this->notes( $order ), '重送不可再處理一次' );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_站內付付款後切走_通知仍入帳並改回站內付(): void {
		$order = $this->make_order();
		$order->set_payment_method( EmbeddedGateway::ID );
		$ref = EmbeddedReference::next( $order );
		$this->switch_to( $order, 'bacs', '銀行轉帳', 'on-hold' );

		$this->assertSame( '', $this->notify( 'T2', $ref ) );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ 'processing', EmbeddedGateway::ID, 'T2' ], [ $fresh->get_status(), $fresh->get_payment_method(), $fresh->get_transaction_id() ] );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_切走再切回重新下單_第一筆的通知仍入帳(): void {
		$order = $this->make_order();
		$first = $this->pay_by_redirect( $order );
		$this->switch_to( $order, 'bacs', '銀行轉帳' );
		$fresh  = $this->fresh( $order );
		$second = $this->pay_by_redirect( $fresh );
		$this->assertNotSame( $first, $second );

		$this->assertSame( '', $this->notify( 'T3', 'RL3', $first ) );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ 'processing', RedirectGateway::ID, 'T3' ], [ $fresh->get_status(), $fresh->get_payment_method(), $fresh->get_transaction_id() ] );

		// 第二筆也付了：只留一次備註
		$this->notify( 'T4', 'RL4', $second );
		$this->notify( 'T4', 'RL4', $second );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ 'processing', 'T3' ], [ $fresh->get_status(), $fresh->get_transaction_id() ] );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_舊版只存一個結帳編號的訂單_重新下單後舊編號仍可對應(): void {
		$order = $this->make_order();
		( new MetaKeys( $order ) )->update_identity( 'se_old_version' );
		$this->pay_by_redirect( $order );

		$this->assertSame( '', $this->notify( 'T5', 'RL5', 'se_old_version' ) );
		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
	}

	/** @return array<string, array{string, string}> 已由別家收款的訂單 */
	public function provide_paid(): array {
		return [
			'貨到付款處理中' => [ 'cod', 'processing' ],
			'別家付款已完成' => [ 'bacs', 'completed' ],
		];
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider provide_paid
	 */
	public function test_訂單已用別的方式處理_不改訂單只留一次備註( string $method, string $status ): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$this->switch_to( $order, $method, '別的方式', $status );

		$this->notify( 'T6', 'RL6', $session );
		$this->notify( 'T6', 'RL6', $session );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ $status, $method, '' ], [ $fresh->get_status(), $fresh->get_payment_method(), $fresh->get_transaction_id() ] );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_訂單因另一家金額不符保留中_不可入帳(): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$this->switch_to( $order, PaynowGateway::ID, 'PayNow' );
		PendingPaymentWindow::hold( $this->fresh( $order ), PaynowGateway::ID, 'PayNow ', 'pp_1', '90', 100, 'N1' );

		$this->notify( 'T7', 'RL7', $session );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ 'on-hold', PaynowGateway::ID, 'N1' ], [ $fresh->get_status(), $fresh->get_payment_method(), $fresh->get_transaction_id() ] );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_切走後金額不符_不入帳也不改付款方式(): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$this->switch_to( $order, 'bacs', '銀行轉帳', 'on-hold' );

		$this->notify( 'T8', 'RL8', $session, 'SUCCEEDED', 9000 );
		$this->notify( 'T8', 'RL8', $session, 'SUCCEEDED', 9000 );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ 'on-hold', 'bacs', '' ], [ $fresh->get_status(), $fresh->get_payment_method(), $fresh->get_transaction_id() ] );
		$this->assertSame( 1, $this->count_notes( $order, '拒絕變更狀態' ) );
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_切走後訂單對不上_不入帳(): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$other   = $this->make_order();
		$this->switch_to( $order, 'bacs', '銀行轉帳' );
		$this->switch_to( $other, 'bacs', '銀行轉帳' );

		$this->assertNotSame( '', $this->notify( 'T9', (string) $other->get_id(), $session ), '數字編號指向別張訂單' );
		$this->assertNotSame( '', $this->notify( 'T9', 'RL9', 'se_unknown' ), '沒見過的結帳編號' );
		$this->assertNotSame( '', $this->notify( 'T9', (string) $other->get_id() ), '從沒送去 SHOPLINE 的訂單' );
		$this->assertNotSame( '', $this->notify( 'T9', $order->get_id() . '-1-ABCDEF' ), '不在歷史內的嘗試編號' );
		foreach ( [ $order, $other ] as $o ) {
			$this->assertSame( [ 'pending', 'bacs' ], [ $this->fresh( $o )->get_status(), $this->fresh( $o )->get_payment_method() ] );
		}
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_切走後收到失敗通知_訂單不變(): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$this->switch_to( $order, 'bacs', '銀行轉帳', 'on-hold' );

		$this->notify( 'T10', 'RL10', $session, 'FAILED' );
		$fresh = $this->fresh( $order );
		$this->assertSame( [ 'on-hold', 'bacs', '' ], [ $fresh->get_status(), $fresh->get_payment_method(), ( new MetaKeys( $fresh ) )->get_payment_identity() ] );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_已取消的訂單_切走後的通知不復活訂單(): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$this->switch_to( $order, 'bacs', '銀行轉帳', 'cancelled' );

		$this->notify( 'T11', 'RL11', $session );
		$this->assertSame( [ 'cancelled', 'bacs' ], [ $this->fresh( $order )->get_status(), $this->fresh( $order )->get_payment_method() ] );
		$this->assertSame( 1, $this->count_notes( $order, '終態' ) );
	}

	/**
	 * 退款通知不放寬：訂單已改由別家付款時，不可替別家的訂單建立退款
	 *
	 * @test
	 * @group security
	 */
	public function test_退款查單仍只接受SHOPLINE訂單(): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		( new MetaKeys( $order ) )->update_payment_identity( 'T12' );
		$this->assertNotNull( OrderResolver::resolve( 'T12', 'RL12', $session ) );
		$this->switch_to( $order, 'bacs', '銀行轉帳' );
		$this->assertNull( OrderResolver::resolve( 'T12', 'RL12', $session ) );
	}

	/**
	 * 通知處理到一半，顧客剛好切換選項：不可因此漏掉這筆通知
	 *
	 * @test
	 * @group edge
	 */
	public function test_等待鎖時付款方式被切走_仍入帳(): void {
		$order   = $this->make_order();
		$session = $this->pay_by_redirect( $order );
		$done    = false;
		$switch  = function ( string $sql ) use ( &$done, $order ): string {
			if ( ! $done && \str_contains( $sql, 'GET_LOCK' ) ) {
				$done = true;
				$this->switch_to( $order, 'bacs', '銀行轉帳' );
			}
			return $sql;
		};
		\add_filter( 'query', $switch );
		$this->notify( 'T13', 'RL13', $session );
		\remove_filter( 'query', $switch );
		$this->assertTrue( $done );
		$this->assertSame( [ 'processing', RedirectGateway::ID ], [ $this->fresh( $order )->get_status(), $this->fresh( $order )->get_payment_method() ] );
	}
}
