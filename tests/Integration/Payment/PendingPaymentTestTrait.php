<?php

declare( strict_types=1 );

namespace Tests\Integration\Payment;

use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;

/** 「上一筆付款結果未定時改用別家付款」的共用測試工具（付款頁、傳統結帳、區塊版 Store API） */
trait PendingPaymentTestTrait {

	/** 含商品的待付款訂單（Store API 會依商品重算總額） */
	private function create_pending_order( string $gateway ): \WC_Order {
		\wc_load_cart();
		\WC()->payment_gateways()->payment_gateways()['bacs']->enabled = 'yes';
		$product = new \WC_Product_Simple();
		$product->set_name( '測試商品' );
		$product->set_regular_price( '1000' );
		$product->set_virtual( true );
		$product->save();

		$order = new \WC_Order();
		$order->add_product( $product );
		$order->set_currency( 'TWD' );
		$order->set_payment_method( $gateway );
		$order->set_billing_email( 'buyer@example.com' );
		$order->calculate_totals();
		$order->update_status( 'pending' );
		return $this->reload( $order );
	}

	private function reload( \WC_Order $order ): \WC_Order {
		\clean_post_cache( $order->get_id() );
		$fresh = \wc_get_order( $order->get_id() );
		$this->assertInstanceOf( \WC_Order::class, $fresh );
		return $fresh;
	}

	/** 在付款頁改用別的付款方式；回傳被導去的網址（空字串 = 放行） */
	private function switch_method( \WC_Order $order, string $method = 'bacs' ): string {
		$_POST['payment_method'] = $method;
		$redirect                = static function ( string $url ): string {
			throw new \RuntimeException( $url );
		};
		\add_filter( 'wp_redirect', $redirect );
		try {
			\do_action( 'woocommerce_before_pay_action', $this->reload( $order ) );
			return '';
		} catch ( \RuntimeException $e ) {
			return $e->getMessage();
		} finally {
			\remove_filter( 'wp_redirect', $redirect );
			unset( $_POST['payment_method'] );
		}
	}

	/** 區塊版付款 Store API checkout/{id} */
	private function store_api_pay( \WC_Order $order, string $method = 'bacs' ): \WP_REST_Response {
		$address = [
			'first_name' => '小明',
			'last_name'  => '王',
			'company'    => '',
			'address_1'  => '測試路 1 號',
			'address_2'  => '',
			'city'       => '信義區',
			'state'      => '台北市',
			'postcode'   => '110',
			'country'    => 'TW',
			'email'      => 'buyer@example.com',
			'phone'      => '0912345678',
		];
		$request = new \WP_REST_Request( 'POST', "/wc/store/v1/checkout/{$order->get_id()}" );
		$request->set_header( 'Nonce', \wp_create_nonce( 'wc_store_api' ) );
		$request->set_param( 'key', $order->get_order_key() );
		$request->set_param( 'billing_email', 'buyer@example.com' );
		$request->set_param( 'billing_address', $address );
		$request->set_param( 'shipping_address', $address );
		$request->set_param( 'payment_method', $method );
		return \rest_ensure_response( \rest_do_request( $request ) );
	}

	/** 三個入口都要擋下，而且付款方式沒有被改掉 */
	private function assert_blocked( \WC_Order $order ): void {
		$gateway = $this->reload( $order )->get_payment_method();
		\wc_clear_notices();
		$this->assertStringContainsString( 'pay_for_order', $this->switch_method( $order ), '付款頁應擋下' );
		$this->assertStringContainsString( '付款確認中', (string) \wp_json_encode( \wc_get_notices( 'error' ), \JSON_UNESCAPED_UNICODE ) );
		\wc_clear_notices();

		$_POST['payment_method'] = 'bacs';
		try {
			\do_action( 'woocommerce_resume_order', $order->get_id() );
			$this->fail( '傳統結帳應中止' );
		} catch ( \Exception $e ) {
			$this->assertStringContainsString( '付款確認中', $e->getMessage() );
		} finally {
			unset( $_POST['payment_method'] );
		}

		$response = $this->store_api_pay( $order );
		$this->assertSame( 400, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'power_checkout_payment_pending', $response->get_data()['code'] );
		$this->assertSame( $gateway, $this->reload( $order )->get_payment_method() );
	}

	/** 付款頁放行，區塊版也能真的付款 */
	private function assert_allowed( \WC_Order $order ): void {
		$this->assertSame( '', $this->switch_method( $order ), '付款頁應放行' );
		$response = $this->store_api_pay( $order );
		$this->assertSame( 200, $response->get_status(), (string) \wp_json_encode( $response->get_data() ) );
		$this->assertSame( 'bacs', $this->reload( $order )->get_payment_method() );
	}

