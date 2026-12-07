<?php
/** SLP 背景補單及共用認列的整合測試。 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Trade\Payment\PaymentDTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\WebHook;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\SlpReconcileJob;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\RedirectGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Enums\StatusSource;
use Tests\Integration\Payment\Doubles\SlpEmbeddedTestTrait;
use Tests\Integration\TestCase;

/** @group payment */
final class SlpReconcileTest extends TestCase {
	use SlpEmbeddedTestTrait;

	private const HOOK    = 'power_checkout_slp_reconcile';
	private const GROUP   = 'power-checkout';
	private const TRADE   = 'TRADE_RECONCILE_TEST';
	private const SESSION = 'se_reconcile_test';

	protected function configure_dependencies(): void {
		$this->setup_slp_embedded( true );
		\update_option( 'power_checkout_slp_reconcile_enabled', 'yes' );
		$this->block_slp_http();
	}

	public function tear_down(): void {
		$this->reset_slp_embedded_http();
		parent::tear_down();
	}

	/** @group happy */
	public function test_redirect_reconciles_without_browser_or_webhook(): void {
		$order   = $this->make_slp_embedded_order( 1000, 'pending', null, RedirectGateway::ID );
		$session = [
			'sessionId'   => self::SESSION,
			'referenceId' => (string) $order->get_id(),
			'status'      => 'CREATED',
			'sessionUrl'  => 'https://example.org/sandbox',
			'createTime'  => \time() * 1000,
			'amount'      => [
				'currency' => 'TWD',
				'value'    => 100000,
			],
		];
		$this->fake_slp_http( '/trade/sessions/create', $this->slp_json_response( $session ) );
		$this->assertSame( 'success', ( new RedirectGateway() )->process_payment( $order->get_id() )['result'] );
		$this->assert_scheduled( $order, self::SESSION, 0 );
		$session['status']         = 'SUCCEEDED';
		$session['paymentDetails'] = [
			[
				'tradeOrderId'       => self::TRADE,
				'paymentStatus'      => 'SUCCEEDED',
				'paymentSuccessTime' => \time() * 1000,
				'paymentMethod'      => 'CreditCard',
			],
		];
		$this->fake_slp_http( '/trade/sessions/query', $this->slp_json_response( $session ) );
		$payment              = $this->slp_payment_payload( self::TRADE, 'RL_RECONCILE' );
		$payment['sessionId'] = self::SESSION;
		$this->fake_slp_http( '/trade/payment/get', $this->slp_json_response( $payment ) );

		\do_action( self::HOOK, $order->get_id(), self::SESSION, 0 );

		$this->assert_paid_once( $order );
		$this->assertFalse( \as_has_scheduled_action( self::HOOK, [ $order->get_id(), self::SESSION, 1 ], self::GROUP ) );
	}

	/** @group happy */
	public function test_embedded_confirm_schedules_only_after_creating_trade(): void {
		$order   = $this->make_slp_embedded_order();
		$gateway = new EmbeddedGateway();
		$gateway->dispatch( $order, [] );
		$this->assertFalse( \as_has_scheduled_action( self::HOOK, [ $order->get_id(), self::TRADE, 0 ], self::GROUP ) );
		$this->fake_slp_http(
			'/trade/payment/create',
			$this->slp_json_response(
				[
					'tradeOrderId' => self::TRADE,
					'status'       => 'CREATED',
					'nextAction'   => [ 'type' => '3DS' ],
				]
				)
		);
		$gateway->dispatch( $order, [ 'pay_session' => 'opaque-test-session' ] );
		$this->assert_scheduled( $order, self::TRADE, 0 );
	}

	/** @group edge */
	public function test_distinct_orders_can_have_pending_actions_at_the_same_time(): void {
		$first  = $this->make_slp_embedded_order( 1000, 'pending', self::TRADE );
		$second = $this->make_slp_embedded_order( 1000, 'pending', 'TRADE_OTHER_ORDER' );
		$store  = new \ReflectionProperty( \ActionScheduler_Store::class, 'store' );
		$store->setAccessible( true );
		$original = $store->getValue();
		$store->setValue( null, new \ActionScheduler_DBStore() );
		try {
			SlpReconcileJob::schedule( $first, self::TRADE );
			SlpReconcileJob::schedule( $second, 'TRADE_OTHER_ORDER' );
			$this->assert_scheduled( $first, self::TRADE, 0 );
			$this->assert_scheduled( $second, 'TRADE_OTHER_ORDER', 0 );
		} finally {
			$store->setValue( null, $original );
		}
	}

