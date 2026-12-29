<?php
/** 訂單已取消、已入帳或已退款後才收到款項：PAYUNi、藍新、PayNow、黑貓PAY、SHOPLINE 都用同一套規則（HPOS 開、關各跑一次；綠界見 EcpayLatePaymentTest） */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Http\MpgCallback;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Services\MpgRedirectGateway;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\TradeInfoCrypto;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowCallback;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\PendingManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Http\PayuniCallback;
use J7\PowerCheckout\Domains\Payment\Payuni\Services\PayuniUppGateway;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniCrypto;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http\UniQueryTradeClient;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\ReconcileJob as UniEmbedReconcileJob;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\StatusManager as UniEmbedStatusManager;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Shared\Helpers\PayuniUniEmbedMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentReconcileJob;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Http\WebHook;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Managers\SlpReconcileJob;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\RedirectGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Helpers\EmbeddedReference;
use J7\PowerCheckout\Domains\Payment\TcatPay\Http\TcatPayApiClient;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\TcatPayReconcileJob;
use J7\PowerCheckout\Domains\Payment\TcatPay\Services\TcatPayGateway;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayChecksum;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\Payment\Doubles\SlpEmbeddedTestTrait;
use Tests\Integration\Payment\Doubles\TcatPayTestTrait;
use Tests\Integration\TestCase;

/**
 * @group integration
 * @group payment
 */
final class LatePaymentRulesTest extends TestCase {

	use PendingPaymentTestTrait;
	use OrderStorageTestTrait;
	use TcatPayTestTrait;
	use SlpEmbeddedTestTrait;

	private const PAYUNI_KEY = '12345678901234567890123456789012';
	private const PAYUNI_IV  = '1234567890123456';
	private const PAYUNI_MER = 'TEST_MER';
	private const MPG_KEY    = 'Vh2Br0kFGSGHA9zXFDJuf9KIVgVxX1pn';
	private const MPG_IV     = 'IZGViXjMd2gWMtsR';
	private const MPG_MER    = 'MS154450763';
	private const PAYNOW_KEY = 'test_private_key_late';

	/** @var int 訂單編號每個測試不同，避免平台編號相同 */
	private static int $sequence = 0;

	/** @var array<int, string> 我方送出的付款編號（第一次、第二次付款） */
	private array $refs = [];

	/** @var int 黑貓PAY 平台查到的金額 */
	private int $platform_amount = 1000;

	/** @var string|false */
	private string|false $original_api_mode = false;