	/**
	 * 已收款但金額不符：訂單轉保留，重複收到同一筆時不重複寄信、扣庫存與留備註，過多久都不能再付款
	 *
	 * @param \WC_Order $order   訂單
	 * @param callable  $receive 收到金額不符的付款（呼叫兩次）
	 */
	private function assert_held_once( \WC_Order $order, callable $receive ): void {
		$item    = \current( $order->get_items() );
		$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
		$this->assertInstanceOf( \WC_Product::class, $product );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();

		$mails = [];
		$catch = static function ( mixed $pre, array $mail ) use ( &$mails ): bool {
			$mails[] = $mail['subject'];
			return true;
		};
		\add_filter( 'pre_wp_mail', $catch, 10, 2 );
		try {
			$receive();
			$first = $mails;
			$receive();
			$receive();
		} finally {
			\remove_filter( 'pre_wp_mail', $catch );
		}

		$fresh = $this->reload( $order );
		$this->assertSame( 'on-hold', $fresh->get_status() );
		$this->assertNotSame( '', $fresh->get_transaction_id() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符' ), '備註只留一次' );
		$this->assertNotSame( [], $first, '前提：轉保留時 WooCommerce 會寄信' );
		$this->assertSame( \array_unique( $first ), $first, '同一封信不可寄兩次' );
		$this->assertSame( $first, $mails, '重複收到時不可再寄信' );
		$this->assertSame( 9, (int) \wc_get_product( $product->get_id() )->get_stock_quantity(), '庫存只扣一次' );

		$this->travel( $order, 30 * \DAY_IN_SECONDS );
		$this->assertFalse( $this->reload( $order )->needs_payment() );
		$this->assertNotSame( 200, $this->store_api_pay( $order )->get_status(), '過多久都不可改用別家付款' );
		$this->assertSame( $fresh->get_payment_method(), $this->reload( $order )->get_payment_method() );
	}

	/** 商家處理完金額不符的款項，把訂單改回等待付款：再收到同一筆也不可又轉保留，顧客可以重新付款 */
	private function assert_reopened_by_merchant( \WC_Order $order, callable $receive ): void {
		$this->reload( $order )->update_status( 'pending' );
		$receive();
		$this->assertSame( 'pending', $this->reload( $order )->get_status() );
		$this->assertSame( 1, $this->count_notes( $order, '金額不符' ) );
		$this->assert_allowed( $order );
	}

	/** 訂單已因另一家的款項保留：模擬另一家金額不符 */
	private function hold_by_other( \WC_Order $order ): void {
		$fresh = $this->reload( $order );
		PendingPaymentWindow::hold( $fresh, 'other_gateway', '別家', 'OTHER-REF', '900', 1000, 'OTHER-TXN' );
		$this->assertSame( 'on-hold', $this->reload( $order )->get_status() );
	}

	/** 讓等待時間過去 */
	private function travel( \WC_Order $order, int $seconds ): void {
		$fresh   = $this->reload( $order );
		$records = \array_map(
			static fn( array $record ): array => [
				...$record,
				'since' => $record['since'] - $seconds,
			],
			(array) $fresh->get_meta( PendingPaymentWindow::META_KEY )
		);
		$fresh->update_meta_data( PendingPaymentWindow::META_KEY, $records );
		$fresh->save();
	}

	/** 商家按「允許顧客改用其他付款方式」 */
	private function release( \WC_Order $order ): void {
		$fresh = $this->reload( $order );
		$this->assertArrayHasKey( PendingPaymentWindow::ACTION_RELEASE, \apply_filters( 'woocommerce_order_actions', [], $fresh ) );
		\do_action( 'woocommerce_order_action_' . PendingPaymentWindow::ACTION_RELEASE, $fresh );
	}

	/** 讓訂單超過庫存保留時間，由 WooCommerce 真正的流程自動取消 */
	private function cancel_by_timeout( \WC_Order $order, bool $is_cancelled = true ): void {
		global $wpdb;
		\update_option( 'woocommerce_manage_stock', 'yes' );
		\update_option( 'woocommerce_hold_stock_minutes', '60' );
		$fresh = $this->reload( $order );
		$fresh->set_created_via( 'checkout' );
		$fresh->save();
		$old = \gmdate( 'Y-m-d H:i:s', \time() - 2 * \DAY_IN_SECONDS );
		$wpdb->update( "{$wpdb->prefix}wc_orders", [ 'date_updated_gmt' => $old ], [ 'id' => $order->get_id() ] );
		$wpdb->update(
			$wpdb->posts,
			[
				'post_modified'     => $old,
				'post_modified_gmt' => $old,
			],
			[ 'ID' => $order->get_id() ]
		);
		\clean_post_cache( $order->get_id() );
		\wc_cancel_unpaid_orders();
		$this->assertSame( $is_cancelled ? 'cancelled' : 'pending', $this->reload( $order )->get_status(), '前提：WooCommerce 自動取消的結果' );
	}

	/** @var bool 這個測試是否已註冊信件 hook */
	private bool $has_mail_hooks = false;

	/**
	 * 執行期間寄出的信件標題與狀態變更的次數；商品改成管理庫存（10 件）
	 *
	 * @param \WC_Order         $order    訂單
	 * @param callable(): void  $callback 要執行的動作
	 * @return array{mails: array<int, string>, changes: array<int, string>, stock: int}
	 */
	private function watch( \WC_Order $order, callable $callback ): array {
		$item    = \current( $order->get_items() );
		$product = $item instanceof \WC_Order_Item_Product ? $item->get_product() : null;
		$this->assertInstanceOf( \WC_Product::class, $product );
		$product->set_manage_stock( true );
		$product->set_stock_quantity( 10 );
		$product->save();
		// 其他測試可能已建立過信件物件，hook 隨測試還原而消失；每個測試重新註冊一次
		if ( ! $this->has_mail_hooks ) {
			\remove_all_actions( 'woocommerce_order_status_pending_to_processing_notification' );
			\remove_all_actions( 'woocommerce_order_status_cancelled_to_processing_notification' );
			\WC_Emails::instance()->init();
			$this->has_mail_hooks = true;
		}

		$mails   = [];
		$changes = [];
		$mail    = static function ( mixed $pre, array $args ) use ( &$mails ): bool {
			$mails[] = $args['subject'];
			return true;
		};
		$change  = static function ( int $id, string $from, string $to ) use ( &$changes ): void {
			$changes[] = "{$from}>{$to}";
		};
		\add_filter( 'pre_wp_mail', $mail, 10, 2 );
		\add_action( 'woocommerce_order_status_changed', $change, 10, 3 );
		try {
			$callback();
		} finally {
			\remove_filter( 'pre_wp_mail', $mail );
			\remove_action( 'woocommerce_order_status_changed', $change );
		}
		return [
			'mails'   => $mails,
			'changes' => $changes,
			'stock'   => (int) \wc_get_product( $product->get_id() )->get_stock_quantity(),
		];
	}

	/** 入帳只發生一次：信件不重複、狀態變更一次、庫存扣一次 */
	private function assert_settled_once( array $watched, string $from ): void {
		$this->assertSame( [ "{$from}>processing" ], $watched['changes'], '狀態變更的 hook 只觸發一次' );
		$this->assertNotSame( [], $watched['mails'], '前提：入帳會寄信' );
		$this->assertSame( \array_unique( $watched['mails'] ), $watched['mails'], '同一封信只寄一次' );
		$this->assertSame( 9, $watched['stock'], '庫存只扣一次' );
	}

	/**
	 * 讓訂單寫入失敗
	 *
	 * @param string   $mode     once = 失敗一次；always = 整個請求都失敗；exception = 其他外掛在存檔前丟例外
	 * @param string   $needle   寫入內容含這段文字才失敗
	 * @param callable $callback 要執行的動作
	 */
	private function with_failing_save( string $mode, string $needle, callable $callback ): void {
		global $wpdb;
		$failed        = 0;
		$query         = static function ( string $sql ) use ( $mode, $needle, &$failed ): string {
			if ( 1 === \preg_match( '/^\s*(UPDATE|INSERT INTO)\s+`?\w*(wc_orders|posts|postmeta|wc_orders_meta)`?\s/i', $sql ) && \str_contains( $sql, $needle ) && ( 'always' === $mode || 0 === $failed ) ) {
				++$failed;
				return 'UPDATE pc_table_locked SET a = 1';
			}
			return $sql;
		};
		$throw         = static function () use ( &$failed ): void {
			++$failed;
			throw new \Exception( '其他外掛出錯' );
		};
		$is_suppressed = $wpdb->suppress_errors( true );
		'exception' === $mode ? \add_action( 'woocommerce_before_order_object_save', $throw ) : \add_filter( 'query', $query );
		try {
			$callback();
		} finally {
			\remove_action( 'woocommerce_before_order_object_save', $throw );
			\remove_filter( 'query', $query );
			$wpdb->suppress_errors( $is_suppressed );
		}
		$this->assertGreaterThan( 0, $failed, '前提：真的有寫入失敗' );
	}

	/** 訂單備註中含指定文字的數量 */
	private function count_notes( \WC_Order $order, string $text ): int {
		return \count( \array_filter( \wc_get_order_notes( [ 'order_id' => $order->get_id() ] ), static fn( $note ): bool => \str_contains( $note->content, $text ) ) );
	}
}
