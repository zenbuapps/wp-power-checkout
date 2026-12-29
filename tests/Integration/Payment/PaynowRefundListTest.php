<?php
/**
 * PayNow 退款清單翻頁與「HTTP 200 + status 400」的拒絕
 *
 * 回應格式取自 PayNow 沙盒的實際回應（編號與金額是虛構的）：
 * - 清單的 paginate 一律是 total_count 0、total_page 0，不論實際有幾筆
 * - 拒絕是 HTTP 200，外層 status 400、type rejected，退款編號在 result.uuid
 *
 * @group paynow
 * @group payment
 */

declare(strict_types=1);

namespace Tests\Integration\Payment;

use Automattic\WooCommerce\Utilities\OrderUtil;
use J7\PowerCheckout\Domains\Payment\Paynow\DTOs\PaynowSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Paynow\Http\PaynowRestClient;
use J7\PowerCheckout\Domains\Payment\Paynow\Managers\RefundManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Exceptions\PaynowApiException;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/** PayNow 退款清單與拒絕回應（HPOS 開；關閉時由 PaynowRefundListLegacyStorageTest 跑同一組） */
class PaynowRefundListTest extends TestCase {

	private const INTENT = 'pp_refund_list_test';
	private const REJECT = '退款失敗：退款失敗：此交易目前不支援部分退款，請足額退款。';

	/** @var array<int, array<string, mixed>> 平台上的退款（新到舊） */
	private array $platform = [];

	/** @var array<int, mixed> 接下來每次送出退款時平台的反應 */
	private array $next = [];

	/** @var array<int, array<string, mixed>> 送出的退款請求 */
	private array $sent = [];

	/** @var array<int, int> 讀過的清單頁數 */
	private array $pages = [];

	/** @var callable|null 指定某頁的回應：fn( int $page, array $items ): mixed，null = 照常 */
	private $on_page = null;

	/** @var callable|null 清單的 paginate：fn( int $page ): array|null */
	private $paginate = null;

	/** @return bool 這組測試的訂單儲存方式 */
	protected function is_hpos(): bool {
		return true;
	}

	/** @return string 切換訂單儲存方式 */
	public function storage_option(): string {
		return $this->is_hpos() ? 'yes' : 'no';
	}