	protected function configure_dependencies(): void {
		$this->original_api_mode = \getenv( 'API_MODE' );
		\putenv( 'API_MODE=mock' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		\add_filter( 'query', [ __CLASS__, 'keep_test_transaction' ] );
		$payuni = [
			'enabled'     => 'yes',
			'mode'        => 'test',
			'merchant_id' => self::PAYUNI_MER,
			'hash_key'    => self::PAYUNI_KEY,
			'hash_iv'     => self::PAYUNI_IV,
		];
		foreach ( [ PayuniUppGateway::ID, PayuniUniEmbedGateway::ID, PayuniSubscriptionGateway::ID ] as $id ) {
			ProviderUtils::update_option( $id, $payuni );
		}
		ProviderUtils::update_option(
			MpgRedirectGateway::ID,
			[
				'enabled'    => 'yes',
				'mode'       => 'test',
				'merchantId' => self::MPG_MER,
				'hashKey'    => self::MPG_KEY,
				'hashIv'     => self::MPG_IV,
			]
		);
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'public_key'  => 'test_public_key',
				'private_key' => self::PAYNOW_KEY,
			]
		);
		$this->setup_slp_embedded( true );
		$this->setup_tcat_pay();
		$this->fake_tcat_cmd(
			TcatPayApiClient::CMD_COCS_ORDER_QUERY,
			fn( array $body ): array => $this->tcat_fixture( 'cocs_order_query_authorized', (string) $body['cust_order_no'], [ 'order_amount' => $this->platform_amount ] )
		);
	}

	/** 退款流程會開始／提交資料庫交易；改用還原點，測試結束後照樣還原 */
	public static function keep_test_transaction( string $query ): string {
		return match ( $query ) {
			'START TRANSACTION' => 'SAVEPOINT pc_late_rules',
			'COMMIT'            => 'RELEASE SAVEPOINT pc_late_rules',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT pc_late_rules',
			default             => $query,
		};
	}

	public function tear_down(): void {
		\remove_filter( 'query', [ __CLASS__, 'keep_test_transaction' ] );
		$this->reset_tcat_pay_http();
		$this->reset_slp_embedded_http();
		\remove_all_filters( 'paynow_mock_retrieve_payment_intent_response' );
		\remove_all_filters( UniQueryTradeClient::FILTER_MOCK_RESPONSE );
		\delete_option( 'power_checkout_slp_reconcile_enabled' );
		\putenv( false === $this->original_api_mode ? 'API_MODE' : "API_MODE={$this->original_api_mode}" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		foreach ( \array_keys( self::gateways() ) as $id ) {
			\delete_option( ProviderUtils::get_option_name( $id ) );
		}
		parent::tear_down();
	}

	/** @return array<string, string> */
	private static function gateways(): array {
		return [
			PayuniUppGateway::ID          => 'PAYUNi 跳轉付款',
			PayuniSubscriptionGateway::ID => 'PAYUNi 定期定額首期',
			MpgRedirectGateway::ID        => '藍新 MPG',
			PaynowGateway::ID             => 'PayNow',
			TcatPayGateway::ID            => '黑貓PAY',
			PayuniUniEmbedGateway::ID     => 'PAYUNi 站內付',
			RedirectGateway::ID           => 'SHOPLINE 跳轉付款',
			EmbeddedGateway::ID           => 'SHOPLINE 站內付',
		];
	}

	/** @return array<string, array{string, bool}> 金流 × 訂單儲存方式 */
	public static function provide_gateways(): array {
		$data = [];
		foreach ( self::gateways() as $id => $label ) {
			$data[ "{$label} HPOS 開" ] = [ $id, true ];
			$data[ "{$label} HPOS 關" ] = [ $id, false ];
		}
		return $data;
	}

	/** @return array<string, array{string, bool, string}> 金流 × 訂單儲存方式 × 寫入失敗的方式 */
	public static function provide_failures(): array {
		$data = [];
		foreach ( self::provide_gateways() as $label => [ $id, $hpos ] ) {
			foreach ( [ 'once', 'always', 'exception' ] as $mode ) {
				$data[ "{$label} {$mode}" ] = [ $id, $hpos, $mode ];
			}
		}
		return $data;
	}

	// region 建立訂單與付款通知

	private function create_order( string $gateway, bool $hpos ): \WC_Order {
		$this->use_storage( $hpos );
		$this->platform_amount = 1000;
		$order                 = $this->create_pending_order( $gateway );
		$id                    = $order->get_id();
		$n                     = ++self::$sequence;
		$this->refs            = [ "PC{$id}A{$n}", "PC{$id}B{$n}" ];
		switch ( $gateway ) {
			case PayuniUppGateway::ID:
			case PayuniSubscriptionGateway::ID:
				$this->refs = [ "PCU{$id}_1{$n}", "PCU{$id}_2{$n}" ];
				foreach ( $this->refs as $ref ) {
					( new PayuniMetaKeys( $order ) )->start_payment_attempt( $ref );
				}
				if ( PayuniSubscriptionGateway::ID === $gateway ) {
					$order->update_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING, 'yes' );
					$order->save();
				}
				break;
			case PayuniUniEmbedGateway::ID:
				( new PayuniUniEmbedMetaKeys( $order ) )->update_trade_no( $this->refs[0] );
				break;
			case MpgRedirectGateway::ID:
				foreach ( $this->refs as $ref ) {
					( new MpgMetaKeys( $order ) )->start_payment_attempt( $ref );
				}
				break;
			case PaynowGateway::ID:
				( new PaynowMetaKeys( $order ) )->update_payment_intent_id( $this->refs[0] );
				( new PaynowMetaKeys( $order ) )->add_payment_intent_history( $this->refs[1] );
				break;
			case TcatPayGateway::ID:
				$meta = new TcatPayMetaKeys( $order );
				$meta->update_method( 'credit' );
				foreach ( \array_reverse( $this->refs ) as $ref ) {
					$meta->start_attempt( $ref, 1000 );
				}
				$meta->update_payment_url( 'https://test.4128888card.com.tw/x' );
				break;
			case RedirectGateway::ID:
				( new MetaKeys( $order ) )->update_identity( "se_late_{$id}" );
				break;
			case EmbeddedGateway::ID:
				$this->refs = [ EmbeddedReference::next( $order ), EmbeddedReference::next( $order ) ];
				( new MetaKeys( $order ) )->update_payment_identity( $this->txn( $gateway, 0 ) );
				break;
		}
		$this->assert_stored( $order, $hpos );
		return $this->reload( $order );
	}

	/** 平台交易編號（黑貓PAY 沒有另外的編號，用我方付款編號） */
	private function txn( string $gateway, int $index = 0 ): string {
		return TcatPayGateway::ID === $gateway ? $this->refs[ $index ] : 'TXN' . \md5( $this->refs[ $index ] );
	}

	/** 平台送來付款成功通知 */
	private function notify( \WC_Order $order, string $gateway, int $amount = 1000, int $index = 0 ): void {
		$ref = $this->refs[ $index ];
		$txn = $this->txn( $gateway, $index );
		switch ( $gateway ) {
			case PayuniUppGateway::ID:
			case PayuniSubscriptionGateway::ID:
				$this->notify_payuni( $ref, $txn, $amount );
				break;
			case PayuniUniEmbedGateway::ID:
				$payload = [
					'Status'      => 'SUCCESS',
					'MerID'       => self::PAYUNI_MER,
					'MerTradeNo'  => $ref,
					'TradeNo'     => $txn,
					'TradeAmt'    => (string) $amount,
					'TradeStatus' => '1',
					'PaymentType' => '1',
					'Gateway'     => '9',
				];
				try {
					( new UniEmbedStatusManager( $payload, $this->reload( $order ) ) )->update_order_status();
				} catch ( \RuntimeException $e ) {
					$this->assertStringContainsString( '寫', $e->getMessage(), '只有沒寫進資料庫才會丟出，由通知端接住' );
				}
				break;
			case MpgRedirectGateway::ID:
				$this->notify_mpg( $ref, $txn, $amount );
				break;
			case PaynowGateway::ID:
				$body    = (string) \wp_json_encode(
					[
						'Status'          => 'Success',
						'Amount'          => (string) $amount,
						'PaymentIntentId' => $ref,
						'PaymentType'     => 'CreditCard',
						'TransactionNo'   => $txn,
					]
				);
				$request = new \WP_REST_Request( 'POST', '/power-checkout/paynow/notify' );
				$request->set_header( 'X-Payment-Center-Hmac-Sha256', \strtoupper( \hash_hmac( 'sha256', $body, self::PAYNOW_KEY ) ) );
				$request->set_body( $body );
				PaynowCallback::instance()->post_notify_callback( $request );
				break;
			case TcatPayGateway::ID:
				$this->platform_amount = $amount;
				foreach ( [ 'pc_tcat_pay_apn_', 'pc_tcat_pay_query_' ] as $key ) {
					\delete_transient( $key . $order->get_id() );
				}
				$this->post_tcat_apn( $this->tcat_apn_payload( $ref, 'B', false, $amount ) );
				break;
			default:
				$this->notify_slp( $order, $gateway, $ref, $txn, $amount );
		}
	}

	/** @param array<string, mixed> $extra 其他欄位 */
	private function notify_payuni( string $ref, string $txn, int $amount, array $extra = [] ): void {
		$crypto  = new PayuniCrypto( self::PAYUNI_KEY, self::PAYUNI_IV );
		$encrypt = $crypto->encrypt(
			[
				'Status'      => 'SUCCESS',
				'MerID'       => self::PAYUNI_MER,
				'MerTradeNo'  => $ref,
				'TradeNo'     => $txn,
				'TradeAmt'    => (string) $amount,
				'TradeStatus' => '1',
				'PaymentType' => '1',
				...$extra,
			]
		);
		$request = new \WP_REST_Request( 'POST', '/power-checkout/payuni/upp/notify' );
		$request->set_body_params(
			[
				'Status'      => 'SUCCESS',
				'MerID'       => self::PAYUNI_MER,
				'Version'     => '2.0',
				'EncryptInfo' => $encrypt,
				'HashInfo'    => $crypto->hash_info( $encrypt ),
			]
		);
		PayuniCallback::instance()->post_upp_notify_callback( $request );
	}

	/** @param array<string, mixed> $extra 其他欄位 */
	private function notify_mpg( string $ref, string $txn, int $amount, array $extra = [] ): void {
		$crypto              = new TradeInfoCrypto( self::MPG_KEY, self::MPG_IV );
		$result              = [
			'MerchantID'      => self::MPG_MER,
			'MerchantOrderNo' => $ref,
			'TradeNo'         => $txn,
			'Amt'             => $amount,
			'PaymentType'     => 'CREDIT',
			'RespondCode'     => '00',
			'PayTime'         => '2026-12-29 10:00:00',
			...$extra,
		];
		$result['CheckCode'] = $crypto->generate_check_code( $result );
		$info                = $crypto->encrypt(
			(string) \wp_json_encode(
				[
					'Status'  => 'SUCCESS',
					'Message' => '授權成功',
					'Result'  => $result,
				]
			)
		);
		$request             = new \WP_REST_Request( 'POST', '/power-checkout/newebpay/mpg/notify' );
		$request->set_body_params(
			[
				'Status'     => 'SUCCESS',
				'MerchantID' => self::MPG_MER,
				'Version'    => '2.0',
				'TradeInfo'  => $info,
				'TradeSha'   => $crypto->generate_trade_sha( $info ),
			]
		);
		MpgCallback::instance()->post_mpg_notify_callback( $request );
	}

	private function notify_slp( \WC_Order $order, string $gateway, string $ref, string $txn, int $amount ): void {
		$is_redirect = RedirectGateway::ID === $gateway;
		$payment     = $this->slp_payment_payload( $txn, $is_redirect ? "RL{$ref}" : $ref, 'SUCCEEDED', $amount * 100 );
		if ( $is_redirect ) {
			$payment['sessionId'] = "se_late_{$order->get_id()}";
		}
		$body    = (string) \wp_json_encode(
			[
				'id'      => 'EVENT_' . \md5( $txn ),
				'type'    => 'trade.succeeded',
				'created' => \time(),
				'data'    => $payment,
			]
		);
		$time    = (string) ( \time() * 1000 );
		$request = new \WP_REST_Request( 'POST', '/power-checkout/slp/webhook' );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_header( 'timestamp', $time );
		$request->set_header( 'sign', \hash_hmac( 'sha256', "{$time}.{$body}", self::$slp_sign_key ) );
		$request->set_body( $body );
		WebHook::instance()->post_webhook_callback( $request );
	}

	private function status( \WC_Order $order ): string {
		return $this->reload( $order )->get_status();
	}

	/** 含這筆交易編號、請商家處理的備註 */
	private function warnings( \WC_Order $order, string $gateway, int $index = 0 ): array {
		return \array_values(
			\array_filter(
				\array_map( static fn( $note ): string => (string) $note->content, \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) ),
				fn( string $note ): bool => \str_contains( $note, $this->txn( $gateway, $index ) ) && \str_contains( $note, '請' )
			)
		);
	}

	// endregion

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_逾時自動取消後收到款項_入帳一次( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->notify( $order, $gateway );
				$this->notify( $order, $gateway );
				$this->notify( $order, $gateway );
			}
		);
		$fresh   = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( $this->txn( $gateway ), $fresh->get_transaction_id() );
		$this->assertNotNull( $fresh->get_date_paid() );
		$this->assertSame( '', (string) $fresh->get_meta( '_pc_timeout_cancelled' ), '離開已取消就清掉標記' );
		$this->assert_settled_once( $watched, 'cancelled' );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/**
	 * 入帳後商家自己再取消：重送同一筆不可復活
	 *
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_入帳後商家再取消_重送不復活( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$this->notify( $order, $gateway );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->notify( $order, $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ), '已經入帳過的同一筆，不是新的款項' );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_客人或商家取消_維持已取消並只留一則備註( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->assert_stays_cancelled( $order, $gateway );
	}

	/**
	 * 更新前就逾時取消的訂單沒有標記，分不出原因
	 *
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_更新前取消的舊訂單_維持已取消( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$fresh = $this->reload( $order );
		$fresh->delete_meta_data( '_pc_timeout_cancelled' );
		$fresh->save();
		$this->assert_stays_cancelled( $order, $gateway );
	}

	private function assert_stays_cancelled( \WC_Order $order, string $gateway ): void {
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->notify( $order, $gateway );
				$this->notify( $order, $gateway );
				$this->notify( $order, $gateway );
			}
		);
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( [], $watched['changes'] );
		$this->assertSame( [], $watched['mails'] );
		$this->assertSame( 10, $watched['stock'] );
		$notes = $this->warnings( $order, $gateway );
		$this->assertCount( 1, $notes, \implode( "\n", $notes ) );
		$this->assertMatchesRegularExpression( '/1,?000/', $notes[0], '寫明金額' );
		$this->assertStringContainsString( '信用卡', $notes[0], '寫明付款方式' );
		$this->assertStringContainsString( '退款', $notes[0], '寫明怎麼退款' );
	}

	/**
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_逾時取消後收到金額不符的款項_不入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->notify( $order, $gateway, 900 );
				$this->notify( $order, $gateway, 900 );
			}
		);
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( [], $watched['changes'] );
		$this->assertSame( 10, $watched['stock'] );
		$notes = \array_filter( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), static fn( $note ): bool => \str_contains( $note->content, '900' ) );
		$this->assertCount( 1, $notes );
	}

	/**
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_逾時取消入帳後又收到第二筆_不重複入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$this->notify( $order, $gateway );
		$this->assertSame( 'processing', $this->status( $order ) );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->notify( $order, $gateway, 1000, 1 );
				$this->notify( $order, $gateway, 1000, 1 );
			}
		);
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( $this->txn( $gateway ), $this->reload( $order )->get_transaction_id(), '退款要對到第一筆' );
		$this->assertSame( [], $watched['changes'] );
		$this->assertSame( [], $watched['mails'] );
		$this->assertCount( 1, $this->warnings( $order, $gateway, 1 ) );
	}

	/** @return array<string, array{string, bool, int}> 金流 × 訂單儲存方式 × 退款金額 */
	public static function provide_refunds(): array {
		$data = [];
		foreach ( self::provide_gateways() as $label => [ $id, $hpos ] ) {
			$data[ "{$label} 部分退款" ] = [ $id, $hpos, 300 ];
			$data[ "{$label} 全額退款" ] = [ $id, $hpos, 1000 ];
		}
		return $data;
	}

	/**
	 * 訂單已經退過款（全額退款後狀態不是已取消）
	 *
	 * @group security
	 * @dataProvider provide_refunds
	 */
	public function test_已退款的訂單_不入帳( string $gateway, bool $hpos, int $amount ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$refund = \wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => $amount,
			]
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		$status = $this->status( $order );
		$this->assertSame( 1000 === $amount ? 'refunded' : 'cancelled', $status );
		$this->notify( $order, $gateway );
		$this->notify( $order, $gateway );
		$this->assertSame( $status, $this->status( $order ) );
		$this->assertSame( (float) $amount, (float) $this->reload( $order )->get_total_refunded() );
		$this->assertCount( 1, $this->warnings( $order, $gateway ) );
	}

	/**
	 * 「處理中」沒寫進資料庫：不可當成已處理，下一次收到同一筆時補完
	 *
	 * @group error
	 * @dataProvider provide_failures
	 */
	public function test_逾時取消入帳沒寫進資料庫_下次補完( string $gateway, bool $hpos, string $mode ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway, $mode ): void {
				$this->with_failing_save( $mode, 'processing', fn() => $this->notify( $order, $gateway ) );
				$this->assertSame( 'cancelled', $this->status( $order ) );
				$this->notify( $order, $gateway );
				$this->notify( $order, $gateway );
			}
		);
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( $this->txn( $gateway ), $this->reload( $order )->get_transaction_id() );
		$this->assert_settled_once( $watched, 'cancelled' );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/**
	 * 一般付款也要確認寫進資料庫
	 *
	 * @group error
	 * @dataProvider provide_failures
	 */
	public function test_一般付款沒寫進資料庫_下次補完( string $gateway, bool $hpos, string $mode ): void {
		$order   = $this->create_order( $gateway, $hpos );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway, $mode ): void {
				$this->with_failing_save( $mode, 'processing', fn() => $this->notify( $order, $gateway ) );
				$this->assertSame( 'pending', $this->status( $order ) );
				$this->notify( $order, $gateway );
				$this->notify( $order, $gateway );
			}
		);
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assert_settled_once( $watched, 'pending' );
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_一般付款_入帳一次( string $gateway, bool $hpos ): void {
		$order   = $this->create_order( $gateway, $hpos );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->notify( $order, $gateway );
				$this->notify( $order, $gateway );
			}
		);
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assert_settled_once( $watched, 'pending' );
	}

	// region 返回頁面與背景查詢

	/** 平台查詢改回「已付款」，內容和付款通知相同 */
	private function fake_platform_paid( \WC_Order $order, string $gateway ): void {
		$ref = $this->refs[0];
		$txn = $this->txn( $gateway );
		if ( \in_array( $gateway, [ RedirectGateway::ID, EmbeddedGateway::ID ], true ) ) {
			$session = "se_late_{$order->get_id()}";
			$payment = $this->slp_payment_payload( $txn, RedirectGateway::ID === $gateway ? "RL{$ref}" : $ref );
			if ( RedirectGateway::ID === $gateway ) {
				$payment['sessionId'] = $session;
			}
			$this->fake_slp_http( '/trade/payment/get', $this->slp_json_response( $payment ) );
			$this->fake_slp_http(
				'/trade/sessions/query',
				$this->slp_json_response(
					[
						'sessionId'      => $session,
						'referenceId'    => (string) $order->get_id(),
						'status'         => 'SUCCEEDED',
						'sessionUrl'     => 'https://example.org/sandbox',
						'createTime'     => \time() * 1000,
						'amount'         => [
							'currency' => 'TWD',
							'value'    => 100000,
						],
						'paymentDetails' => [
							[
								'tradeOrderId'       => $txn,
								'paymentStatus'      => 'SUCCEEDED',
								'paymentSuccessTime' => \time() * 1000,
								'paymentMethod'      => 'CreditCard',
							],
						],
					]
				)
			);
		} elseif ( PaynowGateway::ID === $gateway ) {
			\add_filter(
				'paynow_mock_retrieve_payment_intent_response',
				static fn(): array => [
					'status' => 200,
					'type'   => 'success',
					'result' => [
						'id'      => $ref,
						'status'  => 'success',
						'amount'  => 1000,
						'payment' => [
							'paymentMethod' => 'CreditCard',
							'transactionNo' => $txn,
						],
					],
				]
			);
		} elseif ( PayuniUniEmbedGateway::ID === $gateway ) {
			\add_filter(
				UniQueryTradeClient::FILTER_MOCK_RESPONSE,
				static fn(): array => [
					'Status'      => 'SUCCESS',
					'MerID'       => self::PAYUNI_MER,
					'MerTradeNo'  => $ref,
					'TradeNo'     => $txn,
					'TradeAmt'    => '1000',
					'TradeStatus' => '1',
					'PaymentType' => '1',
					'Gateway'     => '9',
					'DataSource'  => 'A',
				]
			);
		}
	}

	/** 顧客付完款回到訂單完成頁 */
	private function open_return_page( \WC_Order $order, string $gateway ): void {
		global $wp;
		$ref   = $this->refs[0];
		$class = [
			PayuniUppGateway::ID          => PayuniUppGateway::class,
			PayuniSubscriptionGateway::ID => PayuniSubscriptionGateway::class,
			TcatPayGateway::ID            => TcatPayGateway::class,
			RedirectGateway::ID           => RedirectGateway::class,
			EmbeddedGateway::ID           => EmbeddedGateway::class,
		][ $gateway ];

		$wp->query_vars['order-received'] = $order->get_id();
		$_GET                             = [ 'key' => $order->get_order_key() ];
		if ( RedirectGateway::ID === $gateway ) {
			$_GET['tradeOrderId'] = $this->txn( $gateway );
		} elseif ( TcatPayGateway::ID === $gateway ) {
			$query = [
				'ret'           => 'OK',
				'cust_order_no' => $ref,
				'order_amount'  => '1000',
				'send_time'     => '2026-12-29 10:00:00',
				'acquire_time'  => '2026-12-29 10:01:00',
				'auth_code'     => '123456',
				'card_no'       => '1864',
			];
			$_GET += [
				...$query,
				'chk' => TcatPayChecksum::cocs_chk_success( self::$tcat_hash_base, $query ),
			];
		} elseif ( EmbeddedGateway::ID !== $gateway ) {
			$crypto  = new PayuniCrypto( self::PAYUNI_KEY, self::PAYUNI_IV );
			$encrypt = $crypto->encrypt(
				[
					'Status'      => 'SUCCESS',
					'MerID'       => self::PAYUNI_MER,
					'MerTradeNo'  => $ref,
					'TradeNo'     => $this->txn( $gateway ),
					'TradeAmt'    => '1000',
					'TradeStatus' => '1',
					'PaymentType' => '1',
				]
			);
			$_POST   = [
				'Status'      => 'SUCCESS',
				'MerID'       => self::PAYUNI_MER,
				'Version'     => '2.0',
				'EncryptInfo' => $encrypt,
				'HashInfo'    => $crypto->hash_info( $encrypt ),
			];
		}
		try {
			( new $class() )->before_page_render();
		} finally {
			unset( $wp->query_vars['order-received'] );
			$_GET  = [];
			$_POST = [];
		}
	}

	/** @return array<string, array{string, bool}> 返回頁面會帶回或查詢付款結果的金流 */
	public static function provide_return_gateways(): array {
		return \array_filter( self::provide_gateways(), static fn( array $row ): bool => ! \in_array( $row[0], [ MpgRedirectGateway::ID, PaynowGateway::ID, PayuniUniEmbedGateway::ID ], true ) );
	}

	/**
	 * @group happy
	 * @dataProvider provide_return_gateways
	 */
	public function test_逾時取消後客人才回到訂單完成頁_入帳一次( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$this->fake_platform_paid( $order, $gateway );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->open_return_page( $order, $gateway );
				$this->open_return_page( $order, $gateway );
				$this->notify( $order, $gateway );
			}
		);
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assert_settled_once( $watched, 'cancelled' );
	}

	/**
	 * @group edge
	 * @dataProvider provide_return_gateways
	 */
	public function test_客人或商家取消後回到訂單完成頁_維持已取消( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->fake_platform_paid( $order, $gateway );
		$this->open_return_page( $order, $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->notify( $order, $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertCount( 1, $this->warnings( $order, $gateway ) );
	}

	/** 執行背景查詢 */
	private function run_background( \WC_Order $order, string $gateway ): void {
		match ( $gateway ) {
			TcatPayGateway::ID        => \do_action( TcatPayReconcileJob::HOOK, $order->get_id() ),
			PaynowGateway::ID         => \do_action( PendingPaymentReconcileJob::HOOK, $order->get_id() ),
			PayuniUniEmbedGateway::ID => UniEmbedReconcileJob::run( $order->get_id() ),
			RedirectGateway::ID       => SlpReconcileJob::run( $order->get_id(), "se_late_{$order->get_id()}", 0 ),
			default                   => SlpReconcileJob::run( $order->get_id(), $this->txn( $gateway ), 0 ),
		};
	}

	/** 記下已送出、結果未定，背景查詢才會查 */
	private function mark_submitted( \WC_Order $order, string $gateway ): void {
		\update_option( 'power_checkout_slp_reconcile_enabled', 'yes' );
		if ( PaynowGateway::ID === $gateway ) {
			PendingManager::submit( $this->reload( $order ) );
		} elseif ( PayuniUniEmbedGateway::ID === $gateway ) {
			( new PayuniUniEmbedMetaKeys( $order ) )->update_attempts(
				[
					[
						'no'       => $this->refs[0],
						'token_id' => 'T1',
						'token_at' => \time() - 60,
						'sent_at'  => \time() - 30,
						'amount'   => 1000,
						'state'    => 'sent',
						'mer_id'   => self::PAYUNI_MER,
						'mode'     => 'test',
					],
				]
			);
		}
	}

	/** @return array<string, array{string, bool}> 有背景查詢的金流 */
	public static function provide_background_gateways(): array {
		return \array_filter( self::provide_gateways(), static fn( array $row ): bool => ! \in_array( $row[0], [ PayuniUppGateway::ID, PayuniSubscriptionGateway::ID, MpgRedirectGateway::ID ], true ) );
	}

	/**
	 * @group happy
	 * @dataProvider provide_background_gateways
	 */
	public function test_逾時取消後背景查到已付款_入帳一次( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->mark_submitted( $order, $gateway );
		$this->cancel_by_timeout( $order );
		$this->fake_platform_paid( $order, $gateway );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->run_background( $order, $gateway );
				$this->run_background( $order, $gateway );
				$this->notify( $order, $gateway );
			}
		);
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assert_settled_once( $watched, 'cancelled' );
	}

	/**
	 * @group edge
	 * @dataProvider provide_background_gateways
	 */
	public function test_客人或商家取消後背景查詢_維持已取消( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->mark_submitted( $order, $gateway );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->fake_platform_paid( $order, $gateway );
		$this->run_background( $order, $gateway );
		$this->run_background( $order, $gateway );
		$this->notify( $order, $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertCount( 1, $this->warnings( $order, $gateway ) );
	}

	// endregion

	// region 藍新 MPG

	/** @group happy */
	public function test_藍新_信用卡備註分清楚取消授權與退款(): void {
		$order = $this->create_order( MpgRedirectGateway::ID, true );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->notify( $order, MpgRedirectGateway::ID );
		$note = $this->warnings( $order, MpgRedirectGateway::ID )[0] ?? '';
		$this->assertStringContainsString( '剛授權還沒請款的會改成取消授權（只能整筆），已請款的才是退款', $note );
		$fresh = $this->reload( $order );
		$this->assertSame( 'CREDIT', ( new MpgMetaKeys( $fresh ) )->get_payment_detail()['PaymentType'] ?? '', '存下付款資料才能在訂單頁取消授權或退款' );
		$this->assertSame( $this->txn( MpgRedirectGateway::ID ), $fresh->get_transaction_id() );
	}

	/** @group happy */
	public function test_藍新_ATM備註不提取消授權_請到後台退款(): void {
		$order = $this->create_order( MpgRedirectGateway::ID, true );
		$this->reload( $order )->update_status( 'cancelled' );
		$this->notify_mpg(
			$this->refs[0],
			$this->txn( MpgRedirectGateway::ID ),
			1000,
			[
				'PaymentType' => 'VACC',
				'RespondCode' => '',
			]
			);
		$note = $this->warnings( $order, MpgRedirectGateway::ID )[0] ?? '';
		$this->assertStringContainsString( '請到藍新後台處理', $note );
		$this->assertStringNotContainsString( '取消授權', $note );
	}

	/**
	 * ATM 取號 → 逾時取消 → 才繳費
	 *
	 * @group happy
	 * @dataProvider provide_storage
	 */
	public function test_藍新_ATM取號後逾時取消再繳費_入帳( bool $hpos ): void {
		$order = $this->create_order( MpgRedirectGateway::ID, $hpos );
		$code  = [
			'PaymentType' => 'VACC',
			'RespondCode' => '',
			'BankCode'    => '017',
			'CodeNo'      => '1234567890',
			'ExpireDate'  => '2020-01-01',
			'ExpireTime'  => '23:59:59',
			'PayTime'     => '',
		];
		$this->notify_mpg( $this->refs[0], $this->txn( MpgRedirectGateway::ID ), 1000, $code );
		$this->assertSame( 'pending', $this->status( $order ), '取號仍是等待繳費' );
		$this->assertSame( '1234567890', ( new MpgMetaKeys( $this->reload( $order ) ) )->get_payment_info()['CodeNo'] ?? '' );
		$this->cancel_by_timeout( $order );
		$this->notify_mpg( $this->refs[0], $this->txn( MpgRedirectGateway::ID ), 1000, $code );
		$this->assertSame( 'cancelled', $this->status( $order ), '重送的取號通知不是付款' );
		$paid = [
			...$code,
			'PayTime' => '2026-12-29 10:00:00',
		];
		$this->notify_mpg( $this->refs[0], $this->txn( MpgRedirectGateway::ID ), 1000, $paid );
		$this->notify_mpg( $this->refs[0], $this->txn( MpgRedirectGateway::ID ), 1000, $paid );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	// endregion

	/**
	 * 綠界舊版的標記名稱仍要認得（更新前逾時取消、更新後才收到款項）
	 *
	 * @group edge
	 */
	public function test_舊名稱的逾時取消標記仍有效(): void {
		$order = $this->create_order( PayuniUppGateway::ID, true );
		$this->reload( $order )->update_status( 'cancelled' );
		$fresh = $this->reload( $order );
		$fresh->update_meta_data( '_pc_ecpay_timeout_cancelled', 'yes' );
		$fresh->save();
		$this->notify( $order, PayuniUppGateway::ID );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( '', (string) $this->reload( $order )->get_meta( '_pc_ecpay_timeout_cancelled' ) );
	}

	/** @group security */
	public function test_和本外掛無關的訂單_不寫入任何標記(): void {
		$this->use_storage( true );
		$order = $this->create_pending_order( 'bacs' );
		$this->cancel_by_timeout( $order );
		$this->assertFalse( $this->reload( $order )->meta_exists( '_pc_timeout_cancelled' ) );
	}

	/**
	 * 顧客付款期間改選了別家、訂單又逾時取消：實際收款的金流入帳並改回付款方式
	 *
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_改選別家後逾時取消_實際收款的金流入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'cheque' );
		$fresh->save();
		$this->cancel_by_timeout( $order );
		$this->notify( $order, $gateway );
		$fresh = $this->reload( $order );
		$this->assertSame( 'processing', $fresh->get_status() );
		$this->assertSame( $gateway, $fresh->get_payment_method(), '付款方式改回實際收款的，退款才會走對' );
	}
}
