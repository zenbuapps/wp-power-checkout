<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Http\AioCallback;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Managers\CreditRefundRouter;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Services\AioRedirectGateway;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\CheckMacValueService;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayPaymentType;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Http\EcpgCallback;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * 綠界（跳轉付款、站內付）：已入帳後重送通知不改訂單狀態；訂單取消後款項才到，維持已取消並留備註
 *
 * @group integration
 * @group payment
 * @group ecpay
 * @group ecpg
 */
final class EcpayLatePaymentTest extends TestCase {
	use OrderStorageTestTrait;
	use PendingPaymentTestTrait;

	private const HASH_KEY = 'pwFHCqoQZGmho4w6';

	private const HASH_IV = 'EkRm7iFT261dpevs';

	/** @var int 每張訂單用不同的付款編號 */
	private static int $sequence = 1000;

	private string $first = '';

	private string $second = '';

	private const HANDLED_META = '_pc_ecpay_handled_trade_nos';

	/** @var string|false 原本的 API_MODE */
	private string|false $original_api_mode = false;

	protected function configure_dependencies(): void {
		\add_filter( 'query', [ __CLASS__, 'keep_test_transaction' ] );
		// 其他測試會把 API_MODE 改掉或清掉，這裡固定用模擬模式，才不會真的送出退款
		$this->original_api_mode = \getenv( 'API_MODE' );
		\putenv( 'API_MODE=mock' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		CreditRefundRouter::forget();
		foreach ( [ AioRedirectGateway::ID, EcpgGateway::ID ] as $id ) {
			ProviderUtils::update_option(
				$id,
				[
					'enabled'    => 'yes',
					'mode'       => 'test',
					'merchantId' => '3002607',
					'hashKey'    => self::HASH_KEY,
					'hashIv'     => self::HASH_IV,
				]
			);
		}
		EcpgSettingsDTO::reset();
	}

	/** 退款流程會開始／提交資料庫交易，訂單與退款會留到下一輪測試；改用還原點，測試結束後照樣還原 */
	public static function keep_test_transaction( string $query ): string {
		return match ( $query ) {
			'START TRANSACTION' => 'SAVEPOINT pc_late_payment',
			'COMMIT'            => 'RELEASE SAVEPOINT pc_late_payment',
			'ROLLBACK'          => 'ROLLBACK TO SAVEPOINT pc_late_payment',
			default             => $query,
		};
	}

	public function tear_down(): void {
		\remove_filter( 'query', [ __CLASS__, 'keep_test_transaction' ] );
		\remove_all_filters( 'pre_http_request' );
		\putenv( false === $this->original_api_mode ? 'API_MODE' : "API_MODE={$this->original_api_mode}" ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv
		CreditRefundRouter::forget();
		foreach ( [ AioRedirectGateway::ID, EcpgGateway::ID ] as $id ) {
			\delete_option( ProviderUtils::get_option_name( $id ) );
		}
		EcpgSettingsDTO::reset();
		parent::tear_down();
	}

	/** @return array<string, array{string, bool}> 金流 × 訂單儲存方式 */
	public static function provide_gateways(): array {
		return [
			'跳轉付款 HPOS 開' => [ AioRedirectGateway::ID, true ],
			'跳轉付款 HPOS 關' => [ AioRedirectGateway::ID, false ],
			'站內付 HPOS 開'  => [ EcpgGateway::ID, true ],
			'站內付 HPOS 關'  => [ EcpgGateway::ID, false ],
		];
	}

	private function create_order( string $gateway, bool $hpos ): \WC_Order {
		$this->use_storage( $hpos );
		$this->first  = 'ECLATE' . ( ++self::$sequence );
		$this->second = 'ECLATE' . ( ++self::$sequence );
		$order        = $this->create_pending_order( $gateway );
		$meta         = new EcpayMetaKeys( $order );
		$meta->start_trade_attempt( $this->first );
		$meta->start_trade_attempt( $this->second );
		$meta->settle_trade_no( $this->first );
		$this->assert_stored( $order, $hpos );
		return $this->reload( $order );
	}

	/** 綠界 TradeNo */
	private function txn( string $trade_no ): string {
		return '26122900' . \substr( $trade_no, -4 );
	}

	/** 綠界送來付款結果，並確認回覆內容：只有收款結果沒寫進資料庫時才不是 1|OK，否則綠界會一直重送 */
	private function notify( string $gateway, string $trade_no = '', string $type = 'Credit_CreditCard', int $rtn_code = 1, int $amount = 1000, bool $is_saved = true ): void {
		$trade_no = '' !== $trade_no ? $trade_no : $this->first;
		$info     = [
			'MerchantTradeNo' => $trade_no,
			'TradeNo'         => $this->txn( $trade_no ),
			'TradeAmt'        => $amount,
			'PaymentType'     => $type,
			'TradeStatus'     => 1 === $rtn_code ? '1' : '0',
		];
		if ( AioRedirectGateway::ID === $gateway ) {
			$params                  = \array_map(
				'strval',
				[
					'MerchantID' => '3002607',
					'RtnCode'    => $rtn_code,
					'RtnMsg'     => 'msg',
				] + \array_diff_key( $info, [ 'TradeStatus' => 0 ] )
			);
			$params['CheckMacValue'] = CheckMacValueService::get_check_value( $params, self::HASH_KEY, self::HASH_IV, 'sha256' );
			$request                 = new \WP_REST_Request( 'POST', '/power-checkout/ecpay/aio/return' );
			$request->set_body_params( $params );
			$response = AioCallback::instance()->post_aio_return_callback( $request );
		} else {
			$data    = [
				'MerchantID' => '3002607',
				'RtnCode'    => $rtn_code,
				'RtnMsg'     => 'msg',
				'OrderInfo'  => $info,
			];
			$request = new \WP_REST_Request( 'POST', '/power-checkout/ecpay/ecpg/return' );
			$request->set_body_params(
				[
					'MerchantID' => '3002607',
					'TransCode'  => 1,
					'TransMsg'   => 'Success',
					'Data'       => ( new AesCrypto( self::HASH_KEY, self::HASH_IV ) )->encrypt( $data ),
				]
			);
			$response = EcpgCallback::instance()->post_ecpg_return_callback( $request );
		}
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( $is_saved ? '1|OK' : '0|order not saved', $response->get_data() );
	}

	private function set_status( \WC_Order $order, string $status ): void {
		$this->reload( $order )->update_status( $status );
	}

	private function status( \WC_Order $order ): string {
		return $this->reload( $order )->get_status();
	}

	/** 舊版入帳的訂單沒有「已處理過的付款編號」 */
	private function forget_handled( \WC_Order $order ): void {
		$fresh = $this->reload( $order );
		$fresh->delete_meta_data( self::HANDLED_META );
		$fresh->save();
	}

	// ========== 已入帳後重送 ==========

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_入帳後商家改成保留_重送不改狀態也不留備註( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->assertSame( 'processing', $this->status( $order ), '第一次付款照舊入帳' );

		foreach ( [ 'on-hold', 'pending', 'cancelled' ] as $status ) {
			$this->set_status( $order, $status );
			$notes = $this->count_notes( $order, '' );
			$this->notify( $gateway );
			$this->notify( $gateway );
			$this->assertSame( $status, $this->status( $order ) );
			$this->assertSame( $notes, $this->count_notes( $order, '' ), "{$status}：重送不留備註" );
		}
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_舊版入帳的訂單_商家改成保留後重送不改狀態( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->forget_handled( $order );
		foreach ( [ 'on-hold', 'pending' ] as $status ) {
			$this->set_status( $order, $status );
			$this->notify( $gateway );
			$this->assertSame( $status, $this->status( $order ) );
		}
	}

	/**
	 * 舊版入帳的訂單收到第二筆付款後才開始有編號紀錄，第一筆重送仍要認得出來
	 *
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_舊版入帳的訂單_收到第二筆付款後_第一筆重送不改狀態( string $gateway, bool $hpos ): void {
		foreach ( [ 'processing', 'on-hold', 'cancelled' ] as $status ) {
			$order = $this->create_order( $gateway, $hpos );
			$this->notify( $gateway );
			$this->forget_handled( $order );
			$this->set_status( $order, $status );
			$this->notify( $gateway, $this->second );
			$this->assertSame( $status, $this->status( $order ) );
			$this->assertSame( 1, $this->count_notes( $order, '⚠️' ), "{$status}：第二筆留一次備註" );

			$this->set_status( $order, 'on-hold' );
			$notes = $this->count_notes( $order, '' );
			$this->notify( $gateway );
			$this->notify( $gateway, $this->second );
			$this->assertSame( 'on-hold', $this->status( $order ), "{$status}：第一筆重送不可改回處理中" );
			$this->assertSame( $notes, $this->count_notes( $order, '' ) );
			$this->assertSame( $this->txn( $this->first ), EcpayPaymentType::get_trade_no( $this->reload( $order ) ), '收款明細仍是第一筆' );
		}
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_舊版入帳的訂單_商家改回等待付款_重新付款照舊入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->forget_handled( $order );
		$this->set_status( $order, 'pending' );
		$this->notify( $gateway, $this->second );
		$this->assertSame( 'processing', $this->status( $order ) );

		$this->set_status( $order, 'on-hold' );
		$notes = $this->count_notes( $order, '' );
		$this->notify( $gateway );
		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->assertSame( $notes, $this->count_notes( $order, '' ) );
	}

	/**
	 * 舊版只留下失敗的付款明細：不算收過款，重新付款照舊入帳
	 *
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_舊版付款失敗的訂單_重新付款照舊入帳( string $gateway, bool $hpos ): void {
		foreach ( [ 'pending', 'on-hold' ] as $status ) {
			foreach ( [ 'first', 'second' ] as $retry ) {
				$order = $this->create_order( $gateway, $hpos );
				$this->notify( $gateway, $this->first, 'Credit_CreditCard', 10100058 );
				$this->forget_handled( $order );
				$this->set_status( $order, $status );
				$this->notify( $gateway, $this->{$retry} );
				$this->assertSame( 'processing', $this->status( $order ), $status );
				$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
			}
		}
	}

	/**
	 * WooCommerce 對只含虛擬可下載商品的訂單，在「處理中」不寫付款時間
	 *
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_虛擬可下載商品訂單_新舊版入帳都不因重送改狀態( string $gateway, bool $hpos ): void {
		$order   = $this->create_order( $gateway, $hpos );
		$item    = \current( $order->get_items() );
		$product = \wc_get_product( $item->get_product_id() );
		$product->set_downloadable( true );
		$product->save();
		$this->notify( $gateway );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertNull( $this->reload( $order )->get_date_paid(), '前提：沒有付款時間' );

		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway );
		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->forget_handled( $order );
		$this->notify( $gateway );
		$this->assertSame( 'on-hold', $this->status( $order ) );
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_系統保留中的訂單_第一次收到付款照舊入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway, $this->first, 'ATM_LAND' );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_商家先手動改處理中再保留_第一次收到付款照舊入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'processing' );
		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway );
		$this->assertSame( 'processing', $this->status( $order ) );
	}

	/**
	 * 付款明細已存、狀態還沒改就中斷：重送要補完
	 *
	 * @group error
	 * @dataProvider provide_gateways
	 */
	public function test_入帳到一半中斷_重送時補完( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$stop  = static function (): void {
			throw new \Exception( '模擬中斷' );
		};
		\add_filter( 'woocommerce_new_order_note_data', $stop );
		$this->notify( $gateway );
		\remove_filter( 'woocommerce_new_order_note_data', $stop );
		$this->assertSame( 'pending', $this->status( $order ) );
		$this->assertNotSame( [], ( new EcpayMetaKeys( $this->reload( $order ) ) )->get_payment_detail(), '前提：明細已存' );

		$this->notify( $gateway );
		$this->assertSame( 'processing', $this->status( $order ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_部分退款後重送_狀態與退款都不變( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$refund = \wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 300,
			]
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
		foreach ( [ 'processing', 'on-hold' ] as $status ) {
			$this->set_status( $order, $status );
			$this->notify( $gateway );
			$this->assertSame( $status, $this->status( $order ) );
			$this->assertSame( 300.0, (float) $this->reload( $order )->get_total_refunded() );
		}
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_保留中又收到另一筆付款_不改狀態只提醒一次( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway, $this->second, 'ATM_LAND' );
		$this->notify( $gateway, $this->second, 'ATM_LAND' );

		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
		$this->assertSame( 1, $this->count_notes( $order, $this->second . '，金額 1000 元，交易編號 ' . $this->txn( $this->second ) ) );
		$this->assertSame( $this->first, ( new EcpayMetaKeys( $this->reload( $order ) ) )->get_trade_no(), '退款仍對到第一筆' );
	}

	/**
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_處理中又收到另一筆付款_重送只提醒一次( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->notify( $gateway, $this->second );
		$this->notify( $gateway, $this->second );
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_商家改回等待付款_顧客重新付款照舊入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->set_status( $order, 'pending' );
		$this->notify( $gateway, $this->second );
		$this->assertSame( 'processing', $this->status( $order ) );

		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway );
		$this->notify( $gateway, $this->second );
		$this->assertSame( 'on-hold', $this->status( $order ), '兩筆都入帳過，重送都不動' );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_保留中先前的付款才失敗_不改狀態也不蓋掉收款明細( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway, $this->second, 'Credit_CreditCard', 10100058 );
		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->assertSame( $this->txn( $this->first ), EcpayPaymentType::get_trade_no( $this->reload( $order ) ) );
	}

	// ========== 訂單取消後才收到款項 ==========

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_取消後才收到ATM款項_維持取消並留一次備註( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->notify( $gateway, $this->second, 'ATM_LAND' );
		$this->notify( $gateway, $this->second, 'ATM_LAND' );

		$fresh = $this->reload( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( $this->txn( $this->second ), $fresh->get_transaction_id() );
		$this->assertSame( $this->second, ( new EcpayMetaKeys( $fresh ) )->get_trade_no(), '以實際收款的編號為準' );
		$this->assertSame( 1, $this->count_notes( $order, '⚠️' ) );
		$this->assertSame( 1, $this->count_notes( $order, '⚠️ 訂單已取消但收到付款，請確認並退款。綠界收到顧客付款 1000 元（交易編號 ' . $this->txn( $this->second ) . '，付款編號 ' . $this->second . '，付款方式：ATM 虛擬帳號）。訂單狀態沒有變更；這筆不能在訂單頁退款，要退款時請到綠界後台處理。' ) );
		$this->assertInstanceOf( \WP_Error::class, $this->gateway( $gateway )->process_refund( $order->get_id(), 1000.0 ), 'ATM 不能從訂單頁退款' );
	}

	private function gateway( string $id ): \WC_Payment_Gateway {
		return \WC()->payment_gateways()->payment_gateways()[ $id ];
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_取消後才收到刷卡款項_可從訂單頁退款( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->notify( $gateway );
		$this->assertSame( 1, $this->count_notes( $order, '付款方式：信用卡）。訂單狀態沒有變更；要退款時可在訂單頁操作' ) );

		$refund = \wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => 1000,
				'refund_payment' => true,
			]
		);
		$this->assertInstanceOf( \WC_Order_Refund::class, $refund, \is_wp_error( $refund ) ? $refund->get_error_message() : '' );
		$this->assertSame( 0, $this->count_notes( $order, '退款失敗' ) );
		$this->assertSame( 'refunded', $this->status( $order ) );
		$this->assertSame( 1000.0, (float) $this->reload( $order )->get_total_refunded() );

		$this->notify( $gateway );
		$this->assertSame( 'refunded', $this->status( $order ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_取消後收到兩筆不同的付款_各留一次_退款對到第一筆( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'cancelled' );
		foreach ( [ $this->first, $this->second, $this->first, $this->second ] as $trade_no ) {
			$this->notify( $gateway, $trade_no );
		}
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( 2, $this->count_notes( $order, '訂單已取消但收到付款' ) );
		$this->assertSame( 1, $this->count_notes( $order, $this->second . '，付款方式：信用卡）。訂單狀態沒有變更；這筆不能在訂單頁退款' ) );
		$this->assertSame( $this->txn( $this->first ), $this->reload( $order )->get_transaction_id() );
		$this->assertSame( $this->txn( $this->first ), EcpayPaymentType::get_trade_no( $this->reload( $order ) ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_取消後先失敗再成功_仍維持取消( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->notify( $gateway, $this->first, 'Credit_CreditCard', 10100058 );
		$this->assertSame( 'cancelled', $this->status( $order ), '付款失敗不可把訂單改回等待付款' );
		$this->notify( $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
		$this->assertSame( $this->txn( $this->first ), $this->reload( $order )->get_transaction_id() );
	}

	/**
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_取消前失敗過_取消後才收款_仍存下交易編號( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway, $this->first, 'Credit_CreditCard', 10100058 );
		$this->set_status( $order, 'cancelled' );
		$this->notify( $gateway, $this->second, 'Credit_CreditCard', 1, 900 );
		$fresh = $this->reload( $order );
		$this->assertSame( 'cancelled', $fresh->get_status() );
		$this->assertSame( $this->txn( $this->second ), $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符：訂單金額是 1000 元，請依實收金額退款。綠界收到顧客付款 900 元' ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_取消後收款_商家改成保留後重送不改狀態( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->notify( $gateway );
		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway );
		$this->assertSame( 'on-hold', $this->status( $order ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_顧客改選別家後取消_綠界款項才到_付款方式改回綠界( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->set_payment_method_title( '銀行轉帳' );
		$fresh->update_status( 'cancelled' );
		$this->notify( $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( $gateway, $this->reload( $order )->get_payment_method(), '退款才會走綠界' );
	}

	// ========== 通知同時到達 ==========

	/**
	 * 第一個通知讀完訂單、還在等鎖時，第二個通知已處理完
	 *
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_同一筆通知同時到達_只處理一次( string $gateway, bool $hpos ): void {
		foreach ( [
			'pending'   => [ 'processing', '付款結果通知' ],
			'cancelled' => [ 'cancelled', '訂單已取消但收到付款' ],
		] as $status => [ $expected, $text ] ) {
			$order = $this->create_order( $gateway, $hpos );
			$this->set_status( $order, $status );
			$is_nested = false;
			$race      = function ( string $query ) use ( $gateway, &$is_nested ): string {
				if ( ! $is_nested && \str_contains( $query, 'GET_LOCK' ) ) {
					$is_nested = true;
					$this->notify( $gateway );
				}
				return $query;
			};
			\add_filter( 'query', $race );
			$this->notify( $gateway );
			\remove_filter( 'query', $race );

			$this->assertTrue( $is_nested, '前提：入帳有取鎖' );
			$this->assertSame( $expected, $this->status( $order ) );
			$this->assertSame( 1, $this->count_notes( $order, $text ) );
			$this->assertSame( 0, $this->count_notes( $order, '疑似重複付款' ) );
			$order->delete( true );
		}
	}

	// ========== 訂單沒有寫進資料庫 ==========

	/** @return array<string, array{string, bool, string, string}> 金流 × 訂單儲存方式 × 失敗方式 × 訂單狀態 */
	public static function provide_failures(): array {
		$cases = [];
		foreach ( self::provide_gateways() as $name => $case ) {
			foreach ( [ 'once', 'always', 'exception' ] as $mode ) {
				foreach ( [ 'pending', 'on-hold' ] as $status ) {
					$cases[ "{$name} {$mode} {$status}" ] = [ ...$case, $mode, $status ];
				}
			}
		}
		return $cases;
	}

	/**
	 * @group error
	 * @dataProvider provide_failures
	 */
	public function test_處理中沒有寫進資料庫_重送後補入帳且只處理一次( string $gateway, bool $hpos, string $mode, string $status ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, $status );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway, $mode, $status ): void {
				$this->with_failing_save( $mode, 'wc-processing', fn() => $this->notify( $gateway, is_saved: false ) );
				$this->assertSame( $status, $this->status( $order ) );
				$this->assertNotContains( $this->first, ( new EcpayMetaKeys( $this->reload( $order ) ) )->get_handled_trade_nos(), '沒入帳就不可記成已處理' );
				$this->notify( $gateway );
				$this->assertSame( 'processing', $this->status( $order ), '重送要補入帳' );
				$this->notify( $gateway );
			}
		);
		if ( 'pending' === $status ) {
			$this->assert_settled_once( $watched, $status );
		} else {
			$this->assertSame( [ 'on-hold>processing' ], $watched['changes'] );
		}
		$this->assertSame( 1, $this->count_notes( $order, '付款結果通知' ) );
		$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );

		$this->set_status( $order, 'on-hold' );
		$this->notify( $gateway );
		$this->assertSame( 'on-hold', $this->status( $order ), '補入帳後再重送不可再改狀態' );
	}

	/**
	 * @group error
	 * @dataProvider provide_gateways
	 */
	public function test_取消後收款的交易編號沒存成功_重送後補存且備註一次( string $gateway, bool $hpos ): void {
		foreach ( [ 'once', 'always' ] as $mode ) {
			$order = $this->create_order( $gateway, $hpos );
			$this->set_status( $order, 'cancelled' );
			// HPOS 存在訂單資料表，訂單存在 posts 時是一筆 meta；只失敗一次時，同一次通知裡後面的存檔會補上
			$this->with_failing_save( $mode, $this->txn( $this->first ), fn() => $this->notify( $gateway, is_saved: 'once' === $mode ) );
			$this->notify( $gateway );
			$this->notify( $gateway );
			$fresh = $this->reload( $order );
			$this->assertSame( 'cancelled', $fresh->get_status() );
			$this->assertSame( $this->txn( $this->first ), $fresh->get_transaction_id(), '重送要補存交易編號' );
			$this->assertSame( $this->txn( $this->first ), EcpayPaymentType::get_trade_no( $fresh ) );
			$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
		}
	}

	/**
	 * 站內付金額不符轉保留：狀態沒寫成功時不可記成已處理
	 *
	 * @group error
	 * @dataProvider provide_storage
	 */
	public function test_站內付金額不符_保留沒寫進資料庫_重送後補上( bool $hpos ): void {
		foreach ( [ 'once', 'always', 'exception' ] as $mode ) {
			$order = $this->create_order( EcpgGateway::ID, $hpos );
			$this->with_failing_save( $mode, 'wc-on-hold', fn() => $this->notify( EcpgGateway::ID, '', 'Credit_CreditCard', 1, 900, false ) );
			$this->assertSame( 'pending', $this->status( $order ) );
			$this->notify( EcpgGateway::ID, '', 'Credit_CreditCard', 1, 900 );
			$this->notify( EcpgGateway::ID, '', 'Credit_CreditCard', 1, 900 );
			$this->assertSame( 'on-hold', $this->status( $order ) );
			$this->assertSame( 1, $this->count_notes( $order, '但金額不符' ) );
		}
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_備註沒有寫進資料庫_重送時補上( string $gateway, bool $hpos ): void {
		$block = static fn( array $data ): array => [ 'comment_content' => \str_repeat( 'x', 70000 ) ] + $data;
		foreach ( [ 'cancelled', 'on-hold', 'processing' ] as $status ) {
			$order = $this->create_order( $gateway, $hpos );
			if ( 'cancelled' !== $status ) {
				$this->notify( $gateway );
			}
			$this->set_status( $order, $status );
			\add_filter( 'woocommerce_new_order_note_data', $block );
			$this->notify( $gateway, $this->second, is_saved: false );
			\remove_filter( 'woocommerce_new_order_note_data', $block );
			$this->assertSame( 0, $this->count_notes( $order, '⚠️' ), '前提：備註沒寫進去' );
			$this->notify( $gateway, $this->second );
			$this->notify( $gateway, $this->second );
			$this->assertSame( 1, $this->count_notes( $order, '⚠️' ), $status );
		}
	}

	/**
	 * 入帳前的紀錄沒寫進資料庫：不可繼續入帳，否則付款時間先寫入、狀態沒寫入時，重送會誤認成舊版已入帳
	 *
	 * @group error
	 * @dataProvider provide_gateways
	 */
	public function test_開始入帳的紀錄沒寫進資料庫_重送後入帳一次( string $gateway, bool $hpos ): void {
		$order   = $this->create_order( $gateway, $hpos );
		$watched = $this->watch(
			$order,
			function () use ( $order, $gateway ): void {
				$this->with_failing_save( 'always', self::HANDLED_META, fn() => $this->notify( $gateway, is_saved: false ) );
				$this->assertSame( 'pending', $this->status( $order ) );
				$this->assertSame( [], ( new EcpayMetaKeys( $this->reload( $order ) ) )->get_payment_detail() );
				$this->notify( $gateway );
				$this->notify( $gateway );
			}
		);
		$this->assertSame( 'processing', $this->status( $order ) );
		$this->assert_settled_once( $watched, 'pending' );
	}

	/**
	 * 已入帳，其他外掛才在 hook 出錯：不可請綠界重送
	 *
	 * @group error
	 * @dataProvider provide_gateways
	 */
	public function test_已入帳後其他外掛出錯_不請綠界重送( string $gateway, bool $hpos ): void {
		foreach ( [ \Exception::class, \Error::class ] as $class ) {
			$order = $this->create_order( $gateway, $hpos );
			$break = static function () use ( $class ): void {
				throw new $class( '其他外掛出錯' );
			};
			\add_action( 'woocommerce_order_status_processing', $break );
			$this->notify( $gateway );
			\remove_action( 'woocommerce_order_status_processing', $break );
			$this->assertSame( 'processing', $this->status( $order ) );
		}
	}

	/**
	 * 其他外掛在寫完重複付款備註後出錯：不請綠界重送，之後重送也只有一則備註
	 *
	 * @group error
	 * @dataProvider provide_gateways
	 */
	public function test_重複付款備註寫完後其他外掛出錯_只有一則備註( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$break = static function (): void {
			throw new \Exception( '其他外掛出錯' );
		};
		\add_action( 'woocommerce_order_note_added', $break );
		$this->notify( $gateway, $this->second );
		\remove_action( 'woocommerce_order_note_added', $break );
		$this->notify( $gateway, $this->second );
		$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ) );
	}

