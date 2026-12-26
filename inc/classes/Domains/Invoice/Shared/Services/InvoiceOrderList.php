<?php

declare( strict_types=1 );

namespace J7\PowerCheckout\Domains\Invoice\Shared\Services;

use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Interfaces\IInvoiceService;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/**
 * 訂單列表：發票狀態欄與「發票開立失敗」篩選（issue #150）
 *
 * 同時支援 HPOS 與傳統訂單儲存。失敗標記只存在於失敗中的訂單，
 * 查詢走 meta_key 索引，不受訂單總數影響。
 */
final class InvoiceOrderList {

	/** @var string 欄位 id */
	public const COLUMN = 'pc_invoice_status';

	/** @var array<string> 訂單列表 screen id（HPOS / 傳統） */
	public const SCREEN_IDS = [ 'woocommerce_page_wc-orders', 'edit-shop_order' ];

	/** @var string 篩選的網址參數 */
	private const QUERY_VAR = 'pc_invoice_filter';

	/** @var string 篩選值：開立失敗 */
	private const FILTER_FAILED = 'failed';

	/** @return void */
	public static function register_hooks(): void {
		if (!\is_admin()) {
			return;
		}
		// HPOS
		\add_filter( 'woocommerce_shop_order_list_table_columns', [ __CLASS__, 'add_column' ], 20 );
		\add_action( 'woocommerce_shop_order_list_table_custom_column', [ __CLASS__, 'render_column' ], 10, 2 );
		\add_action( 'woocommerce_order_list_table_restrict_manage_orders', [ __CLASS__, 'render_filter' ], 20 );
		\add_filter( 'woocommerce_shop_order_list_table_prepare_items_query_args', [ __CLASS__, 'filter_query' ], 20 );

		// 傳統訂單
		\add_filter( 'manage_edit-shop_order_columns', [ __CLASS__, 'add_column' ], 20 );
		\add_action( 'manage_shop_order_posts_custom_column', [ __CLASS__, 'render_column' ], 10, 2 );
		\add_action( 'restrict_manage_posts', [ __CLASS__, 'render_filter' ], 20 );
		\add_filter( 'request', [ __CLASS__, 'filter_legacy_request' ], 20 );

		\add_filter( 'default_hidden_columns', [ __CLASS__, 'hide_column_by_default' ], 20, 2 );
	}

	/**
	 * 在訂單狀態後面加上發票欄
	 *
	 * @param mixed $columns 欄位
	 * @return mixed
	 */
	public static function add_column( mixed $columns ): mixed {
		if (!\is_array( $columns )) {
			return $columns;
		}
		$label    = \__( '發票', 'power_checkout' );
		$position = \array_search( 'order_status', \array_keys( $columns ), true );
		if (false === $position) {
			$columns[ self::COLUMN ] = $label;
			return $columns;
		}
		return \array_slice( $columns, 0, $position + 1, true ) + [ self::COLUMN => $label ] + $columns;
	}

	/**
	 * 既有網站預設隱藏發票欄（可從「顯示項目設定」打開）
	 *
	 * @param mixed $hidden 預設隱藏的欄位
	 * @param mixed $screen 目前畫面
	 * @return mixed
	 */
	public static function hide_column_by_default( mixed $hidden, mixed $screen = null ): mixed {
		if (
			\is_array( $hidden )
			&& $screen instanceof \WP_Screen
			&& \in_array( $screen->id, self::SCREEN_IDS, true )
			&& !InvoiceFailureDefaults::is_new_install()
		) {
			$hidden[] = self::COLUMN;
		}
		return $hidden;
	}