	/** @group error */
	public function test_query_error_retries_and_stops_at_limit(): void {
		$order = $this->make_slp_embedded_order( 1000, 'pending', self::TRADE );
		$this->fake_slp_http( '/trade/payment/get', new \WP_Error( 'timeout', 'timeout' ) );
		for ( $attempt = 0; $attempt < 6; ++$attempt ) {
			SlpReconcileJob::run( $order->get_id(), self::TRADE, $attempt );
			if ( $attempt < 5 ) {
				$this->assert_scheduled( $order, self::TRADE, $attempt + 1 );
			}
		}
		SlpReconcileJob::run( $order->get_id(), self::TRADE, 6 );
		$this->assertCount( 6, $this->slp_api_requests() );
		$this->assertFalse( \as_has_scheduled_action( self::HOOK, [ $order->get_id(), self::TRADE, 6 ], self::GROUP ) );
		$this->assertFalse( \wc_get_order( $order->get_id() )->is_paid() );
	}

	/** @group security */
	public function test_wrong_amount_cannot_be_reconciled_or_repeat_warning_notes(): void {
		$order                                     = $this->make_slp_embedded_order( 1000, 'pending', self::TRADE );
		$payment                                   = $this->slp_payment_payload( self::TRADE, (string) $order->get_id() );
		$payment['payment']['paidAmount']['value'] = 1;
		$this->fake_slp_http( '/trade/payment/get', $this->slp_json_response( $payment ) );
		SlpReconcileJob::run( $order->get_id(), self::TRADE, 0 );
		$notes = \count( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
		SlpReconcileJob::run( $order->get_id(), self::TRADE, 1 );

		$fresh = \wc_get_order( $order->get_id() );
		$this->assertFalse( $fresh->is_paid() );
		$this->assertSame( [], ( new MetaKeys( $fresh ) )->get_payment_detail() );
		$this->assertCount( $notes, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) );
	}

	/** @group edge */
	public function test_three_stale_settlement_instances_only_write_one_payment(): void {
		$order       = $this->make_slp_embedded_order( 1000, 'pending', self::TRADE );
		$payment     = PaymentDTO::create( $this->slp_payment_payload( self::TRADE, (string) $order->get_id() ) );
		$webhook     = new StatusManager( $payment, new \WC_Order( $order->get_id() ), StatusSource::WEBHOOK );
		$return      = new StatusManager( $payment, new \WC_Order( $order->get_id() ), StatusSource::RETURN_SYNC );
		$overlap     = false;
		$before_save = static function ( \WC_Order $saving_order ) use ( $order, $return, &$overlap ): void {
			if ( $saving_order->get_id() === $order->get_id() && !$overlap ) {
				$overlap = true;
				$return->update_order_status();
			}
		};
		\add_action( 'woocommerce_before_order_object_save', $before_save );
		try {
			$webhook->update_order_status();
		} finally {
			\remove_action( 'woocommerce_before_order_object_save', $before_save );
		}
		$this->assertTrue( $overlap );
		$return->update_order_status();
		$this->assert_paid_once( $order );

		SlpReconcileJob::run( $order->get_id(), self::TRADE, 0 );
		$this->assertCount( 0, $this->slp_api_requests() );
		$this->assert_paid_once( $order );
	}

	/** @group edge */
	public function test_webhook_delivered_while_background_queries_is_recognized_once(): void {
		$order   = $this->make_slp_embedded_order( 1000, 'pending', self::TRADE );
		$payment = $this->slp_payment_payload( self::TRADE, (string) $order->get_id() );
		$this->fake_slp_http( '/trade/payment/get', $this->slp_json_response( $payment ) );
		$request = $this->signed_webhook( $payment );
		$webhook = static function ( mixed $preempt, array $args, string $url ) use ( $request ): mixed {
			if ( \str_contains( $url, '/trade/payment/get' ) ) {
				WebHook::instance()->post_webhook_callback( $request );
			}
			return $preempt;
		};
		\add_filter( 'pre_http_request', $webhook, 9, 3 );
		try {
			SlpReconcileJob::run( $order->get_id(), self::TRADE, 0 );
		} finally {
			\remove_filter( 'pre_http_request', $webhook, 9 );
		}
		WebHook::instance()->post_webhook_callback( $request );
		$this->assertCount( 1, $this->slp_api_requests() );
		$this->assert_paid_once( $order );
		$this->assertFalse( \as_has_scheduled_action( self::HOOK, [ $order->get_id(), self::TRADE, 1 ], self::GROUP ) );
	}