	/**
	 * 付款失敗、簽章不對、找不到訂單：資料庫寫不進去也照舊回 1|OK
	 *
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_不是確定收到款項的通知_一律不請綠界重送( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->with_failing_save( 'always', 'UPDATE', fn() => $this->notify( $gateway, '', 'Credit_CreditCard', 10100058 ) );
		$this->notify( $gateway, 'ECNOTFOUND1' );

		$id = ProviderUtils::get_option_name( $gateway );
		\update_option( $id, [ 'hashKey' => \str_repeat( 'a', 16 ) ] + (array) \get_option( $id ) );
		EcpgSettingsDTO::reset();
		$this->notify( $gateway );
		$this->assertSame( 'pending', $this->status( $order ) );
	}

	/**
	 * 綠界實際收到的內容是純文字，不是 JSON
	 *
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_實際輸出是純文字( string $gateway, bool $hpos ): void {
		$output = function ( bool $is_saved ) use ( $gateway ): string {
			\remove_all_filters( 'rest_pre_echo_response' );
			$this->notify( $gateway, is_saved: $is_saved );
			$request = new \WP_REST_Request( 'POST', '/power-checkout/ecpay/' . ( AioRedirectGateway::ID === $gateway ? 'aio' : 'ecpg' ) . '/return' );
			\ob_start();
			$result = \apply_filters( 'rest_pre_echo_response', 'x', \rest_get_server(), $request );
			$this->assertNull( $result );
			return (string) \ob_get_clean();
		};
		$this->create_order( $gateway, $hpos );
		$this->with_failing_save( 'once', 'wc-processing', fn() => $this->assertSame( '0|order not saved', $output( false ) ) );
		$this->assertSame( '1|OK', $output( true ) );
		\remove_all_filters( 'rest_pre_echo_response' );
	}

	// ========== 付款失敗通知重複送來 ==========

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_已取消或保留的訂單_同一筆失敗通知只留一次備註( string $gateway, bool $hpos ): void {
		foreach ( [ 'cancelled', 'on-hold' ] as $status ) {
			$order = $this->create_order( $gateway, $hpos );
			if ( 'on-hold' === $status ) {
				$this->notify( $gateway );
			}
			$this->set_status( $order, $status );
			for ( $i = 0; $i < 3; $i++ ) {
				$this->notify( $gateway, $this->second, 'Credit_CreditCard', 10100058 );
			}
			$this->assertSame( $status, $this->status( $order ) );
			$this->assertSame( 1, $this->count_notes( $order, '先前的付款失敗' ) );

			$this->notify( $gateway, $this->second );
			$this->assertSame( $status, $this->status( $order ) );
			$this->assertSame( 1, $this->count_notes( $order, 'cancelled' === $status ? '訂單已取消但收到付款' : '疑似重複付款' ), '同一編號之後付款成功仍要處理' );
		}
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_取消後失敗_商家改回等待付款後同一編號付款成功_照舊入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->notify( $gateway, $this->first, 'Credit_CreditCard', 10100058 );
		$this->set_status( $order, 'pending' );
		$this->notify( $gateway );
		$this->assertSame( 'processing', $this->status( $order ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_storage
	 */
	public function test_顧客改用銀行轉帳保留中_站內付失敗通知只留一次備註( bool $hpos ): void {
		$order = $this->create_order( EcpgGateway::ID, $hpos );
		$fresh = $this->reload( $order );
		$fresh->set_payment_method( 'bacs' );
		$fresh->update_status( 'on-hold' );
		$this->notify( EcpgGateway::ID, '', 'Credit_CreditCard', 10100058 );
		$this->notify( EcpgGateway::ID, '', 'Credit_CreditCard', 10100058 );
		$this->assertSame( 'on-hold', $this->status( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '先前的付款失敗' ) );
	}

