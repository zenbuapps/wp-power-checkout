<?php
/**
 * 已取號、未到繳費期限的訂單不被 WooCommerce「保留庫存」自動取消
 *
 * 全部實際執行 WooCommerce 的 wc_cancel_unpaid_orders()，不直接呼叫 filter。
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use Automattic\WooCommerce\Utilities\OrderUtil;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\EcpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use Tests\Integration\TestCase;

/**
 * 保留已取號訂單測試類別
 *
 * @group integration
 * @group payment
 */
final class UnexpiredCodeOrderKeeperTest extends TestCase {

	/** 開啟庫存管理、保留 60 分鐘（WooCommerce 預設值） */
	protected function configure_dependencies(): void {
		\update_option( 'woocommerce_manage_stock', 'yes' );
		\update_option( 'woocommerce_hold_stock_minutes', '60' );
	}

	/** 還原 */
	public function tear_down(): void {
		\remove_all_filters( 'pre_option_woocommerce_custom_orders_table_enabled' );
		parent::tear_down();
	}

	/** @param int $offset 距現在秒數 @param string $format 格式 @return string 台灣時間 */
	private static function taipei( int $offset, string $format ): string {
		return ( new \DateTimeImmutable( '@' . ( \time() + $offset ) ) )->setTimezone( new \DateTimeZone( 'Asia/Taipei' ) )->format( $format );
	}

	/** @param string $payment_method 付款方式 @param string $created_via 建立來源 @return \WC_Order 等待付款的訂單 */
	private function create_order( string $payment_method, string $created_via = 'checkout' ): \WC_Order {
		$order = \wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$order->set_created_via( $created_via );
		$order->set_payment_method( $payment_method );
		$order->set_total( '1000' );
		$order->set_status( 'pending' );
		$order->save();
		return $order;
	}

