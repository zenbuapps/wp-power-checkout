<?php
/**
 * 繳費期限前一天提醒信（WC_Email + Action Scheduler）整合測試（issue #149）
 */

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use Automattic\WooCommerce\Utilities\OrderUtil;
use J7\PowerCheckout\Domains\Checkout\Services\TwoColumnLayoutService;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\EcpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Managers\StatusManager as MpgStatusManager;
use J7\PowerCheckout\Domains\Payment\NewebpayMpg\Shared\Helpers\MpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentInfoDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Emails\PaymentReminderEmail;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentReminderJob;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use Tests\Integration\TestCase;

/**
 * 繳費提醒測試類別
 *
 * @group integration
 * @group payment
 */
final class PaymentReminderTest extends TestCase {

	/** @var array<int, array{to: mixed, subject: string, message: string}> 攔截到的信件 */
	private array $mails = [];

	/** 啟用信件並攔截寄信 */
	protected function configure_dependencies(): void {
		$this->mails = [];
		\add_filter(
			'pre_wp_mail',
			function ( $result, array $atts ): bool {
				$this->mails[] = $atts;
				return true;
			},
			10,
			2
		);
		$this->set_email_settings( [ 'enabled' => 'yes' ] );
	}

	/** 還原 */
	public function tear_down(): void {
		\remove_all_filters( 'pre_wp_mail' );
		\delete_option( 'woocommerce_pc_payment_reminder_settings' );
		\WC()->mailer()->init();
		parent::tear_down();
	}

	/**
	 * 存信件設定並重新載入信件
	 *
	 * @param array<string, string>|null $settings null = 從未存過
	 * @return void
	 */
	private function set_email_settings( ?array $settings ): void {
		if ( null === $settings ) {
			\delete_option( 'woocommerce_pc_payment_reminder_settings' );
		} else {
			\update_option( 'woocommerce_pc_payment_reminder_settings', $settings );
		}
		\WC()->mailer()->init();
	}

	/** @return PaymentReminderEmail 已註冊的信件 */
	private function get_email(): PaymentReminderEmail {
		$email = \WC()->mailer()->get_emails()[ PaymentReminderEmail::KEY ] ?? null;
		$this->assertInstanceOf( PaymentReminderEmail::class, $email );
		return $email;
	}

	/**
	 * 建立待付款訂單
	 *
	 * @param string $payment_method 付款方式
	 * @return \WC_Order
	 */
	private function create_order( string $payment_method = 'ecpay_aio' ): \WC_Order {
		$order = \wc_create_order();
		$this->assertInstanceOf( \WC_Order::class, $order );
		$order->set_payment_method( $payment_method );
		$order->set_billing_email( 'buyer@example.com' );
		$order->set_total( '1000' );
		$order->set_status( 'pending' );
		$order->save();
		return $order;
	}

	/** @param int $offset 距現在秒數 @return string 台灣時間 Y/m/d H:i:s */
	private static function taipei( int $offset, string $format = 'Y/m/d H:i:s' ): string {
		return ( new \DateTimeImmutable( '@' . ( \time() + $offset ) ) )->setTimezone( new \DateTimeZone( 'Asia/Taipei' ) )->format( $format );
	}

	/**
	 * 綠界 ATM 取號資訊
	 *
	 * @param string $expire  期限
	 * @param string $account 帳號
	 * @return array<string, string>
	 */
	private static function ecpay_atm( string $expire, string $account = '9103522175887271' ): array {
		return [
			'PaymentType' => 'ATM_TAISHIN',
			'BankCode'    => '812',
			'vAccount'    => $account,
			'PaymentNo'   => '',
			'Barcode1'    => '',
			'ExpireDate'  => $expire,
		];
	}

	/**
	 * 綠界 ATM 已取號、已到提醒時間的訂單（直接寫 meta，不觸發排程）
	 *
	 * @return \WC_Order
	 */
	private function create_due_order(): \WC_Order {
		$order = $this->create_order();
		$order->update_meta_data( '_pc_ecpay_payment_info', self::ecpay_atm( self::taipei( 20 * HOUR_IN_SECONDS ) ) );
		$order->save();
		return $order;
	}