	/** 啟用 PayNow，攔截所有連線 */
	protected function configure_dependencies(): void {
		\add_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'storage_option' ] );
		ProviderUtils::update_option(
			PaynowSettingsDTO::ID,
			[
				'enabled'     => 'yes',
				'mode'        => 'test',
				'public_key'  => 'pk',
				'private_key' => 'sk_test_refund_list',
			]
		);
		\add_filter( 'pre_http_request', [ $this, 'mock_http' ], 10, 3 );
		\add_action( 'woocommerce_order_status_changed', [ PaynowGateway::class, 'remember_status_before_refund' ], 10, 3 );
		\add_action( 'woocommerce_order_refunded', [ PaynowGateway::class, 'handle_payment_gateway_refund' ], 10, 2 );
	}

	/** 清理 */
	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'mock_http' ], 10 );
		\remove_action( 'woocommerce_order_status_changed', [ PaynowGateway::class, 'remember_status_before_refund' ], 10 );
		\remove_action( 'woocommerce_order_refunded', [ PaynowGateway::class, 'handle_payment_gateway_refund' ], 10 );
		\delete_option( ProviderUtils::get_option_name( PaynowSettingsDTO::ID ) );
		\remove_filter( 'pre_option_woocommerce_custom_orders_table_enabled', [ $this, 'storage_option' ] );
		parent::tear_down();
	}

	/**
	 * 模擬 PayNow
	 *
	 * @param mixed                $pre  預設值
	 * @param array<string, mixed> $args 請求參數
	 * @param string               $url  網址
	 * @return mixed
	 */
	public function mock_http( mixed $pre, array $args, string $url ): mixed {
		if ( ! \str_contains( $url, 'paynow.com.tw' ) ) {
			return $pre;
		}
		if ( 'POST' === $args['method'] ) {
			$body         = (array) \json_decode( (string) $args['body'], true );
			$this->sent[] = $body;
			$next         = \array_shift( $this->next ) ?? 'success';
			if ( \is_callable( $next ) ) {
				return $next( (float) $body['amount'], $args );
			}
			// timeout-*：平台有處理（success / rejected）或沒收到（lost），但我們沒拿到回應
			$is_timeout = \str_starts_with( $next, 'timeout-' );
			$status     = \str_replace( 'timeout-', '', $next );
			$refund     = $this->dto( (float) $body['amount'], $status );
			if ( 'lost' !== $status ) {
				\array_unshift( $this->platform, $refund );
			}
			if ( $is_timeout ) {
				return new \WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
			}
			return 'rejected' === $status ? $this->rejected( $refund ) : $this->http( $this->envelope( $refund ) );
		}
		if ( 1 === \preg_match( '#/refunds/([^/?]+)$#', $url, $matches ) ) {
			$index = \array_search( $matches[1], \array_column( $this->platform, 'uuid' ), true );
			\assert( false !== $index );
			return $this->http( $this->envelope( $this->platform[ $index ] ) );
		}
		\parse_str( (string) \wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$page          = (int) $query['Page'];
		$limit         = (int) $query['Limit'];
		$this->pages[] = $page;
		$items         = \array_slice( $this->platform, ( $page - 1 ) * $limit, $limit );
		$custom        = null !== $this->on_page ? ( $this->on_page )( $page, $items ) : null;
		return $custom ?? $this->list_response( $items, $page );
	}

	/**
	 * 清單的一頁
	 *
	 * @param array<mixed> $items 內容
	 * @param int          $page  頁數
	 * @return array<string, mixed>
	 */
	private function list_response( array $items, int $page ): array {
		$paginate = null !== $this->paginate ? ( $this->paginate )( $page ) : [
			'total_count' => 0,
			'total_page'  => 0,
			'page'        => $page,
			'limit'       => 50,
		];
		return $this->http( [ 'paginate' => $paginate ] + $this->envelope( $items ) );
	}

	/**
	 * 一筆退款
	 *
	 * @param float  $amount     金額
	 * @param string $status     狀態
	 * @param string $intent     付款意圖
	 * @param int    $created_at 建立時間（0 = 現在）
	 * @return array<string, mixed>
	 */
	private function dto( float $amount, string $status, string $intent = self::INTENT, int $created_at = 0 ): array {
		return [
			'uuid'            => 'rf_' . \bin2hex( \random_bytes( 8 ) ),
			'paymentNo'       => 'PCN1',
			'paymentIntentId' => $intent,
			'amount'          => $amount,
			'currency'        => 'TWD',
			'status'          => $status,
			'reason'          => '缺貨',
			'initiator'       => 'seller',
			'isReady'         => true,
			'rejectReason'    => 'rejected' === $status ? self::REJECT : '',
			'refundedAt'      => 'success' === $status ? \gmdate( 'c' ) : null,
			'createdAt'       => \gmdate( 'c', 0 === $created_at ? \time() : $created_at ),
		];
	}

	/**
	 * 其他訂單的退款
	 *
	 * @param int $count 筆數
	 * @return array<int, array<string, mixed>>
	 */
	private function others( int $count ): array {
		return \array_map( fn(): array => $this->dto( 10.0, 'success', 'pp_other' ), \range( 1, $count ) );
	}

	/** 外層成功回應 */
	private function envelope( mixed $result ): array {
		return [
			'status'    => 200,
			'type'      => 'success',
			'message'   => '',
			'result'    => $result,
			'requestId' => 'r',
			'paginate'  => null,
		];
	}

	/** 沙盒實際的拒絕：HTTP 200，外層 status 400 */
	private function rejected( mixed $result ): array {
		return $this->http(
			[
				'status' => 400,
				'type'   => 'rejected',
				'result' => $result,
			] + $this->envelope( null )
		);
	}

	/** HTTP 回應 */
	private function http( mixed $body, int $code = 200 ): array {
		return [
			'headers'  => [],
			'body'     => (string) \wp_json_encode( $body ),
			'response' => [
				'code'    => $code,
				'message' => '',
			],
			'cookies'  => [],
			'filename' => null,
		];
	}

	/**
	 * 已付款 1000 元的 PayNow 訂單
	 *
	 * @param bool $is_legacy 是否留有舊版的退款失敗備註
	 */
	private function create_order( bool $is_legacy = false ): \WC_Order {
		global $wpdb;
		$this->assertSame( $this->is_hpos(), OrderUtil::custom_orders_table_usage_is_enabled(), '沒有切換到指定的訂單儲存方式' );
		$order = $this->create_wc_order(
			[
				'status'         => 'processing',
				'payment_method' => PaynowGateway::ID,
				'total'          => 1000.0,
			]
		);
		// 訂單真的存在指定的資料表
		$rows = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE id = %d", $order->get_id() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( $this->is_hpos() ? 1 : 0, $rows );

		$order->set_currency( 'TWD' );
		$order->save();
		$meta = new PaynowMetaKeys( $order );
		$meta->update_payment_intent_id( self::INTENT );
		$meta->update_payment_detail(
			[
				'PaymentIntentId' => self::INTENT,
				'PaymentType'     => 'CreditCard',
				'Amount'          => 1000,
				'Status'          => 'Success',
			]
		);
		if ( $is_legacy ) {
			$order->add_order_note( '❌ PayNow 退款失敗：退款未成功（type：）' );
		}
		\WC()->payment_gateways()->payment_gateways[] = new PaynowGateway();
		return $order;
	}

	/** 照後台流程退款 */
	private function refund( \WC_Order $order, float $amount ): \WC_Order_Refund|\WP_Error {
		$refund = \wc_create_refund(
			[
				'order_id'       => $order->get_id(),
				'amount'         => $amount,
				'reason'         => '缺貨',
				'refund_payment' => true,
			]
		);
		\assert( $refund instanceof \WC_Order_Refund || $refund instanceof \WP_Error );
		return $refund;
	}

	/** @return \WC_Order 重新讀取的訂單 */
	private function fresh( \WC_Order $order ): \WC_Order {
		$fresh = \wc_get_order( $order->get_id() );
		\assert( $fresh instanceof \WC_Order );
		return $fresh;
	}

	/** 執行後台「退款查詢」，傳回這次寫的備註 */
	private function query( \WC_Order $order ): string {
		$before = \wp_list_pluck( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'id' );
		PaynowGateway::handle_refund_query_action( $this->fresh( $order ) );
		$notes = \array_filter( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), static fn( object $note ): bool => ! \in_array( $note->id, $before, true ) );
		return \implode( "\n", \wp_list_pluck( $notes, 'content' ) );
	}

	/** @return string 訂單所有備註 */
	private function notes( \WC_Order $order ): string {
		return \implode( "\n", \wp_list_pluck( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), 'content' ) );
	}

	/** 已退款金額 */
	private function assert_refunded( \WC_Order $order, float $amount ): void {
		$this->assertEqualsWithDelta( $amount, (float) $this->fresh( $order )->get_total_refunded(), 0.001 );
	}

	/**
	 * 結果沒有自動判定：紀錄還在、沒有說可以重退或刪除，而且再按退款不會送出
	 *
	 * @param \WC_Order $order  訂單
	 * @param string    $note   查詢結果
	 * @param float     $amount 結果未定的退款金額
	 */
	private function assert_undecided( \WC_Order $order, string $note, float $amount ): void {
		$this->assertStringNotContainsString( '可以重新退款', $note );
		$this->assertStringNotContainsString( '再刪除', $note );
		$this->assertStringContainsString( 'PayNow 商家後台確認', $note );
		$this->assert_refunded( $order, $amount );
		$count = \count( $this->sent );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, $amount ) );
		$this->assertCount( $count, $this->sent );
	}

	// region 清單翻頁

	/**
	 * @group security
	 * @dataProvider provide_paginate
	 * @param array<string, mixed>|null $paginate 分頁資訊
	 */
	public function test_第51筆以後的退款也查得到_不會再退一次( ?array $paginate ): void {
		$order          = $this->create_order( true );
		$old            = $this->dto( 300.0, 'success' );
		$this->platform = [ ...$this->others( 50 ), $old ];
		$this->paginate = static fn(): ?array => $paginate;

		$result = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( $old['uuid'], $result->get_error_message() );
		$this->assertSame( [], $this->sent );
		$this->assertSame( [ 1, 2 ], $this->pages );
	}

	/**
	 * @group happy
	 * @dataProvider provide_paginate
	 * @param array<string, mixed>|null $paginate 分頁資訊
	 */
	public function test_逾時後查詢_第51筆以後的成功結果也對得上( ?array $paginate ): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-success' ];
		$this->refund( $order, 1000.0 );
		$this->platform = [ ...$this->others( 50 ), ...$this->platform ];
		$this->paginate = static fn(): ?array => $paginate;

		$this->assertStringContainsString( $this->platform[50]['uuid'], $this->query( $order ) );
		$this->assertSame( 'refunded', $this->fresh( $order )->get_status() );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 1000.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{array<string, mixed>|null}> */
	public static function provide_paginate(): array {
		$make = static fn( mixed $count, mixed $pages ): array => [
			[
				'total_count' => $count,
				'total_page'  => $pages,
				'page'        => 1,
				'limit'       => 50,
			],
		];
		return [
			'沙盒實際回應：都是 0' => $make( 0, 0 ),
			'正常值'         => $make( 51, 2 ),
			'總頁數少算'       => $make( 0, 1 ),
			'負數'          => $make( -1, -1 ),
			'不是數字'        => $make( 'x', [] ),
			'沒有分頁資訊'      => [ null ],
		];
	}

	/**
	 * @group happy
	 * @dataProvider provide_complete
	 * @param int        $count 清單筆數
	 * @param array<int> $pages 應讀的頁數
	 */
	public function test_讀到不滿一頁或空頁才算查完( int $count, array $pages ): void {
		$order          = $this->create_order( true );
		$this->platform = 0 === $count ? [] : $this->others( $count );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( $pages, $this->pages );
		$this->assertSame( 'yes', $this->fresh( $order )->get_meta( PaynowMetaKeys::LEGACY_REFUND_CHECKED ) );
	}

	/** @return array<string, array{int, array<int>}> */
	public static function provide_complete(): array {
		return [
			'空清單'  => [ 0, [ 1 ] ],
			'49 筆' => [ 49, [ 1 ] ],
			'50 筆' => [ 50, [ 1, 2 ] ],
			'51 筆' => [ 51, [ 1, 2 ] ],
		];
	}

	/** 讓清單讀不完整 */
	private function break_list( string $kind ): void {
		$items         = $this->others( 50 );
		$this->on_page = match ( $kind ) {
			'讀到上限'      => fn( int $page ): array => $this->list_response( 1 === $page ? \array_slice( $this->platform, 0, 50 ) : $this->others( 50 ), $page ),
			'第二頁逾時'     => static fn( int $page ): ?\WP_Error => 1 === $page ? null : new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' ),
			'第二頁 HTTP 500' => fn( int $page ): ?array => 1 === $page ? null : $this->http( [ 'status' => 500 ], 500 ),
			'第二頁格式不同'   => fn( int $page ): ?array => 1 === $page ? null : $this->http( $this->envelope( [ 'items' => [] ] ) ),
			'第二頁缺編號'    => fn( int $page ): ?array => 1 === $page ? null : $this->list_response( [ [ 'uuid' => '' ] + $items[0] ], $page ),
			'每頁都一樣'     => fn( int $page ): array => $this->list_response( \array_slice( $this->platform, 0, 50 ), $page ),
			'同一頁有重複'    => fn( int $page ): ?array => 1 === $page ? null : $this->list_response( [ $items[0], $items[0] ], $page ),
			'筆數比總筆數少'   => null,
			'還沒到最後一頁'   => null,
			default     => throw new \LogicException( $kind ),
		};
		$this->paginate = match ( $kind ) {
			'筆數比總筆數少' => static fn(): array => [ 'total_count' => 90 ],
			'還沒到最後一頁' => static fn(): array => [ 'total_page' => 4 ],
			default   => null,
		};
	}

	/** @return array<string, array{string}> */
	public static function provide_incomplete(): array {
		$kinds = [ '讀到上限', '第二頁逾時', '第二頁 HTTP 500', '第二頁格式不同', '第二頁缺編號', '每頁都一樣', '同一頁有重複', '筆數比總筆數少', '還沒到最後一頁' ];
		return \array_combine( $kinds, \array_map( static fn( string $kind ): array => [ $kind ], $kinds ) );
	}

	/**
	 * @group security
	 * @dataProvider provide_incomplete
	 */
	public function test_清單沒讀完時不送出退款_放行也只有一次( string $kind ): void {
		$order          = $this->create_order( true );
		$this->platform = $this->others( 60 );
		$this->break_list( $kind );

		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertSame( [], $this->sent );
		$this->assertSame( '', (string) $this->fresh( $order )->get_meta( PaynowMetaKeys::LEGACY_REFUND_CHECKED ) );
		$this->assertLessThanOrEqual( 20, \count( $this->pages ) );

		// 商家明確放行才送，而且只有一次
		PaynowGateway::handle_refund_release_action( $this->fresh( $order ) );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * @group security
	 * @dataProvider provide_incomplete
	 */
	public function test_清單沒讀完時查不到退款_不提示刪除紀錄( string $kind ): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		$this->platform = $this->others( 60 );
		$this->break_list( $kind );

		$note = $this->query( $order );
		if ( ! \str_contains( $note, '退款查詢失敗' ) ) {
			$this->assertStringContainsString( '沒有查完', $note );
			$this->assert_undecided( $order, $note, 300.0 );
		}
		$this->assertStringNotContainsString( '刪除', $note );
		$this->assert_refunded( $order, 300.0 );
	}

	/**
	 * @group security
	 * @dataProvider provide_incomplete
	 */
	public function test_清單沒讀完時找到被拒絕的退款_不自動移除紀錄( string $kind ): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-rejected' ];
		$this->refund( $order, 300.0 );
		$this->platform = [ ...$this->platform, ...$this->others( 60 ) ];
		$this->break_list( $kind );

		$this->assert_undecided( $order, $this->query( $order ), 300.0 );
	}

	/** @group security */
	public function test_翻頁途中插入這張訂單的新退款_不會漏掉(): void {
		$order          = $this->create_order( true );
		$this->platform = $this->others( 60 );
		$new            = $this->dto( 300.0, 'success' );
		$this->on_page  = function ( int $page ) use ( $new ): void {
			if ( 1 === $page && $new['uuid'] !== $this->platform[0]['uuid'] ) {
				$this->insert_after_page( $new );
			}
		};

		$result = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( $new['uuid'], $result->get_error_message() );
		$this->assertSame( [], $this->sent );
	}

	/** 目前這頁已經取出內容，之後的頁才會看到新退款 */
	private function insert_after_page( array $refund ): void {
		\array_unshift( $this->platform, $refund );
	}

	/** @group edge */
	public function test_翻頁途中插入別張訂單的退款_重讀後照常查完(): void {
		$order          = $this->create_order( true );
		$this->platform = $this->others( 60 );
		$inserted       = false;
		$this->on_page  = function ( int $page ) use ( &$inserted ): void {
			if ( 1 === $page && ! $inserted ) {
				$inserted = true;
				$this->insert_after_page( $this->others( 1 )[0] );
			}
		};

		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( [ 1, 2, 1, 2 ], $this->pages );
	}

	/** @group security */
	public function test_剛好50筆時翻頁途中插入_不會當成查完(): void {
		$order          = $this->create_order( true );
		$this->platform = $this->others( 50 );
		$new            = $this->dto( 300.0, 'success' );
		$this->on_page  = function ( int $page ) use ( $new ): void {
			if ( 1 === $page && $new['uuid'] !== $this->platform[0]['uuid'] ) {
				$this->insert_after_page( $new );
			}
		};
		$result         = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( $new['uuid'], $result->get_error_message() );
	}

	/** @group edge */
	public function test_一直有新退款插入時_不會無限重讀且當成沒查完(): void {
		$order          = $this->create_order( true );
		$this->platform = $this->others( 60 );
		$this->on_page  = function ( int $page ): void {
			if ( 1 === $page ) {
				$this->insert_after_page( $this->others( 1 )[0] );
			}
		};
		$result         = $this->refund( $order, 300.0 );
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertStringContainsString( '沒有查完', $result->get_error_message() );
		$this->assertSame( [], $this->sent );
		$this->assertSame( [ 1, 2, 1, 2 ], $this->pages );
	}

	/** @group edge */
	public function test_清單讀太久就停在目前這頁並當成沒查完(): void {
		$order          = $this->create_order( true );
		$this->platform = $this->others( 60 );
		$manager        = new RefundManager( $order, new PaynowRestClient( 'sk' ), 0 );
		$this->assertStringContainsString( '沒有查完', $manager->get_legacy_block_reason() );
		$this->assertSame( [ 1 ], $this->pages );
	}

	// endregion

	// region 拒絕要記下退款編號

	/** @group error */
	public function test_沙盒格式的拒絕_原因不重複_記下編號與正確代碼(): void {
		$order      = $this->create_order();
		$this->next = [ 'rejected' ];
		$this->refund( $order, 40.0 );
		$uuid = $this->platform[0]['uuid'];

		$this->assert_refunded( $order, 0.0 );
		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );
		$notes = $this->notes( $order );
		$this->assertStringContainsString( '❌ PayNow 退款失敗：退款遭拒絕：此交易目前不支援部分退款，請足額退款。', $notes );
		$this->assertSame( 1, \substr_count( $notes, '退款失敗' ) );
		$this->assertStringContainsString( $uuid, $notes );
		$this->assertSame( [ $uuid ], \array_values( \wp_list_pluck( $this->fresh( $order )->get_meta( PaynowMetaKeys::FAILED_REFUND, false ), 'value' ) ) );

		$this->next = [ fn( float $amount ): array => $this->rejected( $this->dto( $amount, 'rejected' ) ) ];
		try {
			( new PaynowRestClient( 'sk' ) )->refund( self::INTENT, [ 'amount' => 40 ] );
			$this->fail( '應該丟出例外' );
		} catch ( PaynowApiException $e ) {
			$this->assertSame( '400', $e->raw_code );
			$this->assertFalse( $e->uncertain );
		}
	}

	/** @group security */
	public function test_被拒絕後重試逾時_不可把舊的拒絕當成這次的結果(): void {
		$order      = $this->create_order();
		$this->next = [ 'rejected', 'timeout-lost' ];
		$this->refund( $order, 1000.0 );
		$this->refund( $order, 1000.0 );
		$this->assertCount( 2, $this->sent );

		$note = $this->query( $order );
		$this->assertStringNotContainsString( '可以重新退款', $note );
		$this->assert_refunded( $order, 1000.0 );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 1000.0 ) );
		$this->assertCount( 2, $this->sent );
	}

	/**
	 * @group happy
	 * @dataProvider provide_retry_results
	 */
	public function test_被拒絕後重試逾時_這次的結果出現時照實判定( string $next, float $refunded, string $status ): void {
		$order      = $this->create_order();
		$this->next = [ 'rejected', $next ];
		$this->refund( $order, 1000.0 );
		$this->refund( $order, 1000.0 );
		$this->query( $order );
		$this->assert_refunded( $order, $refunded );
		$this->assertSame( $status, $this->fresh( $order )->get_status() );
		$this->assertCount( 2, $this->sent );
	}

	/** @return array<string, array{string, float, string}> */
	public static function provide_retry_results(): array {
		return [
			'這次成功'   => [ 'timeout-success', 1000.0, 'refunded' ],
			'這次也被拒絕' => [ 'timeout-rejected', 0.0, 'processing' ],
		];
	}

	/**
	 * @group security
	 * @dataProvider provide_unnumbered
	 * @param callable(array<string, mixed>): mixed $result 由正常的拒絕做出 result
	 */
	public function test_拒絕沒有可用的編號_之後分不清時不自動判定( callable $result ): void {
		$order      = $this->create_order();
		$old        = $this->dto( 300.0, 'rejected' );
		$this->next = [ fn(): array => $this->rejected( $result( $old ) ), 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		$this->assert_refunded( $order, 0.0 );
		$this->assertStringContainsString( '退款失敗', $this->notes( $order ) );

		// 刪掉備註也一樣
		foreach ( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ) as $note ) {
			\wc_delete_order_note( $note->id );
		}
		$this->refund( $order, 300.0 );
		$this->platform = [ [ 'createdAt' => \gmdate( 'c' ) ] + $old ];
		$this->assert_undecided( $order, $this->query( $order ), 300.0 );
		$this->assertCount( 2, $this->sent );
	}

	/** @return array<string, array{callable}> */
	public static function provide_unnumbered(): array {
		return [
			'沒有 result'  => [ static fn(): mixed => null ],
			'result 是字串' => [ static fn(): mixed => 'x' ],
			'result 是清單' => [ static fn( array $dto ): mixed => [ $dto ] ],
			'編號空白'       => [ static fn( array $dto ): mixed => [ 'uuid' => '  ' ] + $dto ],
			'沒有編號'       => [ static fn( array $dto ): mixed => \array_diff_key( $dto, [ 'uuid' => 1 ] ) ],
			'編號是陣列'      => [ static fn( array $dto ): mixed => [ 'uuid' => [ 'x' ] ] + $dto ],
			'編號格式異常'     => [ static fn( array $dto ): mixed => [ 'uuid' => '../<b>x</b>' ] + $dto ],
		];
	}

	/**
	 * @group security
	 * @dataProvider provide_contradictions
	 * @param array<string, mixed> $override 改寫 result 的欄位
	 */
	public function test_外層說拒絕但內容對不上_當成結果未定( array $override ): void {
		$order      = $this->create_order();
		$this->next = [ fn( float $amount ): array => $this->rejected( $override + $this->dto( $amount, 'rejected' ) ) ];
		$this->refund( $order, 300.0 );
		$this->assert_refunded( $order, 300.0 );
		$this->assertStringContainsString( '可能已經退款', $this->notes( $order ) );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{array<string, mixed>}> */
	public static function provide_contradictions(): array {
		return [
			'內層是成功'  => [ [ 'status' => 'success' ] ],
			'內層是處理中' => [ [ 'status' => 'processing' ] ],
			'是別筆付款的' => [ [ 'paymentIntentId' => 'pp_other' ] ],
		];
	}

	/** @group security */
	public function test_更新前被拒絕但沒記下編號_分不清時請商家確認(): void {
		$order = $this->create_order( true );
		// 更新前的拒絕：平台有、訂單只有失敗備註
		$this->platform = [ $this->dto( 300.0, 'rejected' ) ];
		$this->next     = [ 'timeout-lost' ];
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );

		$note = $this->query( $order );
		$this->assertStringContainsString( $this->platform[0]['uuid'], $note );
		$this->assert_undecided( $order, $note, 300.0 );
		$this->assertCount( 1, $this->sent );
	}

	/** @group security */
	public function test_更新時已經是結果未定的退款_也不拿更新前的拒絕當結果(): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		$order->add_order_note( '❌ PayNow 退款失敗：PayNow API 錯誤：退款失敗：取消交易失敗' );
		$this->platform = [ $this->dto( 300.0, 'rejected' ) ];
		$this->assert_undecided( $order, $this->query( $order ), 300.0 );
	}

	/** @group happy */
	public function test_更新前的拒絕已經是很久以前_這次的拒絕照常判定(): void {
		$order = $this->create_order( true );
		$note  = \wc_get_order_notes( [ 'order_id' => $order->get_id() ] )[0];
		\wp_update_comment(
			[
				'comment_ID'       => $note->id,
				'comment_date'     => \get_date_from_gmt( \gmdate( 'Y-m-d H:i:s', \time() - DAY_IN_SECONDS ) ),
				'comment_date_gmt' => \gmdate( 'Y-m-d H:i:s', \time() - DAY_IN_SECONDS ),
			]
		);
		$this->platform = [ $this->dto( 300.0, 'rejected', self::INTENT, \time() - DAY_IN_SECONDS ) ];
		$this->next     = [ 'timeout-rejected' ];
		$this->refund( $order, 300.0 );
		$this->assertStringContainsString( '可以重新退款', $this->query( $order ) );
		$this->assert_refunded( $order, 0.0 );
	}

	/** @group security */
	public function test_送出前就建立的拒絕_不當成這次的結果(): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		// 例如商家剛在 PayNow 後台試過一次
		$this->platform = [ $this->dto( 300.0, 'rejected', self::INTENT, \time() - 60 ) ];
		$this->assert_undecided( $order, $this->query( $order ), 300.0 );
	}

	/** @group security */
	public function test_商家放行過的舊退款_不當成這次的結果(): void {
		$order          = $this->create_order( true );
		$old            = $this->dto( 300.0, 'success' );
		$this->platform = [ $old ];
		$this->refund( $order, 300.0 );
		PaynowGateway::handle_refund_release_action( $this->fresh( $order ) );
		$this->next = [ 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		$this->query( $order );

		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	// endregion

	// region 送出後的例外、送出前就有的退款、還沒送出就中斷

	/**
	 * 已經開始送出後，別的外掛在 HTTP hook 出錯：PayNow 可能已經退款
	 *
	 * @group security
	 * @dataProvider provide_foreign_errors
	 * @param string     $hook  出錯的時機
	 * @param \Throwable $error 別的外掛丟出的錯誤
	 */
	public function test_送出後別的外掛出錯_當成結果未定並擋下再次退款( string $hook, \Throwable $error ): void {
		$order = $this->create_order();
		// 模擬平台走 pre_http_request，不會觸發回應 hook，所以在收到請求後自己丟出
		$this->next = 'pre_http_request' === $hook ? [] : [
			function ( float $amount ) use ( $error ): void {
				\array_unshift( $this->platform, $this->dto( $amount, 'success' ) );
				throw $error;
			},
		];
		$throw      = static function () use ( $error ): never {
			throw $error;
		};
		if ( 'pre_http_request' === $hook ) {
			\add_filter( 'pre_http_request', $throw, 20 );
		}
		$this->refund( $order, 300.0 );
		\remove_filter( 'pre_http_request', $throw, 20 );

		$this->assert_refunded( $order, 300.0 );
		$this->assertStringContainsString( '可能已經退款', $this->notes( $order ) );
		$this->assertStringNotContainsString( '沒有送到 PayNow', $this->notes( $order ) );
		$this->assertStringNotContainsString( '外掛內部訊息', $this->notes( $order ) );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );

		// 查詢後認得出已經退款，仍然只有一筆
		$this->query( $order );
		$refund = $this->fresh( $order )->get_refunds()[0];
		$refund->read_meta_data( true );
		$this->assertSame( RefundManager::SUCCESS, $refund->get_meta( RefundManager::STATE ) );
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{string, \Throwable}> */
	public static function provide_foreign_errors(): array {
		return [
			'平台收到後 Error'            => [ 'response', new \Error( '外掛內部訊息' ) ],
			'平台收到後 Exception'        => [ 'response', new \Exception( '外掛內部訊息' ) ],
			'平台收到後 RuntimeException' => [ 'response', new \RuntimeException( '外掛內部訊息' ) ],
			'平台收到後 TypeError'        => [ 'response', new \TypeError( '外掛內部訊息' ) ],
			'其他 HTTP hook 出錯'        => [ 'pre_http_request', new \Error( '外掛內部訊息' ) ],
		];
	}

	/**
	 * PayNow 收到退款後回覆轉址：不可跟到下一站，否則下一站連不上會被當成沒有送出
	 *
	 * @group security
	 * @dataProvider provide_redirects
	 * @param int      $code     轉址的 HTTP 代碼
	 * @param callable $next_hop 跟著轉址時，下一站的回應
	 * @param mixed    $body     轉址回應的內容
	 */
	public function test_退款後收到轉址_當成結果未定並擋下再次退款( int $code, callable $next_hop, mixed $body ): void {
		$order      = $this->create_order();
		$this->next = [
			function ( float $amount, array $args ) use ( $code, $next_hop, $body ): array|\WP_Error {
				\array_unshift( $this->platform, $this->dto( $amount, 'success' ) );
				// 和 WordPress 一樣：沒有指定 redirection 時會跟著轉址
				return ( $args['redirection'] ?? 5 ) > 0 ? $next_hop( $this ) : $this->http( $body, $code );
			},
		];
		$this->refund( $order, 300.0 );

		$this->assert_refunded( $order, 300.0 );
		$this->assertStringContainsString( '可能已經退款', $this->notes( $order ) );
		$this->assertStringContainsString( "HTTP {$code}", $this->notes( $order ) );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );

		$this->query( $order );
		$refund = $this->fresh( $order )->get_refunds()[0];
		$refund->read_meta_data( true );
		$this->assertSame( RefundManager::SUCCESS, $refund->get_meta( RefundManager::STATE ) );
	}

	/** @return array<string, array{int, callable, mixed}> */
	public static function provide_redirects(): array {
		$refused   = static fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' );
		$not_found = static fn( self $test ): array => $test->http( 'Not Found', 404 );
		$rejected  = [
			'status' => 400,
			'type'   => 'rejected',
			'result' => null,
		];
		$success   = [
			'status' => 200,
			'type'   => 'success',
			'result' => [ 'status' => 'success' ],
		];
		return [
			'301 下一站連不上'      => [ 301, $refused, '' ],
			'302 下一站連不上'      => [ 302, $refused, '' ],
			'307 下一站連不上'      => [ 307, $refused, '' ],
			'302 下一站 404'     => [ 302, $not_found, '' ],
			'308 下一站 404'     => [ 308, $not_found, '' ],
			'302 內容寫拒絕也不採信'   => [ 302, $refused, $rejected ],
			'302 內容寫成功也不直接採信' => [ 302, $refused, $success ],
		];
	}

	/** @group security */
	public function test_建立付款收到轉址_不跟隨且當成失敗(): void {
		$redirection = null;
		$filter      = function ( mixed $pre, array $args ) use ( &$redirection ): array {
			$redirection = $args['redirection'] ?? null;
			return $this->http(
				[
					'type'   => 'success',
					'result' => [ 'id' => 'pp_x' ],
				],
				302
			);
		};
		\add_filter( 'pre_http_request', $filter, 20, 2 );
		try {
			( new PaynowRestClient( 'sk' ) )->create_payment_intent( [ 'amount' => 100 ] );
			$this->fail( '應該拋出例外' );
		} catch ( PaynowApiException $e ) {
			$this->assertTrue( $e->uncertain );
			$this->assertFalse( $e->never_sent );
			$this->assertSame( 0, $redirection );
		} finally {
			\remove_filter( 'pre_http_request', $filter, 20 );
		}
	}

	/** @group happy */
	public function test_確定還沒送出的錯誤_移除紀錄且可以再退(): void {
		$order      = $this->create_order();
		$this->next = [ static fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect' ) ];
		$this->refund( $order, 300.0 );
		$this->assert_refunded( $order, 0.0 );
		$this->assertStringContainsString( '沒有送到 PayNow', $this->notes( $order ) );

		$count = \count( $this->sent );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( $count + 1, $this->sent );
	}

	/**
	 * 剛在 PayNow 後台退過同金額，網站這次逾時而且平台沒收到
	 *
	 * @group security
	 * @dataProvider provide_earlier_items
	 * @param string $status   平台上那筆的狀態
	 * @param int    $seconds  早於送出幾秒
	 * @param string $reason   那筆的退款原因
	 * @param string $timezone 建立時間的格式
	 */
	public function test_送出前就有的同金額退款_不當成這次的結果( string $status, int $seconds, string $reason, string $timezone = 'c' ): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		$this->platform = [
			[
				'reason'    => $reason,
				'createdAt' => \gmdate( $timezone, \time() - $seconds ),
			] + $this->dto( 300.0, $status ),
		];

		$note = $this->query( $order );
		$this->assertStringContainsString( $this->platform[0]['uuid'], $note );
		$this->assertStringNotContainsString( '手動退款', $note );
		$this->assert_undecided( $order, $note, 300.0 );
		$refund = $this->fresh( $order )->get_refunds()[0];
		$refund->read_meta_data( true );
		$this->assertSame( RefundManager::UNKNOWN, $refund->get_meta( RefundManager::STATE ) );
		$this->assertSame( '', (string) $refund->get_meta( RefundManager::UUID ) );

		// 之後這次的結果真的出現：認得出來，不受先前那筆影響
		\array_unshift( $this->platform, $this->dto( 300.0, $status ) );
		$this->query( $order );
		$refund->read_meta_data( true );
		$this->assertSame( $this->platform[0]['uuid'], $refund->get_meta( RefundManager::UUID ) );
	}

	/** @return array<string, array<int, mixed>> */
	public static function provide_earlier_items(): array {
		return [
			'1 分鐘前成功'        => [ 'success', 60, '缺貨' ],
			'1 分鐘前處理中'       => [ 'processing', 60, '缺貨' ],
			'5 秒前成功、原因不同'    => [ 'success', 5, '後台退款' ],
			'5 秒前成功、沒有原因'    => [ 'success', 5, '' ],
			'沒有時區的時間（分不清先後）' => [ 'success', 5, '缺貨', 'Y-m-d\TH:i:s' ],
		];
	}

	/**
	 * @group happy
	 * @dataProvider provide_clock_offsets
	 * @param int    $offset 平台時間減去網站時間（秒）
	 * @param string $zone   平台使用的時區
	 */
	public function test_兩邊時鐘差幾秒或時區不同_仍認得出這次的成功( int $offset, string $zone ): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-success' ];
		$this->refund( $order, 1000.0 );
		$date                           = new \DateTimeImmutable( '@' . ( \time() + $offset ) );
		$this->platform[0]['createdAt'] = $date->setTimezone( new \DateTimeZone( $zone ) )->format( 'c' );
		$this->query( $order );
		$this->assertSame( 'refunded', $this->fresh( $order )->get_status() );
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{int, string}> */
	public static function provide_clock_offsets(): array {
		return [
			'平台慢 5 秒'   => [ -5, 'UTC' ],
			'平台快 5 秒'   => [ 5, 'UTC' ],
			'台灣時區'      => [ 0, 'Asia/Taipei' ],
			'台灣時區慢 5 秒' => [ -5, 'Asia/Taipei' ],
		];
	}

	/**
	 * 主機在 process_refund 讀清單時中斷：WooCommerce 已存下退款，但還沒送出
	 *
	 * @param \WC_Order $order  訂單
	 * @param float     $amount 金額
	 * @param int       $ago    幾秒前
	 * @return \WC_Order_Refund 留下的紀錄
	 */
	private function interrupt( \WC_Order $order, float $amount, int $ago ): \WC_Order_Refund {
		$dying                      = new class() extends \WC_Payment_Gateway {
			/** @var string */
			public $id = PaynowGateway::ID;

			/** @var array<string> */
			public $supports = [ 'refunds' ];

			/** 行程在這裡中斷 */
			public function process_refund( $order_id, $amount = null, $reason = '' ) {
				throw new \Error( '行程中斷' );
			}
		};
		$gateways                   = \WC()->payment_gateways();
		$original                   = $gateways->payment_gateways;
		$gateways->payment_gateways = [ $dying ];
		try {
			$this->refund( $order, $amount );
			$this->fail( '應該中斷' );
		} catch ( \Error $e ) {
			$this->assertSame( '行程中斷', $e->getMessage() );
		} finally {
			$gateways->payment_gateways = $original;
		}
		$refunds = $this->fresh( $order )->get_refunds();
		\usort( $refunds, static fn( \WC_Order_Refund $a, \WC_Order_Refund $b ): int => $b->get_id() <=> $a->get_id() );
		$refund = $refunds[0];
		$refund->read_meta_data( true );
		$this->assertSame( '', (string) $refund->get_meta( RefundManager::STATE ) );
		if ( $ago > 0 ) {
			$refund->update_meta_data( '_pc_paynow_refund_requested_at', (string) ( \time() - $ago ) );
			$refund->save_meta_data();
		}
		return $refund;
	}

	/** @group happy */
	public function test_還沒送出就中斷_查詢說明沒有退款與處理方式(): void {
		$order  = $this->create_order();
		$refund = $this->interrupt( $order, 1000.0, 600 );

		$note = $this->query( $order );
		$this->assertStringContainsString( "#{$refund->get_id()}", $note );
		$this->assertStringContainsString( '還沒送到 PayNow', $note );
		$this->assertStringContainsString( '刪除', $note );
		$this->assertSame( [], $this->sent );
		// 再查一次說明一樣
		$this->assertStringContainsString( '還沒送到 PayNow', $this->query( $order ) );

		// 照說明刪除後可以重新退款，只送一次
		$refund->delete( true );
		$this->refund( $this->fresh( $order ), 1000.0 );
		$this->assertCount( 1, $this->sent );
		$this->assertSame( 'refunded', $this->fresh( $order )->get_status() );
		$this->assertStringNotContainsString( '還沒送到 PayNow', $this->query( $order ) );
	}

	/** @group security */
	public function test_已判定沒送出後原本的行程才醒來_不送出並移除紀錄(): void {
		$order  = $this->create_order();
		$refund = $this->interrupt( $order, 300.0, 600 );
		$this->query( $order );
		$refund->set_refunded_payment( true );
		$refund->save();
		( new PaynowGateway() )->process_gateway_refund( $order->get_id(), $refund->get_id() );
		$this->assertSame( [], $this->sent );
		$this->assert_refunded( $order, 0.0 );
	}

	/** @group security */
	public function test_還在處理中的退款_不說沒有送出(): void {
		$order = $this->create_order();
		$this->interrupt( $order, 300.0, 0 );
		$note = $this->query( $order );
		$this->assertStringContainsString( '還在處理', $note );
		$this->assertStringNotContainsString( '刪除', $note );
	}

	/** @group security */
	public function test_紀錄被刪除後原本的行程才醒來_不送出(): void {
		$order   = $this->create_order();
		$refund  = $this->interrupt( $order, 300.0, 600 );
		$manager = new RefundManager( $this->fresh( $order ), new PaynowRestClient( 'sk' ) );
		$other   = \wc_get_order( $refund->get_id() );
		\assert( $other instanceof \WC_Order_Refund );
		$other->delete( true );
		$manager->send(
			$refund,
			\J7\PowerCheckout\Domains\Payment\Paynow\DTOs\RefundParams::create(
				[
					'amount' => 300,
					'reason' => '缺貨',
				]
			)
		);
		$this->assertSame( [], $this->sent );
	}

	/** @group security */
	public function test_舊版經由金流退款但沒有紀錄結果_照結果不明說明(): void {
		$order  = $this->create_order();
		$refund = $this->interrupt( $order, 300.0, 600 );
		$refund->delete_meta_data( '_pc_paynow_refund_requested_at' );
		$refund->set_refunded_payment( true );
		$refund->save();

		$note = $this->query( $order );
		$this->assertStringContainsString( "#{$refund->get_id()}", $note );
		$this->assertStringContainsString( '無法確定', $note );
		$this->assertStringNotContainsString( '還沒送到 PayNow', $note );
		$this->assertStringNotContainsString( '再刪除', $note );
		$this->assertStringNotContainsString( '可以重新退款', $note );
		$this->assert_refunded( $order, 300.0 );
	}

	/**
	 * 舊版經由金流退款、只留下最近一次的明細
	 *
	 * @param \WC_Order $order  訂單
	 * @param float     $amount 金額
	 */
	private function legacy_refund( \WC_Order $order, float $amount ): \WC_Order_Refund {
		$refund = $this->interrupt( $order, $amount, 600 );
		$refund->delete_meta_data( '_pc_paynow_refund_requested_at' );
		$refund->set_refunded_payment( true );
		$refund->save();
		return $refund;
	}

	/** @group happy */
	public function test_舊版已確定成功的退款_查詢不說無法確定(): void {
		$order          = $this->create_order();
		$refund         = $this->legacy_refund( $order, 300.0 );
		$this->platform = [ $this->dto( 300.0, 'success' ) ];
		( new PaynowMetaKeys( $this->fresh( $order ) ) )->update_refund_detail( $this->platform[0] );

		foreach ( [ 1, 2 ] as $times ) {
			$note = $this->query( $order );
			$this->assertStringContainsString( "#{$refund->get_id()}", $note );
			$this->assertStringContainsString( $this->platform[0]['uuid'], $note );
			$this->assertStringContainsString( '成功', $note );
			$this->assertStringNotContainsString( '無法確定', $note, "第 {$times} 次查詢" );
		}
		$this->assert_refunded( $order, 300.0 );
		$this->assertSame( 'processing', $this->fresh( $order )->get_status() );

		// 其餘金額照常可以退
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $this->fresh( $order ), 700.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	/**
	 * 舊明細對不上這筆時，仍然要說明無法確定
	 *
	 * @group security
	 * @dataProvider provide_unrelated_details
	 * @param float                $amount   明細的金額
	 * @param string               $status   明細的狀態
	 * @param array<string, mixed> $override 改掉的欄位
	 */
	public function test_舊版退款對不上明細時_仍說明無法確定( float $amount, string $status, array $override = [] ): void {
		$order          = $this->create_order();
		$refund         = $this->legacy_refund( $order, 300.0 );
		$this->platform = [ $override + $this->dto( $amount, $status ) ];
		( new PaynowMetaKeys( $this->fresh( $order ) ) )->update_refund_detail( $this->platform[0] );

		$note = $this->query( $order );
		$this->assertMatchesRegularExpression( "/退款 #{$refund->get_id()}（300 元）：[^\n]*無法確定/u", $note );
		$this->assert_refunded( $order, 300.0 );
	}

	/** @return array<string, array<int, mixed>> */
	public static function provide_unrelated_details(): array {
		return [
			'金額不同'      => [ 200.0, 'success' ],
			'還在處理'      => [ 300.0, 'processing' ],
			'被拒絕'       => [ 300.0, 'rejected' ],
			'別筆付款'      => [ 300.0, 'success', [ 'paymentIntentId' => 'pp_other' ] ],
			'很久以前的另一筆'  => [ 300.0, 'success', [ 'createdAt' => \gmdate( 'c', \time() - DAY_IN_SECONDS ) ] ],
			'沒有時區分不出先後' => [ 300.0, 'success', [ 'createdAt' => \gmdate( 'Y-m-d\TH:i:s' ) ] ],
		];
	}

	/** @group security */
	public function test_舊版兩筆同金額_只有一筆明細時不猜是哪一筆(): void {
		$order = $this->create_order();
		$this->legacy_refund( $order, 300.0 );
		$this->legacy_refund( $this->fresh( $order ), 300.0 );
		$this->platform = [ $this->dto( 300.0, 'success' ) ];
		( new PaynowMetaKeys( $this->fresh( $order ) ) )->update_refund_detail( $this->platform[0] );
		$this->assertSame( 2, \substr_count( $this->query( $order ), '無法確定' ) );
	}

	/** @group error */
	public function test_舊明細查詢失敗時_仍留下無法確定的說明(): void {
		$order  = $this->create_order();
		$refund = $this->legacy_refund( $order, 300.0 );
		( new PaynowMetaKeys( $this->fresh( $order ) ) )->update_refund_detail( $this->dto( 300.0, 'success' ) );
		$filter = static fn(): \WP_Error => new \WP_Error( 'http_request_failed', 'cURL error 28: timed out' );
		\add_filter( 'pre_http_request', $filter, 20 );
		$note   = $this->query( $order );
		\remove_filter( 'pre_http_request', $filter, 20 );
		$this->assertStringContainsString( "#{$refund->get_id()}", $note );
		$this->assertStringContainsString( '無法確定', $note );
	}

	/** @group happy */
	public function test_手動退款不受影響(): void {
		$order  = $this->create_order();
		$refund = \wc_create_refund(
			[
				'order_id' => $order->get_id(),
				'amount'   => 300.0,
			]
		);
		\assert( $refund instanceof \WC_Order_Refund );
		$this->assertStringNotContainsString( "#{$refund->get_id()}", $this->query( $order ) );
		$this->assertInstanceOf( \WC_Order_Refund::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 1, $this->sent );
	}

	// endregion

	// region 同金額、重複按、同時按

	/** @group security */
	public function test_兩筆同金額_第二筆逾時時不拿第一筆的結果來用(): void {
		$order      = $this->create_order();
		$this->next = [ 'success', 'timeout-lost' ];
		$this->refund( $order, 300.0 );
		$this->refund( $order, 300.0 );
		$this->query( $order );
		$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 300.0 ) );
		$this->assertCount( 2, $this->sent );
		$this->assert_refunded( $order, 600.0 );
	}

	/** @group edge */
	public function test_兩筆同金額都成功_第二筆逾時後各自對應(): void {
		$order      = $this->create_order();
		$this->next = [ 'success', 'timeout-success' ];
		$this->refund( $order, 300.0 );
		$this->refund( $order, 300.0 );
		$this->query( $order );
		$uuids = [];
		foreach ( $this->fresh( $order )->get_refunds() as $refund ) {
			$refund->read_meta_data( true );
			$uuids[] = (string) $refund->get_meta( RefundManager::UUID );
		}
		\sort( $uuids );
		$expected = \array_column( $this->platform, 'uuid' );
		\sort( $expected );
		$this->assertSame( $expected, $uuids );
	}

	/** @group security */
	public function test_同金額有多筆拒絕時不自動判定(): void {
		$order      = $this->create_order();
		$this->next = [ 'timeout-rejected' ];
		$this->refund( $order, 300.0 );
		\array_unshift( $this->platform, $this->dto( 300.0, 'rejected' ) );
		$this->assert_undecided( $order, $this->query( $order ), 300.0 );
	}

	/**
	 * @group security
	 * @dataProvider provide_undecided_sends
	 */
	public function test_逾時後重複按退款_不會送出第二次( string $next ): void {
		$order      = $this->create_order();
		$this->next = [ $next ];
		$this->refund( $order, 1000.0 );
		for ( $i = 0; $i < 3; $i++ ) {
			$this->assertInstanceOf( \WP_Error::class, $this->refund( $order, 1000.0 ) );
		}
		$this->assertCount( 1, $this->sent );
	}

	/** @return array<string, array{string}> */
	public static function provide_undecided_sends(): array {
		return [
			'平台沒收到' => [ 'timeout-lost' ],
			'平台已退款' => [ 'timeout-success' ],
			'平台已拒絕' => [ 'timeout-rejected' ],
			'回覆處理中' => [ 'processing' ],
		];
	}

	/**
	 * 第一筆還在等 PayNow 時，另一個人按退款
	 *
	 * @group security
	 * @dataProvider provide_undecided_sends
	 */
	public function test_同時按退款_只送出一次( string $next ): void {
		$order      = $this->create_order();
		$second     = null;
		$this->next = [
			function ( float $amount ) use ( $order, $next, &$second ): mixed {
				$second     = $this->refund( $this->fresh( $order ), $amount );
				$this->next = [ $next ];
				\array_pop( $this->sent );
				return $this->mock_http(
					false,
					[
						'method' => 'POST',
						'body'   => (string) \wp_json_encode( [ 'amount' => $amount ] ),
					],
					'https://sandboxapi.paynow.com.tw/api/v1/payment-intents/x/refunds'
				);
			},
		];
		$this->refund( $order, 1000.0 );
		$this->assertInstanceOf( \WP_Error::class, $second );
		$this->assertCount( 1, $this->sent );
	}

	/** @group happy */
	public function test_明確被拒絕後可以重新退款(): void {
		$order      = $this->create_order();
		$this->next = [ 'rejected', 'success' ];
		$this->refund( $order, 1000.0 );
		$this->refund( $order, 1000.0 );
		$this->assertCount( 2, $this->sent );
		$this->assertSame( 'refunded', $this->fresh( $order )->get_status() );
		$this->assertStringNotContainsString( '可以重新退款', $this->query( $order ) );
	}

	// endregion
}