	/**
	 * 發票欄內容
	 *
	 * @param mixed $column      欄位 id
	 * @param mixed $order_or_id 訂單（HPOS）或訂單 ID（傳統）
	 * @return void
	 */
	public static function render_column( mixed $column, mixed $order_or_id ): void {
		if (self::COLUMN !== $column) {
			return;
		}
		try {
			$order = $order_or_id instanceof \WC_Order ? $order_or_id : \wc_get_order( $order_or_id );
			if (!$order instanceof \WC_Order) {
				return;
			}

			$meta_keys = new MetaKeys( $order );
			if ($meta_keys->get_issued_data()) {
				$provider = ProviderUtils::get_provider( $meta_keys->get_provider_id() );
				$number   = $provider instanceof IInvoiceService ? $provider->get_invoice_number( $order ) : '';
				self::render_status( 'completed', \__( '已開立', 'power_checkout' ), $number );
				return;
			}

			$failure = $meta_keys->get_issue_failure();
			if ($failure) {
				self::render_status( 'failed', \__( '開立失敗', 'power_checkout' ), $failure['reason'] ?? '' );
				return;
			}

			if ($meta_keys->get_cancelled_data()) {
				self::render_status( 'cancelled', \__( '已作廢', 'power_checkout' ) );
				return;
			}
			echo '<span aria-hidden="true">—</span>';
		} catch (\Throwable $e) {
			Plugin::logger( "InvoiceOrderList::render_column 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * 篩選下拉選單：有失敗訂單（或正在使用此篩選）時才出現
	 *
	 * @param mixed $order_type 訂單類型 / 文章類型
	 * @return void
	 */
	public static function render_filter( mixed $order_type ): void {
		try {
			$is_active = self::is_filter_active();
			if ('shop_order' !== $order_type || ( !$is_active && !self::has_failed_orders() )) {
				return;
			}
			\printf(
				'<select name="%1$s" aria-label="%2$s"><option value="">%3$s</option><option value="%4$s"%5$s>%6$s</option></select>',
				\esc_attr( self::QUERY_VAR ),
				\esc_attr__( '依發票狀態篩選', 'power_checkout' ),
				\esc_html__( '所有發票狀態', 'power_checkout' ),
				\esc_attr( self::FILTER_FAILED ),
				\selected( $is_active, true, false ),
				\esc_html__( '發票開立失敗', 'power_checkout' )
			);
		} catch (\Throwable $e) {
			Plugin::logger( "InvoiceOrderList::render_filter 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * 套用篩選（HPOS）
	 *
	 * @param mixed $args wc_get_orders() 參數
	 * @return mixed
	 */
	public static function filter_query( mixed $args ): mixed {
		if (!\is_array( $args ) || !self::is_filter_active()) {
			return $args;
		}
		$condition = [
			'key'   => MetaKeys::get_issue_failed_key(),
			'value' => '1',
		];
		$existing  = $args['meta_query'] ?? [];
		// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
		$args['meta_query'] = \is_array( $existing ) && $existing ? [
			'relation' => 'AND',
			$existing,
			$condition,
		] : [ $condition ];
		return $args;
	}

	/**
	 * 套用篩選（傳統訂單列表的主查詢）
	 *
	 * @param mixed $query_vars 查詢參數
	 * @return mixed
	 */
	public static function filter_legacy_request( mixed $query_vars ): mixed {
		global $pagenow;
		if ('edit.php' !== $pagenow || !\is_array( $query_vars ) || 'shop_order' !== ( $query_vars['post_type'] ?? '' )) {
			return $query_vars;
		}
		return self::filter_query( $query_vars );
	}

	/** @return bool 目前是否套用「發票開立失敗」篩選 */
	private static function is_filter_active(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput
		return self::FILTER_FAILED === ( $_GET[ self::QUERY_VAR ] ?? '' ); // 只做全等比對，不輸出也不進查詢
	}

	/** @return bool 是否有發票開立失敗的訂單（不含垃圾桶） */
	private static function has_failed_orders(): bool {
		$ids = \wc_get_orders(
			[
				'type'       => 'shop_order',
				'status'     => \array_keys( \wc_get_order_statuses() ),
				'limit'      => 1,
				'return'     => 'ids',
				'meta_key'   => MetaKeys::get_issue_failed_key(), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			]
		);
		return \is_array( $ids ) && [] !== $ids;
	}

	/**
	 * 狀態標籤（沿用 WooCommerce 訂單狀態樣式）
	 *
	 * @param string $status WooCommerce 訂單狀態樣式名稱
	 * @param string $label  標籤文字
	 * @param string $detail 補充說明（發票號碼 / 失敗原因）
	 * @return void
	 */
	private static function render_status( string $status, string $label, string $detail = '' ): void {
		\printf( '<mark class="order-status status-%1$s"><span>%2$s</span></mark>', \esc_attr( $status ), \esc_html( $label ) );
		if ('' !== $detail) {
			\printf(
				'<small style="display:block;margin-top:4px;color:#50575e;line-height:1.4;overflow-wrap:anywhere;" title="%1$s">%2$s</small>',
				\esc_attr( $detail ),
				\esc_html( \mb_strimwidth( $detail, 0, 60, '…' ) )
			);
		}
	}
}