	/** @return array<int, int> 訂單待執行排程的 timestamp */
	private static function get_schedules( \WC_Order $order ): array {
		$actions = \as_get_scheduled_actions(
			[
				'hook'   => PaymentReminderJob::HOOK,
				'args'   => [ $order->get_id() ],
				'group'  => PaymentReminderJob::GROUP,
				'status' => \ActionScheduler_Store::STATUS_PENDING,
			]
		);
		return \array_values( \array_map( static fn ( $action ): int => $action->get_schedule()->get_date()->getTimestamp(), $actions ) );
	}

	// ========== 期限解析 ==========

	/**
	 * 期限一律以台灣時間解讀，與網站時區無關；只有日期時視為當天 23:59:59
	 *
	 * @group happy
	 * @dataProvider expire_formats
	 *
	 * @param string      $expire   金流回傳的期限
	 * @param string|null $expected UTC 時間；null = 無法確認
	 */
	public function test_期限以台灣時間解讀( string $expire, ?string $expected ): void {
		foreach ( [ 'UTC', 'America/New_York', 'Asia/Taipei' ] as $timezone ) {
			\update_option( 'timezone_string', $timezone );
			$timestamp = ( new PaymentInfoDTO( method: 'ATM', code: '1', expire: $expire ) )->get_expire_timestamp();
			$this->assertSame( $expected, null === $timestamp ? null : \gmdate( 'Y-m-d H:i:s', $timestamp ), $timezone );
		}
	}

	/** @return array<string, array{string, string|null}> */
	public static function expire_formats(): array {
		return [
			'綠界 ATM 只有日期'   => [ '2026/12/31', '2026-12-31 15:59:59' ],
			'綠界超商'          => [ '2026/12/31 18:30:00', '2026-12-31 10:30:00' ],
			'藍新 日期 + 時間'    => [ '2026-12-31 23:59:59', '2026-12-31 15:59:59' ],
			'藍新 無分隔'        => [ '20261231 235959', '2026-12-31 15:59:59' ],
			'黑貓PAY 只有日期'    => [ '2026-12-31', '2026-12-31 15:59:59' ],
			'凌晨跨 UTC 日'     => [ '2026-12-31 00:30:00', '2026-12-30 16:30:00' ],
			'空字串'           => [ '', null ],
			'不存在的日期'        => [ '2026-02-30', null ],
			'不合法的時間'        => [ '2026-12-31 25:00:00', null ],
			'帶時區尾碼'         => [ '2026-12-31T23:59:59+08:00', null ],
			'其他文字'          => [ '三天內', null ],
		];
	}

	// ========== 排程 ==========

	/**
	 * 各付款方式取號後，於期限前 24 小時排一筆
	 *
	 * @group happy
	 * @dataProvider supported_gateways
	 *
	 * @param string   $gateway 付款方式
	 * @param callable $write   寫入取號資訊
	 */
	public function test_取號後排在期限前24小時( string $gateway, callable $write ): void {
		$order = $this->create_order( $gateway );
		$write( $order, self::taipei( 3 * DAY_IN_SECONDS, 'Y-m-d' ) );

		$expected = ( new \DateTimeImmutable( self::taipei( 2 * DAY_IN_SECONDS, 'Y-m-d' ) . ' 23:59:59', new \DateTimeZone( 'Asia/Taipei' ) ) )->getTimestamp();
		$this->assertSame( [ $expected ], self::get_schedules( $order ) );
	}

