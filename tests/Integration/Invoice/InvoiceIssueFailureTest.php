<?php
/**
 * 發票開立失敗：記錄、通知、訂單列表（issue #150）
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice;

use Automattic\WooCommerce\Utilities\OrderUtil;
use J7\PowerCheckout\Domains\Checkout\Services\TwoColumnLayoutService;
use J7\PowerCheckout\Domains\Invoice\Amego\Services\AmegoProvider;
use J7\PowerCheckout\Domains\Invoice\Ecpay\Services\EcpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Ezpay\Services\EzpayInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\Paynow\Services\PaynowInvoiceProvider;
use J7\PowerCheckout\Domains\Invoice\ProviderRegister;
use J7\PowerCheckout\Domains\Invoice\Shared\Emails\InvoiceIssueFailedEmail;
use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceApiService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceFailureDefaults;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceIssueFailureService;
use J7\PowerCheckout\Domains\Invoice\Shared\Services\InvoiceOrderList;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\Invoice\Doubles\StubInvoiceProvider;
use Tests\Integration\TestCase;

/**
 * 發票開立失敗
 *
 * @group integration
 * @group invoice
 */
final class InvoiceIssueFailureTest extends TestCase {

	private const EMAIL_OPTION = 'woocommerce_pc_invoice_issue_failed_settings';

	/** @var array<int, array<string, mixed>> 攔截到的信 */
	private array $mails = [];

	public function set_up(): void {
		parent::set_up();
		$this->mails = [];
		\add_filter( 'pre_wp_mail', [ $this, 'capture_mail' ], 10, 2 );
		InvoiceIssueFailureService::register_hooks();
		\add_action( 'woocommerce_order_status_processing', [ ProviderRegister::class, 'auto_issue_wrapper' ] );
		$this->set_install( 'yes' );
	}

	public function tear_down(): void {
		\remove_filter( 'pre_wp_mail', [ $this, 'capture_mail' ] );
		\remove_filter( 'woocommerce_email_classes', [ InvoiceIssueFailureService::class, 'add_email_class' ] );
		\remove_action( 'woocommerce_order_status_processing', [ ProviderRegister::class, 'auto_issue_wrapper' ] );
		unset( $_GET['pc_invoice_filter'] );
		\delete_option( self::EMAIL_OPTION );
		\delete_option( InvoiceFailureDefaults::OPTION );
		parent::tear_down();
	}

	/** 訂單預設有金額：0 元訂單不需開立發票，不會走到失敗流程（見 ZeroAmountInvoiceTest） */
	protected function create_wc_order( array $args = [] ): \WC_Order {
		return parent::create_wc_order( $args + [ 'total' => '100' ] );
	}

	/** 攔截信件（只收本功能的信） */
	public function capture_mail( mixed $pre, array $atts ): bool {
		if (\str_contains( (string) $atts['subject'], '發票開立失敗' )) {
			$this->mails[] = $atts;
		}
		return true;
	}

	/** 設定新／舊站並重建信件物件 */
	private function set_install( string $is_new ): void {
		\update_option( InvoiceFailureDefaults::OPTION, $is_new );
		\WC()->mailer()->init();
	}

	private function use_provider( \Closure $on_issue, string $id = AmegoProvider::ID ): StubInvoiceProvider {
		$stub                            = new StubInvoiceProvider( $on_issue );
		ProviderUtils::$container[ $id ] = $stub;
		return $stub;
	}

	private function error( string $raw = '商品名稱過長', string $code = '15' ): \WP_Error {
		return NormalizedError::from( ErrorCode::PROVIDER, '開立發票失敗', [ 'raw_code' => $code, 'raw_message' => $raw ] );
	}