	// ========== WooCommerce 庫存保留逾時自動取消 ==========

	private function is_marked( \WC_Order $order ): bool {
		return $this->reload( $order )->meta_exists( '_pc_timeout_cancelled' );
	}

	/**
	 * @group happy
	 * @dataProvider provide_gateways
	 */
	public function test_逾時自動取消後收到款項_照舊入帳且只處理一次( string $gateway, bool $hpos ): void {
		foreach ( [ 'Credit_CreditCard', 'ATM_LAND' ] as $type ) {
			$order = $this->create_order( $gateway, $hpos );
			$this->cancel_by_timeout( $order );
			$this->assertTrue( $this->is_marked( $order ) );
			$watched = $this->watch(
				$order,
				function () use ( $gateway, $type ): void {
					$this->notify( $gateway, '', $type );
					$this->notify( $gateway, '', $type );
				}
			);
			$this->assertSame( 'processing', $this->status( $order ) );
			$this->assert_settled_once( $watched, 'cancelled' );
			$this->assertFalse( $this->is_marked( $order ) );
			$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
			$this->assertNotNull( $this->reload( $order )->get_date_paid() );

			$this->notify( $gateway, $this->second, $type );
			$this->assertSame( 1, $this->count_notes( $order, '疑似重複付款' ), '第二筆只留備註' );
			$this->set_status( $order, 'cancelled' );
			$this->notify( $gateway, '', $type );
			$this->assertSame( 'cancelled', $this->status( $order ), '入帳後商家自己取消，重送不可再入帳' );
		}
	}