	/** @group edge */
	public function test_expired_cancelled_and_superseded_payments_stop(): void {
		$order   = $this->make_slp_embedded_order( 1000, 'pending', self::TRADE );
		$payment = $this->slp_payment_payload( self::TRADE, (string) $order->get_id(), 'EXPIRED' );
		$this->fake_slp_http( '/trade/payment/get', $this->slp_json_response( $payment ) );
		SlpReconcileJob::run( $order->get_id(), self::TRADE, 0 );
		$this->assertFalse( \as_has_scheduled_action( self::HOOK, [ $order->get_id(), self::TRADE, 1 ], self::GROUP ) );

		( new MetaKeys( $order ) )->update_payment_identity( 'TRADE_REPLACEMENT' );
		SlpReconcileJob::run( $order->get_id(), self::TRADE, 0 );
		$order->update_status( 'cancelled' );
		SlpReconcileJob::run( $order->get_id(), 'TRADE_REPLACEMENT', 0 );
		$this->assertCount( 1, $this->slp_api_requests() );
		$this->assertSame( 'cancelled', \wc_get_order( $order->get_id() )->get_status() );
	}

	/** @group edge */
	public function test_existing_installation_and_old_order_are_not_scheduled_automatically(): void {
		$order = $this->make_slp_embedded_order( 1000, 'pending', self::TRADE );
		\delete_option( 'power_checkout_slp_reconcile_enabled' );
		SlpReconcileJob::activate();
		SlpReconcileJob::schedule( $order, self::TRADE );
		$this->assertFalse( \as_has_scheduled_action( self::HOOK, [ $order->get_id(), self::TRADE, 0 ], self::GROUP ) );
		\update_option( 'power_checkout_slp_reconcile_enabled', 'yes' );
		SlpReconcileJob::register_hooks();
		$this->assertFalse( \as_has_scheduled_action( self::HOOK, [ $order->get_id(), self::TRADE, 0 ], self::GROUP ) );
	}

	/** @param array<string, mixed> $payment Webhook 的付款交易資料。 */
	private function signed_webhook( array $payment ): \WP_REST_Request {
		$payload   = (string) \wp_json_encode(
			[
				'id'      => 'EVENT_RECONCILE_TEST',
				'type'    => 'trade.succeeded',
				'created' => \time(),
				'data'    => $payment,
			]
		);
		$timestamp = (string) ( \time() * 1000 );
		$request   = new \WP_REST_Request( 'POST', '/power-checkout/slp/webhook' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'timestamp', $timestamp );
		$request->set_header( 'sign', \hash_hmac( 'sha256', "{$timestamp}.{$payload}", self::$slp_sign_key ) );
		$request->set_body( $payload );
		return $request;
	}

	private function assert_scheduled( \WC_Order $order, string $identity, int $attempt ): void {
		$timestamp = \as_next_scheduled_action( self::HOOK, [ $order->get_id(), $identity, $attempt ], self::GROUP );
		$this->assertIsInt( $timestamp );
		$this->assertGreaterThan( \time(), $timestamp );
		if ( 0 === $attempt ) {
			$this->assertLessThanOrEqual( \time() + 60, $timestamp );
		}
	}

	private function assert_paid_once( \WC_Order $order ): void {
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( self::TRADE, $fresh->get_transaction_id() );
		$this->assertSame( [ self::TRADE . ':SUCCEEDED' ], ( new MetaKeys( $fresh ) )->get_processed_status() );
		$notes         = \wc_get_order_notes( [ 'order_id' => $order->get_id() ] );
		$payment_notes = \array_filter( $notes, static fn ( object $note ): bool => \str_contains( $note->content, '付款狀態' ) );
		$this->assertCount( 1, $payment_notes );
	}
}