	/** @return array<string, array{string, callable}> */
	public static function supported_gateways(): array {
		return [
			'綠界 AIO'   => [ 'ecpay_aio', static fn ( \WC_Order $o, string $d ) => ( new EcpayMetaKeys( $o ) )->update_payment_info( self::ecpay_atm( \str_replace( '-', '/', $d ) ) ) ],
			'綠界站內付'    => [
				'ecpay_ecpg',
				static function ( \WC_Order $o, string $d ): void {
					( new EcpgMetaKeys( $o ) )->update_payment( 'ATM' );
					( new EcpayMetaKeys( $o ) )->update_payment_info(
						[
							'ATMInfo'     => [
								'BankCode'   => '812',
								'vAccount'   => '9103522175887271',
								'ExpireDate' => \str_replace( '-', '/', $d ),
							],
							'CVSInfo'     => [
								'PaymentNo'  => '',
								'ExpireDate' => '',
							],
							'BarcodeInfo' => null,
						]
					);
				},
			],
			'藍新'       => [
				'newebpay_mpg',
				static fn ( \WC_Order $o, string $d ) => ( new MpgMetaKeys( $o ) )->update_payment_info(
					[
						'PaymentType' => 'VACC',
						'BankCode'    => '017',
						'CodeNo'      => '9876543210123456',
						'ExpireDate'  => $d,
						'ExpireTime'  => '23:59:59',
					]
				),
			],
			'PAYUNi'   => [
				'payuni_upp',
				static fn ( \WC_Order $o, string $d ) => ( new PayuniMetaKeys( $o ) )->update_payment_info(
					[
						'PaymentType' => '3',
						'PayNo'       => 'CVS123456789',
						'ExpireDate'  => "{$d} 23:59:59",
					]
				),
			],
			'黑貓PAY'    => [
				'tcat_pay',
				static function ( \WC_Order $o, string $d ): void {
					( new TcatPayMetaKeys( $o ) )->update_method( 'cvs_ibon' );
					( new TcatPayMetaKeys( $o ) )->update_payment_info(
						[
							'ibon_code'   => 'IBON123',
							'expire_date' => $d,
						]
					);
				},
			],
		];
	}

	/**
	 * 取號時距期限已不足 24 小時、沒有期限、或期限格式無法確認的付款方式 → 不排程
	 *
	 * @group edge
	 */
	public function test_不足24小時或無法確認期限不排程(): void {
		foreach ( [ self::taipei( 23 * HOUR_IN_SECONDS ), self::taipei( -DAY_IN_SECONDS ), '', '稍後' ] as $expire ) {
			$order = $this->create_order();
			( new EcpayMetaKeys( $order ) )->update_payment_info( self::ecpay_atm( $expire ) );
			$this->assertSame( [], self::get_schedules( $order ), "期限：{$expire}" );
		}

		$paynow = $this->create_order( 'paynow' );
		( new PaynowMetaKeys( $paynow ) )->update_payment_info( [ 'ExpireDate' => self::taipei( 3 * DAY_IN_SECONDS ) ] );
		$this->assertSame( [], self::get_schedules( $paynow ) );
	}

	/**
	 * 重新取號 → 以新期限重排，舊排程不留；新期限不足 24 小時也要清掉舊排程
	 *
	 * @group happy
	 */
	public function test_重新取號以新期限重排(): void {
		$order = $this->create_order();
		$meta  = new EcpayMetaKeys( $order );
		$meta->update_payment_info( self::ecpay_atm( self::taipei( 3 * DAY_IN_SECONDS ) ) );
		$first = self::get_schedules( $order );

		$meta->update_payment_info( self::ecpay_atm( self::taipei( 5 * DAY_IN_SECONDS ), '1111222233334444' ) );
		$second = self::get_schedules( $order );
		$this->assertCount( 1, $first );
		$this->assertCount( 1, $second );
		$this->assertEqualsWithDelta( 2 * DAY_IN_SECONDS, $second[0] - $first[0], 5 );

		$meta->update_payment_info( self::ecpay_atm( self::taipei( HOUR_IN_SECONDS ), '5555' ) );
		$this->assertSame( [], self::get_schedules( $order ) );
	}

	/**
	 * 藍新重新取號（新編號）要更新號碼與期限並重排；同一通知重送、舊編號通知不可蓋掉
	 *
	 * @group happy
	 */
	public function test_藍新重新取號更新資訊並重排(): void {
		$order = $this->create_order( 'newebpay_mpg' );
		$meta  = new MpgMetaKeys( $order );
		$send  = static function ( string $order_no, string $code, int $offset ) use ( $order ): void {
			( new MpgStatusManager(
				[
					'Status'  => 'SUCCESS',
					'Message' => '取號成功',
					'Result'  => [
						'MerchantOrderNo' => $order_no,
						'PaymentType'     => 'VACC',
						'BankCode'        => '017',
						'CodeNo'          => $code,
						'ExpireDate'      => self::taipei( $offset, 'Y-m-d' ),
						'ExpireTime'      => '23:59:59',
					],
				],
				$order
			) )->update_order_status();
		};

		$meta->update_order_no( 'A1' );
		$send( 'A1', '1111', 3 * DAY_IN_SECONDS );
		$first = self::get_schedules( $order );

		$meta->update_order_no( 'A2' );
		$send( 'A2', '2222', 5 * DAY_IN_SECONDS );
		$this->assertSame( '2222', $meta->get_payment_info()['CodeNo'] );
		$this->assertSame( [ $first[0] + 2 * DAY_IN_SECONDS ], self::get_schedules( $order ) );

		$send( 'A1', '1111', 3 * DAY_IN_SECONDS );
		$this->assertSame( '2222', $meta->get_payment_info()['CodeNo'], '舊編號的重送不可蓋掉新號碼' );
		$this->assertSame( [ $first[0] + 2 * DAY_IN_SECONDS ], self::get_schedules( $order ) );
		$this->assertSame( 'pending', $order->get_status() );
	}