	/**
	 * @group error
	 * @dataProvider provide_gateways
	 */
	public function test_逾時自動取消後收到款項_沒寫進資料庫_重送後補入帳( string $gateway, bool $hpos ): void {
		foreach ( [ 'once', 'always', 'exception' ] as $mode ) {
			$order = $this->create_order( $gateway, $hpos );
			$this->cancel_by_timeout( $order );
			$watched = $this->watch(
				$order,
				function () use ( $order, $gateway, $mode ): void {
					$this->with_failing_save( $mode, 'wc-processing', fn() => $this->notify( $gateway, is_saved: false ) );
					$this->assertSame( 'cancelled', $this->status( $order ) );
					$this->notify( $gateway );
				}
			);
			$this->assertSame( 'processing', $this->status( $order ), $mode );
			$this->assert_settled_once( $watched, 'cancelled' );
			$this->assertSame( 0, $this->count_notes( $order, '⚠️' ) );
		}
	}

	/**
	 * @group security
	 * @dataProvider provide_gateways
	 */
	public function test_逾時自動取消_金額不符或已退款或收過款都不入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$this->notify( $gateway, '', 'Credit_CreditCard', 1, 900 );
		$this->notify( $gateway, $this->second );
		$this->assertSame( 'cancelled', $this->status( $order ), '金額不符、第二筆付款' );
		$this->assertSame( 2, $this->count_notes( $order, '訂單已取消但收到付款' ) );