	/**
	 * 依各金流實際的欄位寫入取號資訊
	 *
	 * @param \WC_Order $order  訂單
	 * @param string    $case   情境
	 * @param int       $offset 期限距現在秒數
	 * @return void
	 */
	private static function issue_code( \WC_Order $order, string $case, int $offset ): void {
		$slash = self::taipei( $offset, 'Y/m/d H:i:s' );
		$dash  = self::taipei( $offset, 'Y-m-d H:i:s' );
		$atom  = self::taipei( $offset, \DATE_ATOM );
		match ( $case ) {
			'ecpay_aio_atm'     => ( new EcpayMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => 'ATM_TAISHIN',
					'BankCode'    => '812',
					'vAccount'    => '9103522175887271',
					'ExpireDate'  => self::taipei( $offset, 'Y/m/d' ),
				]
				),
			'ecpay_aio_cvs'     => ( new EcpayMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => 'CVS_CVS',
					'PaymentNo'   => 'LLL22247310',
					'ExpireDate'  => $slash,
				]
				),
			'ecpay_aio_barcode' => ( new EcpayMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => 'BARCODE_BARCODE',
					'PaymentNo'   => '',
					'Barcode1'    => '1',
					'Barcode2'    => '2',
					'Barcode3'    => '3',
					'ExpireDate'  => $slash,
				]
				),
			'ecpg_atm'          => self::issue_ecpg(
				$order,
				'ATM', [
					'ATMInfo' => [
						'BankCode'   => '118',
						'vAccount'   => '9103',
						'ExpireDate' => self::taipei( $offset, 'Y/m/d' ),
					],
					'CVSInfo' => [
						'PaymentNo'  => '',
						'ExpireDate' => '',
					],
				]
				),
			'ecpg_cvs'          => self::issue_ecpg(
				$order,
				'CVS', [
					'CVSInfo' => [
						'PaymentNo'  => 'LLL',
						'ExpireDate' => $slash,
					],
				]
				),
			'ecpg_barcode'      => self::issue_ecpg(
				$order,
				'BARCODE', [
					'BarcodeInfo' => [
						'Barcode1'   => '1',
						'Barcode2'   => '2',
						'Barcode3'   => '3',
						'ExpireDate' => $slash,
					],
				]
				),
			'newebpay_vacc'     => ( new MpgMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => 'VACC',
					'BankCode'    => '017',
					'CodeNo'      => '123',
					'ExpireDate'  => self::taipei( $offset, 'Y-m-d' ),
					'ExpireTime'  => self::taipei( $offset, 'H:i:s' ),
				]
				),
			'newebpay_barcode'  => ( new MpgMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => 'BARCODE',
					'Barcode_1'   => '1',
					'Barcode_2'   => '2',
					'Barcode_3'   => '3',
					'ExpireDate'  => self::taipei( $offset, 'Y-m-d' ),
					'ExpireTime'  => self::taipei( $offset, 'His' ),
				]
				),
			'payuni_atm'        => ( new PayuniMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => '2',
					'BankType'    => '004',
					'PayNo'       => '9999',
					'ExpireDate'  => $dash,
				]
				),
			'payuni_cvs'        => ( new PayuniMetaKeys( $order ) )->update_payment_info(
				[
					'PaymentType' => '3',
					'Store'       => 'SEVEN',
					'PayNo'       => 'CVS1',
					'ExpireDate'  => $dash,
				]
				),
			'tcat_atm'          => self::issue_tcat(
				$order,
				'atm', [
					'bank_id'         => '822',
					'virtual_account' => '9988',
					'expire_date'     => self::taipei( $offset, 'Y-m-d' ),
				]
				),
			'tcat_ibon'         => self::issue_tcat(
				$order,
				'cvs_ibon', [
					'ibon_code'   => 'IB1',
					'expire_date' => self::taipei( $offset, 'Y-m-d' ),
				]
				),
			'paynow_atm'        => ( new PaynowMetaKeys( $order ) )->update_payment_info(
				[
					'atmInfo' => [
						'bankCode'         => '013',
						'virtualAccountNo' => '9876',
						'expiredAt'        => $atom,
					],
				]
				),
			'paynow_cvs'        => ( new PaynowMetaKeys( $order ) )->update_payment_info(
				[
					'convenienceStoreInfo' => [
						'codeType'  => 'ibon',
						'payCodeNo' => 'P1',
						'expiredAt' => $atom,
					],
				]
				),
		};
	}

	/** @param \WC_Order $order 訂單 @param string $payment 子方式 @param array<string, mixed> $info 取號資訊 @return void */
	private static function issue_ecpg( \WC_Order $order, string $payment, array $info ): void {
		( new EcpgMetaKeys( $order ) )->update_payment( \J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod::from( $payment ) );
		( new EcpayMetaKeys( $order ) )->update_payment_info( $info );
	}

	/** @param \WC_Order $order 訂單 @param string $method 子方式 @param array<string, mixed> $info 取號資訊 @return void */
	private static function issue_tcat( \WC_Order $order, string $method, array $info ): void {
		( new TcatPayMetaKeys( $order ) )->update_method( $method );
		( new TcatPayMetaKeys( $order ) )->update_payment_info( $info );
	}

	/** 把訂單最後修改時間改成 2 小時前，再執行 WooCommerce 的自動取消 @param \WC_Order $order 訂單 @return string 執行後的狀態 */
	private function run_auto_cancel( \WC_Order $order ): string {
		global $wpdb;
		$past = \gmdate( 'Y-m-d H:i:s', \time() - 2 * HOUR_IN_SECONDS );
		if ( OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$wpdb->update( $wpdb->prefix . 'wc_orders', [ 'date_updated_gmt' => $past ], [ 'id' => $order->get_id() ] );
		} else {
			$wpdb->update(
				$wpdb->posts,
				[
					'post_modified'     => \get_date_from_gmt( $past ),
					'post_modified_gmt' => $past,
				],
				[ 'ID' => $order->get_id() ]
				);
		}
		\wp_cache_flush();
		\wc_cancel_unpaid_orders();
		\wp_cache_flush();
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh->get_status();
	}

	/** @param bool $hpos 是否使用 HPOS @return void */
	private function use_storage( bool $hpos ): void {
		\remove_all_filters( 'pre_option_woocommerce_custom_orders_table_enabled' );
		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', static fn (): string => $hpos ? 'yes' : 'no' );
		$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
	}

	/** @return array<string, array{0: string, 1: string}> 會取號的付款方式 [付款方式, 情境] */
	public function code_cases(): array {
		return [
			'綠界 AIO ATM'  => [ 'ecpay_aio', 'ecpay_aio_atm' ],
			'綠界 AIO 超商代碼' => [ 'ecpay_aio', 'ecpay_aio_cvs' ],
			'綠界 AIO 超商條碼' => [ 'ecpay_aio', 'ecpay_aio_barcode' ],
			'綠界站內付 ATM'   => [ 'ecpay_ecpg', 'ecpg_atm' ],
			'綠界站內付 超商代碼'  => [ 'ecpay_ecpg', 'ecpg_cvs' ],
			'綠界站內付 超商條碼'  => [ 'ecpay_ecpg', 'ecpg_barcode' ],
			'藍新 ATM'      => [ 'newebpay_mpg', 'newebpay_vacc' ],
			'藍新 超商條碼'     => [ 'newebpay_mpg', 'newebpay_barcode' ],
			'PAYUNi ATM'  => [ 'payuni_upp', 'payuni_atm' ],
			'PAYUNi 超商代碼' => [ 'payuni_upp', 'payuni_cvs' ],
			'黑貓PAY ATM'   => [ 'tcat_pay', 'tcat_atm' ],
			'黑貓PAY ibon'  => [ 'tcat_pay', 'tcat_ibon' ],
			'PayNow ATM'  => [ 'paynow', 'paynow_atm' ],
			'PayNow 超商代碼' => [ 'paynow', 'paynow_cvs' ],
		];
	}

	/**
	 * 未到期保留；期限一過照 WooCommerce 原本的規則取消（HPOS 與傳統訂單）
	 *
	 * @group happy
	 * @dataProvider code_cases
	 *
	 * @param string $payment_method 付款方式
	 * @param string $case           情境
	 */
	public function test_未到期不取消_到期後取消( string $payment_method, string $case ): void {
		foreach ( [ true, false ] as $hpos ) {
			$this->use_storage( $hpos );
			$order = $this->create_order( $payment_method );
			self::issue_code( $order, $case, 2 * DAY_IN_SECONDS );
			$this->assertSame( 'pending', $this->run_auto_cancel( $order ), '未到期不可取消' );

			$order = \wc_get_order( $order->get_id() );
			if ( \str_starts_with( $payment_method, 'ecpay_' ) ) {
				self::issue_code( $order, $case, -2 * DAY_IN_SECONDS );
				$this->assertSame( 'pending', $this->run_auto_cancel( $order ), '綠界：條碼繳費約兩天後才通知，期限過後 3 天內仍保留' );
				$order = \wc_get_order( $order->get_id() );
			}
			self::issue_code( $order, $case, ( \str_starts_with( $payment_method, 'ecpay_' ) ? -5 : -2 ) * DAY_IN_SECONDS );
			$this->assertSame( 'cancelled', $this->run_auto_cancel( $order ), '到期（綠界含寬限）後照原規則取消' );
		}
	}

	/**
	 * 只寫日期的期限到當天 23:59:59（台灣時間）為止，再加綠界 3 天寬限，與網站時區無關
	 *
	 * @group edge
	 */
	public function test_期限當天仍保留(): void {
		foreach ( [ 'UTC', 'America/New_York', 'Asia/Taipei' ] as $timezone ) {
			\update_option( 'timezone_string', $timezone );
			$order = $this->create_order( 'ecpay_aio' );
			( new EcpayMetaKeys( $order ) )->update_payment_info(
				[
					'vAccount'   => '1',
					'ExpireDate' => self::taipei( 0, 'Y/m/d' ),
				]
				);
			$this->assertSame( 'pending', $this->run_auto_cancel( $order ), $timezone );

			foreach ( [
				3 => 'pending',
				4 => 'cancelled',
			] as $days_ago => $expected ) {
				( new EcpayMetaKeys( \wc_get_order( $order->get_id() ) ) )->update_payment_info(
					[
						'vAccount'   => '1',
						'ExpireDate' => self::taipei( - $days_ago * DAY_IN_SECONDS, 'Y/m/d' ),
					]
					);
				$this->assertSame( $expected, $this->run_auto_cancel( $order ), "{$timezone} 期限 {$days_ago} 天前" );
			}
		}
	}

	/**
	 * 沒取號、信用卡中途離開、沒有期限、期限看不懂、有期限但沒有號碼 → 維持原行為
	 *
	 * @group edge
	 */
	public function test_無法確認未到期就照原規則取消(): void {
		$cases = [
			'沒取號'       => [ 'ecpay_aio', '', null ],
			'其他付款方式'    => [ 'bacs', '', null ],
			'沒有期限'      => [ 'ecpay_aio', '_pc_ecpay_payment_info', [ 'vAccount' => '1' ] ],
			'期限看不懂'     => [
				'payuni_upp',
				'_pc_payuni_payment_info',
				[
					'PayNo'      => '1',
					'ExpireDate' => '三天後',
				],
			],
			'不存在的日期'    => [
				'paynow',
				'_pc_paynow_payment_info',
				[
					'atmInfo' => [
						'virtualAccountNo' => '1',
						'expiredAt'        => '2099-12-31Tgarbage',
					],
				],
			],
			'沒有號碼'      => [
				'newebpay_mpg',
				'_pc_newebpay_payment_info',
				[
					'PaymentType' => 'VACC',
					'ExpireDate'  => '2099-12-31',
				],
			],
			'欄位型別錯誤'    => [
				'ecpay_ecpg',
				'_pc_ecpay_payment_info',
				[
					'ATMInfo'    => 'x',
					'vAccount'   => [ '1' ],
					'ExpireDate' => [ '2099/12/31' ],
				],
			],
			'meta 不是陣列' => [ 'tcat_pay', '_pc_tcat_pay_payment_info', '2099-12-31' ],
		];
		foreach ( $cases as $label => [ $payment_method, $key, $info ] ) {
			$order = $this->create_order( $payment_method );
			if ( '' !== $key ) {
				$order->update_meta_data( $key, $info );
				$order->save();
			}
			$this->assertSame( 'cancelled', $this->run_auto_cancel( $order ), $label );
		}
	}

	/**
	 * 取號後改選刷卡或換別家卻沒付完：手上的號碼還能繳，保留到期限為止
	 *
	 * @group edge
	 */
	public function test_取號後改用其他付款方式仍保留到期限(): void {
		$order = $this->create_order( 'tcat_pay' );
		self::issue_code( $order, 'tcat_atm', DAY_IN_SECONDS );
		( new TcatPayMetaKeys( $order ) )->update_method( 'credit' );
		$this->assertSame( 'pending', $this->run_auto_cancel( $order ), '改刷卡' );

		$order = $this->create_order( 'ecpay_aio' );
		self::issue_code( $order, 'ecpay_aio_cvs', DAY_IN_SECONDS );
		$order->set_payment_method( 'linepay' );
		$order->save();
		$this->assertSame( 'pending', $this->run_auto_cancel( $order ), '換別家' );
		self::issue_code( \wc_get_order( $order->get_id() ), 'ecpay_aio_cvs', - DAY_IN_SECONDS );
		$this->assertSame( 'pending', $this->run_auto_cancel( $order ), '換別家：綠界寬限內' );
		self::issue_code( \wc_get_order( $order->get_id() ), 'ecpay_aio_cvs', -5 * DAY_IN_SECONDS );
		$this->assertSame( 'cancelled', $this->run_auto_cancel( $order ), '到期後取消' );
	}

	/**
	 * 商家手動取消不受影響；其他外掛已決定不取消的訂單不會被改成取消
	 *
	 * @group happy
	 */
	public function test_手動取消與其他外掛的決定不受影響(): void {
		$order = $this->create_order( 'ecpay_aio' );
		self::issue_code( $order, 'ecpay_aio_atm', DAY_IN_SECONDS );
		$order->update_status( 'cancelled' );
		$this->assertSame( 'cancelled', \wc_get_order( $order->get_id() )->get_status() );

		// 後台建立的訂單 WooCommerce 原本就不自動取消
		$this->assertSame( 'pending', $this->run_auto_cancel( $this->create_order( 'ecpay_aio', 'admin' ) ) );
	}
}