	// ========== 寄送 ==========

	/**
	 * 到期執行剛好寄一封，重複執行不再寄；HPOS 與傳統訂單儲存皆可
	 *
	 * @group happy
	 * @dataProvider order_storage_modes
	 *
	 * @param bool $hpos 是否使用 HPOS
	 */
	public function test_剛好寄一封( bool $hpos ): void {
		$storage = static fn (): string => $hpos ? 'yes' : 'no';
		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $storage );
		try {
			$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
			$order = $this->create_order();
			( new EcpayMetaKeys( $order ) )->update_payment_info( self::ecpay_atm( self::taipei( 3 * DAY_IN_SECONDS ) ) );
			$this->assertCount( 1, self::get_schedules( $order ) );

			// 時間到之前被執行（例：後台手動執行）→ 不寄，改排回正確時間
			\do_action( PaymentReminderJob::HOOK, $order->get_id() );
			$this->assertCount( 0, $this->mails );
			$this->assertCount( 1, self::get_schedules( $order ) );

			$order->update_meta_data( '_pc_ecpay_payment_info', self::ecpay_atm( self::taipei( 24 * HOUR_IN_SECONDS - 5 ) ) );
			$order->save();
			\do_action( PaymentReminderJob::HOOK, $order->get_id() );
			\do_action( PaymentReminderJob::HOOK, $order->get_id() );

			$this->assertCount( 1, $this->mails );
			$this->assertSame( 'buyer@example.com', $this->mails[0]['to'] );
			$notes = \array_filter( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), static fn ( $note ): bool => \str_contains( $note->content, '已寄出繳費提醒信' ) );
			$this->assertCount( 1, $notes );
		} finally {
			\remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $storage );
		}
	}

	/** @return array<string, array{bool}> */
	public static function order_storage_modes(): array {
		return [
			'傳統' => [ false ],
			'HPOS' => [ true ],
		];
	}

	/**
	 * 重新取號後，新號碼可再寄一封
	 *
	 * @group happy
	 */
	public function test_重新取號後新號碼可再提醒一次(): void {
		$order = $this->create_due_order();
		PaymentReminderJob::run( $order->get_id() );

		$order = \wc_get_order( $order->get_id() );
		$order->update_meta_data( '_pc_ecpay_payment_info', self::ecpay_atm( self::taipei( 20 * HOUR_IN_SECONDS ), '7777' ) );
		$order->save();
		PaymentReminderJob::run( $order->get_id() );
		PaymentReminderJob::run( $order->get_id() );

		$this->assertCount( 2, $this->mails );
		$this->assertStringContainsString( '7777', $this->mails[1]['message'] );
	}

	/**
	 * 寄出前重新確認：已付款 / 已取消 / 改用其他付款方式 / 期限已過 / 訂單已刪除 → 不寄
	 *
	 * @group edge
	 */
	public function test_狀態改變後不寄(): void {
		$changes = [
			'已付款'      => static fn ( \WC_Order $o ) => $o->set_status( 'processing' ),
			'已取消'      => static fn ( \WC_Order $o ) => $o->set_status( 'cancelled' ),
			'改用貨到付款'   => static fn ( \WC_Order $o ) => $o->set_payment_method( 'cod' ),
			'改用另一家未取號' => static fn ( \WC_Order $o ) => $o->set_payment_method( 'newebpay_mpg' ),
			'期限已過'     => static fn ( \WC_Order $o ) => $o->update_meta_data( '_pc_ecpay_payment_info', self::ecpay_atm( self::taipei( -60 ) ) ),
			'沒有 email' => static fn ( \WC_Order $o ) => $o->set_billing_email( '' ),
		];
		foreach ( $changes as $name => $change ) {
			$order = $this->create_due_order();
			$change( $order );
			$order->save();
			$this->mails = []; // 改狀態時 WooCommerce 自己會寄信，不計入
			PaymentReminderJob::run( $order->get_id() );
			$this->assertCount( 0, $this->mails, $name );
		}

		PaymentReminderJob::run( 99999999 );
		$this->assertCount( 0, $this->mails );
	}

	/**
	 * 同一付款方式內改刷卡（站內付 / 黑貓PAY）時，舊的取號資訊不算
	 *
	 * @group edge
	 */
	public function test_同付款方式改刷卡視為沒有取號(): void {
		foreach ( [ 'ecpay_ecpg', 'tcat_pay' ] as $gateway ) {
			$order = $this->create_order( $gateway );
			self::supported_gateways()[ 'ecpay_ecpg' === $gateway ? '綠界站內付' : '黑貓PAY' ][1]( $order, self::taipei( 3 * DAY_IN_SECONDS, 'Y-m-d' ) );
			$this->assertNotNull( PaymentInfoResolver::from_order( $order ), $gateway );

			'ecpay_ecpg' === $gateway ? ( new EcpgMetaKeys( $order ) )->update_payment( 'Credit' ) : ( new TcatPayMetaKeys( $order ) )->update_method( 'credit' );
			$this->assertNull( PaymentInfoResolver::from_order( $order ), $gateway );
		}
	}

	/**
	 * 信件關閉時不寄也不標記，之後開啟仍可寄
	 *
	 * @group edge
	 */
	public function test_信件關閉時不寄(): void {
		$order = $this->create_due_order();
		$this->set_email_settings( [ 'enabled' => 'no' ] );
		PaymentReminderJob::run( $order->get_id() );
		$this->assertCount( 0, $this->mails );

		$this->set_email_settings( [ 'enabled' => 'yes' ] );
		PaymentReminderJob::run( $order->get_id() );
		$this->assertCount( 1, $this->mails );
	}

	// ========== 預設開關 ==========

	/**
	 * 新安裝預設開啟；既有網站升級後預設關閉；判定只做一次；已存過的設定優先
	 *
	 * @group happy
	 */
	public function test_新安裝預設開啟既有網站預設關閉(): void {
		$reset = static function (): void {
			\delete_option( PaymentReminderJob::DEFAULT_ENABLED_OPTION );
			\delete_option( TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION );
			\delete_option( 'woocommerce_checkout_enhancement_settings' );
		};
		$order = $this->create_due_order();

		// 新安裝：啟用外掛時就會寫入的 option 不算既有網站
		$reset();
		\update_option( 'power_checkout_ecpay_shared_logistics', 'yes' );
		\update_option( 'power_checkout_slp_reconcile_enabled', 'yes' );
		PaymentReminderJob::resolve_default_enabled();
		TwoColumnLayoutService::resolve_default_for_existing_site();
		$this->set_email_settings( null );
		$this->assertTrue( $this->get_email()->is_enabled() );

		// 之後的請求（旗標、設定都有了）不會被改判成既有網站
		$this->enable_provider( 'ecpay_aio' );
		PaymentReminderJob::resolve_default_enabled();
		$this->set_email_settings( null );
		$this->assertTrue( $this->get_email()->is_enabled() );
		\delete_option( 'woocommerce_ecpay_aio_settings' );

		// 既有網站的三種痕跡
		$traces = [
			static fn () => \update_option( TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION, 'yes' ),
			static fn () => \update_option( 'woocommerce_checkout_enhancement_settings', [ 'tw_address' => 'no' ] ),
			static fn () => \update_option( 'woocommerce_ecpay_aio_settings', [ 'enabled' => 'no' ] ),
		];
		foreach ( $traces as $index => $trace ) {
			$reset();
			$trace();
			PaymentReminderJob::resolve_default_enabled();
			$this->set_email_settings( null );
			$this->assertFalse( $this->get_email()->is_enabled(), "痕跡 {$index}" );
			PaymentReminderJob::run( $order->get_id() );
			$this->assertCount( 0, $this->mails );
		}

		// 尚未判定（option 不存在）也視為關閉
		$reset();
		$this->set_email_settings( null );
		$this->assertFalse( $this->get_email()->is_enabled() );

		// 管理員自行開啟
		$this->set_email_settings( [ 'enabled' => 'yes' ] );
		$this->assertTrue( $this->get_email()->is_enabled() );
	}

	/**
	 * 判定須早於兩欄結帳寫入旗標，否則新安裝會被誤判
	 *
	 * @group smoke
	 */
	public function test_hook註冊與順序(): void {
		$reminder = \has_action( 'init', [ PaymentReminderJob::class, 'resolve_default_enabled' ] );
		$layout   = \has_action( 'init', [ TwoColumnLayoutService::class, 'resolve_default_for_existing_site' ] );
		$this->assertIsInt( $reminder );
		$this->assertLessThan( $layout, $reminder );
		$this->assertNotFalse( \has_action( PaymentReminderJob::HOOK, [ PaymentReminderJob::class, 'run' ] ) );
	}

	// ========== 信件內容 ==========

	/**
	 * 內容含付款方式、銀行代碼、帳號、期限、訂單連結；空欄位不顯示；自訂主旨與內文生效
	 *
	 * @group happy
	 */
	public function test_信件內容(): void {
		$this->set_email_settings(
			[
				'enabled' => 'yes',
				'subject' => '訂單 {order_number} 期限 {payment_deadline}',
				'intro'   => '自訂內文 {order_number}',
			]
		);
		$order  = $this->create_due_order();
		$expire = PaymentInfoResolver::from_order( $order )->expire;
		PaymentReminderJob::run( $order->get_id() );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( "訂單 {$order->get_order_number()} 期限 {$expire}", $this->mails[0]['subject'] );
		$message = $this->mails[0]['message'];
		foreach ( [ "自訂內文 {$order->get_order_number()}", 'ATM 虛擬帳號', '銀行代碼', '812', '轉帳帳號', '9103522175887271', '繳費期限', $expire, 'order-received', $order->get_order_key() ] as $text ) {
			$this->assertStringContainsString( $text, $message );
		}
		foreach ( [ '繳費超商', '條碼一', '繳費代碼' ] as $text ) {
			$this->assertStringNotContainsString( $text, $message );
		}
	}

	/**
	 * 會員的訂單連結到「我的帳號」；純文字版內容完整且不含 HTML；金流回傳值須 escape
	 *
	 * @group security
	 */
	public function test_純文字版與跳脫(): void {
		$user_id = self::factory()->user->create();
		$order   = $this->create_due_order();
		$order->set_customer_id( $user_id );
		$order->update_meta_data( '_pc_ecpay_payment_info', self::ecpay_atm( self::taipei( 20 * HOUR_IN_SECONDS ), '<script>alert(1)</script>' ) );
		$order->save();

		$email = $this->get_email();
		$email->set_object( $order );
		$html = $email->get_content_html();
		$this->assertStringNotContainsString( '<script>alert', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
		$this->assertStringContainsString( \esc_url( $order->get_view_order_url() ), $html );

		$order->update_meta_data( '_pc_ecpay_payment_info', self::ecpay_atm( self::taipei( 20 * HOUR_IN_SECONDS ) ) );
		$plain = $email->get_content_plain();
		$this->assertStringContainsString( '轉帳帳號：9103522175887271', $plain );
		$this->assertStringContainsString( $order->get_view_order_url(), $plain );
		$this->assertStringNotContainsString( '<table', $plain );
	}

	/**
	 * 後台信件預覽（假訂單沒有取號）顯示範例，不出錯；一般情況不會帶出範例
	 *
	 * @group edge
	 */
	public function test_後台預覽顯示範例(): void {
		$email = $this->get_email();
		$email->set_object( $this->create_order( 'cod' ) );
		$this->assertStringNotContainsString( '1234567890123456', $email->get_content_html() );

		\add_filter( 'woocommerce_is_email_preview', '__return_true' );
		$html = $email->get_content_html();
		\remove_filter( 'woocommerce_is_email_preview', '__return_true' );
		$this->assertStringContainsString( '1234567890123456', $html );
	}
}