		foreach ( [
			300  => 'cancelled',
			1000 => 'refunded',
		] as $amount => $expected ) {
			$order = $this->create_order( $gateway, $hpos );
			$this->cancel_by_timeout( $order );
			$refund = \wc_create_refund(
				[
					'order_id' => $order->get_id(),
					'amount'   => $amount,
				]
			);
			$this->assertInstanceOf( \WC_Order_Refund::class, $refund );
			$this->assertSame( $expected, $this->status( $order ), '前提' );
			$this->notify( $gateway );
			$this->assertSame( $expected, $this->status( $order ), "已退款 {$amount}" );
		}

		// 已入帳 → 商家改回等待付款 → 逾時取消：同一筆重送、另一筆付款都不入帳
		$order = $this->create_order( $gateway, $hpos );
		$this->notify( $gateway );
		$this->set_status( $order, 'pending' );
		$this->cancel_by_timeout( $order );
		$this->notify( $gateway );
		$this->notify( $gateway, $this->second );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_逾時自動取消後又改過狀態_以最後一次取消為準( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$this->set_status( $order, 'pending' );
		$this->assertFalse( $this->is_marked( $order ), '改回等待付款就清掉標記' );
		$this->set_status( $order, 'cancelled' );
		$this->assertFalse( $this->is_marked( $order ) );
		$this->notify( $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ), '最後是客人自己取消' );
		$this->assertSame( 1, $this->count_notes( $order, '訂單已取消但收到付款' ) );