	private function failure( \WC_Order $order ): array {
		return ( new MetaKeys( \wc_get_order( $order->get_id() ) ) )->get_issue_failure();
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_服務商回錯誤會記錄狀態原因時間並寄信(): void {
		$this->use_provider( fn() => $this->error() );
		$order = $this->create_wc_order( [ 'status' => 'pending' ] );
		$order->update_status( 'processing' );

		$this->assertSame( 'processing', \wc_get_order( $order->get_id() )->get_status() );
		$failure = $this->failure( $order );
		$this->assertSame( '開立發票失敗（15）：商品名稱過長', $failure['reason'] );
		$this->assertSame( 'PROVIDER', $failure['error_code'] );
		$this->assertEqualsWithDelta( \time(), $failure['failed_at'], 5 );

		$this->assertCount( 1, $this->mails );
		$this->assertSame( \get_option( 'admin_email' ), $this->mails[0]['to'] );
		$body = (string) $this->mails[0]['message'];
		$this->assertStringContainsString( '#' . $order->get_order_number(), $body );
		$this->assertStringContainsString( '商品名稱過長', $body );
		$this->assertStringContainsString( '請儘快補開', $body );
		$this->assertStringContainsString( \wc_get_order( $order->get_id() )->get_edit_order_url(), \html_entity_decode( $body ) );
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_程式丟例外也會記錄且不中斷訂單狀態(): void {
		$this->use_provider( static fn() => throw new \TypeError( 'boom detail' ) );
		$order = $this->create_wc_order( [ 'status' => 'pending' ] );
		$order->update_status( 'processing' );

		$order = \wc_get_order( $order->get_id() );
		$this->assertSame( 'processing', $order->get_status() );
		$this->assertSame( 'UNKNOWN', $this->failure( $order )['error_code'] );
		$this->assertStringContainsString( 'boom detail', $this->failure( $order )['reason'] );
		$this->assert_order_note_contains( $order, '自動開立發票失敗' );
		$this->assertCount( 1, $this->mails );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_寄信過程出錯不影響付款流程(): void {
		$this->use_provider( fn() => $this->error() );
		$boom = static fn() => throw new \RuntimeException( 'smtp' );
		\add_filter( 'woocommerce_mail_callback', $boom );
		$order = $this->create_wc_order( [ 'status' => 'pending' ] );
		InvoiceIssueFailureService::record( $order, $this->error(), 'amego' );
		\remove_filter( 'woocommerce_mail_callback', $boom );

		$this->assertNotEmpty( $this->failure( $order ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_相同原因不重複寄信_不同原因會寄_補開成功後重新計算(): void {
		$result = $this->error( '逾時 09:00:01' );
		$stub   = $this->use_provider( static function () use ( &$result ) { return $result; } );
		$order  = $this->create_wc_order( [ 'status' => 'pending' ] );
		$issue  = static fn() => InvoiceIssueFailureService::issue( $stub, \wc_get_order( $order->get_id() ), 'amego' );

		$issue();
		$result = $this->error( '逾時 09:15:22' );
		$issue();
		$this->assertCount( 1, $this->mails, '只有時間不同＝相同原因' );

		$result = $this->error( '字軌用罄', '99' );
		$issue();
		$this->assertCount( 2, $this->mails );

		$result = [ 'no' => 'AB12345678' ];
		$issue();
		$this->assertSame( [], $this->failure( $order ) );
		foreach ([ '_pc_invoice_issue_failed', '_pc_invoice_issue_failure', '_pc_invoice_issue_failure_notified' ] as $key) {
			$this->assertFalse( \wc_get_order( $order->get_id() )->meta_exists( $key ), $key );
		}

		// 作廢後補開又因同樣原因失敗：是新的一次失敗，要再通知
		$fresh = \wc_get_order( $order->get_id() );
		( new MetaKeys( $fresh ) )->clear_data();
		$result = $this->error( '字軌用罄', '99' );
		$issue();
		$this->assertCount( 3, $this->mails );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_多家服務商只要一家成功就不算失敗(): void {
		$this->use_provider( fn() => $this->error(), AmegoProvider::ID );
		$this->use_provider( static fn() => [ 'no' => 'AB12345678' ], EcpayInvoiceProvider::ID );
		$order = $this->create_wc_order( [ 'status' => 'pending' ] );
		$order->update_status( 'processing' );

		$this->assertSame( [], $this->failure( $order ) );
		$this->assertCount( 0, $this->mails );
	}

	/**
	 * @test
	 * @group error
	 */
	public function test_後台手動開立失敗會記錄_補開成功後清除(): void {
		$result = null;
		$this->use_provider( static function () use ( &$result ) { return $result ?? throw new \RuntimeException( 'secret-path' ); } );
		$order   = $this->create_wc_order( [ 'status' => 'processing' ] );
		$request = new \WP_REST_Request( 'POST' );
		$request->set_url_params( [ 'id' => (string) $order->get_id() ] );
		$request->set_body_params( [ 'provider' => 'amego', 'invoiceType' => 'individual', 'individual' => 'cloud' ] );

		$response = InvoiceApiService::instance()->post_issue_with_id_callback( $request );
		$this->assertSame( 500, $response->get_status() );
		$this->assertStringNotContainsString( 'secret-path', (string) \wp_json_encode( $response->get_data() ) );
		$this->assertNotEmpty( $this->failure( $order ) );

		$result = [ 'no' => 'AB12345678' ];
		$this->assertSame( 200, InvoiceApiService::instance()->post_issue_with_id_callback( $request )->get_status() );
		$this->assertSame( [], $this->failure( $order ) );
	}

	/** @return array<string, array{0: string, 1: class-string}> */
	public function providers(): array {
		return [
			'amego'  => [ AmegoProvider::ID, AmegoProvider::class ],
			'ecpay'  => [ EcpayInvoiceProvider::ID, EcpayInvoiceProvider::class ],
			'ezpay'  => [ EzpayInvoiceProvider::ID, EzpayInvoiceProvider::class ],
			'paynow' => [ PaynowInvoiceProvider::ID, PaynowInvoiceProvider::class ],
		];
	}

	/**
	 * @test
	 * @group security
	 * @dataProvider providers
	 * @param class-string $class_name 服務商類別
	 */
	public function test_公司發票統編空白不送出並標為失敗( string $id, string $class_name ): void {
		$this->enable_provider( $id, [ 'mode' => 'test' ] );
		$requests = 0;
		$spy      = static function ( $pre ) use ( &$requests ) { ++$requests; return $pre; };
		\add_filter( 'pre_http_request', $spy );

		$order = $this->create_wc_order( [ 'status' => 'pending' ] );
		( new MetaKeys( $order ) )->update_issue_params( [ 'provider' => $id, 'invoiceType' => 'company', 'companyName' => '測試公司', 'companyId' => '' ] );
		$result = InvoiceIssueFailureService::issue( $class_name::instance(), $order, $id );
		\remove_filter( 'pre_http_request', $spy );

		$this->assertWPError( $result );
		$this->assertSame( 0, $requests );
		$this->assertSame( '公司發票必須填寫統一編號', $this->failure( $order )['reason'] );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_新安裝預設寄信_既有網站預設不寄_自行設定優先(): void {
		$stub  = $this->use_provider( fn() => $this->error() );
		$issue = fn() => InvoiceIssueFailureService::issue( $stub, $this->create_wc_order(), 'amego' );

		$this->set_install( 'no' );
		$issue();
		$this->assertCount( 0, $this->mails, '既有網站不自動寄信' );

		\update_option( self::EMAIL_OPTION, [ 'enabled' => 'yes', 'recipient' => 'a@example.test,b@example.test' ] );
		$this->set_install( 'no' );
		$issue();
		$this->assertSame( 'a@example.test,b@example.test', \str_replace( ' ', '', $this->mails[0]['to'] ) );

		\update_option( self::EMAIL_OPTION, [ 'enabled' => 'no' ] );
		$this->set_install( 'yes' );
		$issue();
		$this->assertCount( 1, $this->mails, '新安裝自行關閉後不寄' );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_信件關閉時不標記已通知_開啟後仍會寄(): void {
		$stub  = $this->use_provider( fn() => $this->error() );
		$order = $this->create_wc_order();
		$this->set_install( 'no' );
		InvoiceIssueFailureService::issue( $stub, $order, 'amego' );
		$this->set_install( 'yes' );
		InvoiceIssueFailureService::issue( $stub, $order, 'amego' );
		$this->assertCount( 1, $this->mails );
	}

	/** @return array<string, array{0: string|null, 1: string}> */
	public function sites(): array {
		return [
			'全新安裝'      => [ null, 'yes' ],
			'用過兩欄式判定旗標' => [ TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION, 'no' ],
			'有發票設定'     => [ 'woocommerce_amego_settings', 'no' ],
			'有金流設定'     => [ 'woocommerce_payuni_upp_settings', 'no' ],
		];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider sites
	 */
	public function test_判定新安裝或既有網站( ?string $option, string $expected ): void {
		\delete_option( InvoiceFailureDefaults::OPTION );
		\delete_option( TwoColumnLayoutService::DEFAULT_RESOLVED_OPTION );
		$user_id = self::factory()->user->create();
		\update_user_meta( $user_id, 'managewoocommerce_page_wc-orderscolumnshidden', [ 'wc_actions' ] );
		if ($option) {
			\update_option( $option, [ 'enabled' => 'yes' ] );
		}

		InvoiceFailureDefaults::resolve();
		$this->assertSame( $expected, \get_option( InvoiceFailureDefaults::OPTION ) );
		$hidden = \get_user_meta( $user_id, 'managewoocommerce_page_wc-orderscolumnshidden', true );
		$this->assertSame( 'no' === $expected, \in_array( InvoiceOrderList::COLUMN, $hidden, true ) );

		// 只判定一次：之後設定了服務商，新安裝仍是新安裝；使用者打開欄位後也不會再被隱藏
		\update_user_meta( $user_id, 'managewoocommerce_page_wc-orderscolumnshidden', [] );
		\update_option( 'woocommerce_ezpay_settings', [ 'enabled' => 'yes' ] );
		InvoiceFailureDefaults::resolve();
		$this->assertSame( $expected, \get_option( InvoiceFailureDefaults::OPTION ) );
		$this->assertSame( [], \get_user_meta( $user_id, 'managewoocommerce_page_wc-orderscolumnshidden', true ) );
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_判定時機早於兩欄式旗標(): void {
		InvoiceFailureDefaults::register_hooks();
		$mine  = \has_action( 'init', [ InvoiceFailureDefaults::class, 'resolve' ] );
		$other = \has_action( 'init', [ TwoColumnLayoutService::class, 'resolve_default_for_existing_site' ] );
		$this->assertIsInt( $mine );
		$this->assertIsInt( $other );
		$this->assertLessThan( $other, $mine );
	}

	/**
	 * @test
	 * @group happy
	 */
	public function test_既有網站預設隱藏欄位_新安裝顯示(): void {
		foreach (InvoiceOrderList::SCREEN_IDS as $id) {
			$screen = \WP_Screen::get( $id );
			$this->set_install( 'no' );
			$this->assertContains( InvoiceOrderList::COLUMN, InvoiceOrderList::hide_column_by_default( [], $screen ) );
			$this->set_install( 'yes' );
			$this->assertNotContains( InvoiceOrderList::COLUMN, InvoiceOrderList::hide_column_by_default( [], $screen ) );
		}
		$this->assertSame( [ 'x' ], InvoiceOrderList::hide_column_by_default( [ 'x' ], \WP_Screen::get( 'edit-post' ) ) );
	}

	/** @return array<string, array{bool}> */
	public static function order_storage_modes(): array {
		return [ '傳統' => [ false ], 'HPOS' => [ true ] ];
	}

	/**
	 * @test
	 * @group happy
	 * @dataProvider order_storage_modes
	 */
	public function test_篩選只列出失敗訂單_有失敗才出現( bool $hpos ): void {
		$storage = static fn(): string => $hpos ? 'yes' : 'no';
		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $storage );
		try {
			$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
			$render = static function (): string {
				\ob_start();
				InvoiceOrderList::render_filter( 'shop_order' );
				return (string) \ob_get_clean();
			};
			$list   = static function () use ( $hpos ): array {
				if ($hpos) {
					return \wc_get_orders( InvoiceOrderList::filter_query( [ 'limit' => 20, 'return' => 'ids', 'type' => 'shop_order' ] ) );
				}
				$GLOBALS['pagenow'] = 'edit.php';
				$args               = InvoiceOrderList::filter_legacy_request( [ 'post_type' => 'shop_order', 'post_status' => 'any' ] );
				return ( new \WP_Query( $args + [ 'fields' => 'ids' ] ) )->posts;
			};

			$ok     = $this->create_wc_order( [ 'status' => 'processing' ] );
			$failed = $this->create_wc_order( [ 'status' => 'processing' ] );
			$this->assertSame( '', $render(), '沒有失敗訂單時不出現' );

			InvoiceIssueFailureService::record( $failed, $this->error(), 'amego' );
			$this->assertStringContainsString( '發票開立失敗', $render() );
			$this->assertContains( $ok->get_id(), \array_map( 'intval', $list() ), '未篩選時列出全部' );

			$_GET['pc_invoice_filter'] = 'failed';
			$this->assertSame( [ $failed->get_id() ], \array_map( 'intval', $list() ) );

			( new MetaKeys( $failed ) )->update_issued_data( [ 'no' => 'AB12345678' ] );
			$this->assertSame( [], $list(), '補開成功後不再出現' );
			unset( $_GET['pc_invoice_filter'] );
			$this->assertSame( '', $render() );
		} finally {
			\remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $storage );
			$GLOBALS['pagenow'] = 'index.php';
		}
	}

	/**
	 * @test
	 * @group edge
	 * @dataProvider order_storage_modes
	 */
	public function test_不需補開的訂單不列入篩選_恢復後重新出現( bool $hpos ): void {
		$storage = static fn(): string => $hpos ? 'yes' : 'no';
		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $storage );
		try {
			$this->assertSame( $hpos, OrderUtil::custom_orders_table_usage_is_enabled() );
			// 回傳 [ 訂單 ID 清單, 總筆數 ]
			$search  = static function ( string $status = '' ) use ( $hpos ): array {
				$_GET['pc_invoice_filter'] = 'failed';
				if ($hpos) {
					$args   = [ 'limit' => 20, 'return' => 'ids', 'type' => 'shop_order', 'paginate' => true, 'status' => $status ? [ $status ] : \array_keys( \wc_get_order_statuses() ) ];
					$result = \wc_get_orders( InvoiceOrderList::filter_query( $args ) );
					return [ \array_map( 'intval', $result->orders ), (int) $result->total ];
				}
				$GLOBALS['pagenow'] = 'edit.php';
				$query              = new \WP_Query( InvoiceOrderList::filter_legacy_request( [ 'post_type' => 'shop_order', 'post_status' => $status ] ) + [ 'fields' => 'ids' ] );
				return [ \array_map( 'intval', $query->posts ), (int) $query->found_posts ];
			};
			$visible = static function (): bool {
				unset( $_GET['pc_invoice_filter'] );
				\ob_start();
				InvoiceOrderList::render_filter( 'shop_order' );
				return '' !== \ob_get_clean();
			};

			$order = $this->create_wc_order( [ 'status' => 'processing' ] );
			$order->set_total( '100' );
			$order->save();
			InvoiceIssueFailureService::record( $order, $this->error(), 'amego' );
			$id = $order->get_id();

			// 部分退款不改變訂單狀態，仍需補開
			$this->assertNotWPError( \wc_create_refund( [ 'order_id' => $id, 'amount' => '30' ] ) );
			$this->assertSame( [ [ $id ], 1 ], $search() );
			$this->assertSame( [ [ $id ], 1 ], $search( 'wc-processing' ) );
			$this->assertTrue( $visible() );

			foreach ([ 'cancelled', 'failed' ] as $status) {
				\wc_get_order( $id )->update_status( $status );
				$this->assertSame( [ [], 0 ], $search(), $status );
				$this->assertSame( [ [], 0 ], $search( "wc-{$status}" ), "{$status} 分頁" );
				$this->assertFalse( $visible(), $status );
				$this->assertSame( '商品名稱過長', \substr( $this->failure( $order )['reason'], -18 ), '失敗紀錄保留' );

				\ob_start();
				InvoiceIssueFailureService::render_notice( \wc_get_order( $id ) );
				$notice = (string) \ob_get_clean();
				$this->assertStringContainsString( '商品名稱過長', $notice );
				$this->assertStringNotContainsString( '請儘快補開', $notice );

				\wc_get_order( $id )->update_status( 'on-hold' );
				$this->assertSame( [ [ $id ], 1 ], $search(), "{$status} 恢復後重新出現" );
				$this->assertTrue( $visible() );
			}

			// 垃圾桶
			\wc_get_order( $id )->delete( false );
			$this->assertSame( [ [], 0 ], $search() );
			$this->assertSame( [ [], 0 ], $search( 'trash' ) );
			$this->assertFalse( $visible() );
			$trashed = \wc_get_order( $id );
			$trashed->set_status( 'on-hold' );
			$trashed->save();

			// 退完剩餘金額 = 全額退款，WooCommerce 會轉為 refunded
			$this->assertNotWPError( \wc_create_refund( [ 'order_id' => $id, 'amount' => '70' ] ) );
			$this->assertSame( 'refunded', \wc_get_order( $id )->get_status() );
			$this->assertSame( [ [], 0 ], $search() );
			$this->assertFalse( $visible() );
		} finally {
			\remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', $storage );
			$GLOBALS['pagenow'] = 'index.php';
		}
	}

	/**
	 * @test
	 * @group security
	 */
	public function test_欄位與訂單方塊顯示原因並跳脫(): void {
		$order = $this->create_wc_order();
		InvoiceIssueFailureService::record( $order, $this->error( '名稱含 <b>x</b> "&' ), 'amego' );

		foreach ([ static fn() => InvoiceOrderList::render_column( InvoiceOrderList::COLUMN, $order ), static fn() => InvoiceIssueFailureService::render_notice( $order ) ] as $render) {
			\ob_start();
			$render();
			$html = (string) \ob_get_clean();
			$this->assertStringContainsString( '開立失敗', $html );
			$this->assertStringContainsString( '名稱含 x &quot;&amp;', $html );
		}
	}

	/**
	 * @test
	 * @group edge
	 */
	public function test_純文字信件網址不跳脫(): void {
		$this->use_provider( fn() => $this->error() );
		\update_option( self::EMAIL_OPTION, [ 'enabled' => 'yes', 'email_type' => 'plain' ] );
		$this->set_install( 'yes' );
		InvoiceIssueFailureService::record( $this->create_wc_order(), $this->error(), 'amego' );
		$this->assertStringContainsString( '請儘快補開', $this->mails[0]['message'] );
		$this->assertStringNotContainsString( '&amp;', $this->mails[0]['message'] );
		$this->assertArrayHasKey( InvoiceIssueFailedEmail::KEY, \WC()->mailer()->get_emails() );
	}
}