		$order = $this->create_order( $gateway, $hpos );
		$this->set_status( $order, 'cancelled' );
		$this->set_status( $order, 'pending' );
		$this->cancel_by_timeout( $order );
		$this->notify( $gateway );
		$this->assertSame( 'processing', $this->status( $order ), '最後是逾時取消' );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_其他外掛改成不自動取消_不留標記( string $gateway, bool $hpos ): void {
		foreach ( [ 20, PHP_INT_MAX ] as $priority ) {
			$order = $this->create_order( $gateway, $hpos );
			\add_filter( 'woocommerce_cancel_unpaid_order', '__return_false', $priority );
			$this->cancel_by_timeout( $order, false );
			\remove_filter( 'woocommerce_cancel_unpaid_order', '__return_false', $priority );
			$this->assertFalse( $this->is_marked( $order ) );

			$this->set_status( $order, 'cancelled' );
			$this->assertFalse( $this->is_marked( $order ) );
			$this->notify( $gateway );
			$this->assertSame( 'cancelled', $this->status( $order ) );
		}
	}

	/**
	 * 自動取消沒有寫進資料庫：之後客人自己取消，不可當成逾時取消
	 *
	 * @group error
	 * @dataProvider provide_gateways
	 */
	public function test_自動取消沒寫進資料庫_之後客人取消_不算逾時取消( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->with_failing_save( 'always', 'wc-cancelled', fn() => $this->cancel_by_timeout( $order, false ) );
		$this->set_status( $order, 'cancelled' );
		$this->notify( $gateway );
		$this->assertSame( 'cancelled', $this->status( $order ) );
	}

	/**
	 * @group edge
	 * @dataProvider provide_gateways
	 */
	public function test_逾時自動取消後先失敗再成功_照舊入帳( string $gateway, bool $hpos ): void {
		$order = $this->create_order( $gateway, $hpos );
		$this->cancel_by_timeout( $order );
		$this->notify( $gateway, '', 'Credit_CreditCard', 10100058 );
		$this->assertSame( 'cancelled', $this->status( $order ) );
		$this->notify( $gateway );
		$this->assertSame( 'processing', $this->status( $order ) );
	}

	/** @group edge */
	public function test_沒用過綠界的訂單_逾時取消不留標記(): void {
		$this->use_storage( true );
		$order = $this->create_pending_order( 'bacs' );
		$this->cancel_by_timeout( $order );
		$this->assertFalse( $this->is_marked( $order ) );
	}
}
