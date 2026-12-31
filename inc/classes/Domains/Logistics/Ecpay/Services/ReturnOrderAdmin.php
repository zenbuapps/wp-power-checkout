<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Logistics\Ecpay\Services;

use J7\PowerCheckout\Domains\Logistics\Ecpay\Managers\ReturnOrderManager;
use J7\PowerCheckout\Domains\Logistics\Shared\Enums\LogisticsSubType;
use J7\PowerCheckout\Domains\Logistics\Shared\Helpers\LogisticsMetaKeys;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;

/** 後台訂單頁：顯示綠界退貨單號，並讓店家確認後放行再建立一張 */
final class ReturnOrderAdmin {

	/** @var string 訂單動作：放行再建立一張退貨單 */
	public const ACTION_RELEASE = 'pc_ecpay_return_release';

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'woocommerce_admin_order_data_after_shipping_address', [ __CLASS__, 'render' ] );
		\add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_order_actions' ], 10, 2 );
		\add_action( 'woocommerce_order_action_' . self::ACTION_RELEASE, [ __CLASS__, 'handle_release' ] );
	}

	/**
	 * 顯示退貨單（物流停用後仍顯示）
	 *
	 * @param mixed $order 訂單
	 * @return void
	 */
	public static function render( mixed $order ): void {
		$order = self::get_ecpay_order( $order );
		if ( null === $order ) {
			return;
		}
		$records = \array_reverse( ( new ReturnOrderManager( $order ) )->get_records() );
		if ( [] === $records ) {
			return;
		}

		echo '<div class="pc-ecpay-return" style="clear:both;overflow-wrap:anywhere;"><h3>' . \esc_html__( '綠界退貨單', 'power_checkout' ) . '</h3>';
		foreach ( $records as $record ) {
			self::render_record( $record );
		}
		echo '</div>';
	}

	/**
	 * 顯示一筆退貨單
	 *
	 * @param array{id: string, status: string, ref: string, trade_no: string, order_no: string, booking_no: string, sub_type: string, created_at: int, released: bool, notify_status: string, notify_name: string} $record 紀錄
	 * @return void
	 */
	private static function render_record( array $record ): void {
		$is_success = ReturnOrderManager::STATUS_SUCCESS === $record['status'];
		$state      = match ( $record['status'] ) {
			ReturnOrderManager::STATUS_SUCCESS => \__( '已建立', 'power_checkout' ),
			ReturnOrderManager::STATUS_SENDING => \__( '建立中', 'power_checkout' ),
			default => \__( '結果不明', 'power_checkout' ),
		};
		if ( $record['released'] ) {
			$state .= \__( '（先前的退貨單）', 'power_checkout' );
		}

		$rows = [
			\__( '狀態', 'power_checkout' )      => $state,
			\__( '退貨編號', 'power_checkout' )    => $record['order_no'],
			\__( '綠界逆物流編號', 'power_checkout' ) => $record['trade_no'] ?: $record['ref'],
			\__( '託運單號', 'power_checkout' )    => $record['booking_no'],
			\__( '退貨貨態', 'power_checkout' )    => $record['notify_name'] ?: $record['notify_status'],
			\__( '建立時間', 'power_checkout' )    => $record['created_at'] > 0 ? (string) \wp_date( 'Y-m-d H:i', $record['created_at'] ) : '',
		];

		echo '<p>';
		foreach ( $rows as $label => $value ) {
			if ( '' !== $value ) {
				echo '<strong style="display:inline;">' . \esc_html( $label ) . '：</strong>' . \esc_html( $value ) . '<br>';
			}
		}
		echo '</p>';

		$hint = '';
		if ( $is_success && !$record['released'] && LogisticsSubType::is_returnable_home( $record['sub_type'] ) && '' === $record['trade_no'] . $record['ref'] ) {
			$hint = \__( '綠界建立宅配退貨單時不會提供單號，收到綠界的貨態通知後會顯示在這裡，也可以到綠界後台查看。', 'power_checkout' );
		}
		if ( ReturnOrderManager::STATUS_UNKNOWN === $record['status'] && !$record['released'] ) {
			// 需要店家先處理的狀態：用警告樣式，與一般說明文字區分（issue #245）
			\printf(
				'<div class="pc-return-warning" role="note" style="margin:0 0 12px;padding:10px 12px;border-left:3px solid #dba617;background:#fcf9e8;color:#1d2327;font-size:13px;line-height:1.5;overflow-wrap:anywhere;"><strong style="display:block;">%1$s</strong>%2$s</div>',
				\esc_html__( '退貨單結果不明，請先確認', 'power_checkout' ),
				\esc_html( ReturnOrderManager::unknown_message() )
			);
		}
		if ( '' !== $hint ) {
			echo '<p class="description">' . \esc_html( $hint ) . '</p>';
		}
	}

	/**
	 * 加入訂單動作
	 *
	 * @param array<string, string> $actions 訂單動作
	 * @param mixed                 $order   訂單
	 * @return array<string, string>
	 */
	public static function add_order_actions( array $actions, mixed $order = null ): array {
		$order = self::get_ecpay_order( $order );
		if ( null === $order || !ProviderUtils::is_enabled( EcpayLogisticsProvider::ID ) ) {
			return $actions;
		}
		$active = ( new ReturnOrderManager( $order ) )->get_active();
		$label  = ReturnOrderManager::release_label( $active['status'] ?? '' );
		if ( '' !== $label ) {
			$actions[ self::ACTION_RELEASE ] = $label;
		}
		return $actions;
	}

	/**
	 * 放行再建立一張退貨單（只解除限制，不會呼叫綠界）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function handle_release( \WC_Order $order ): void {
		if ( null === self::get_ecpay_order( $order ) ) {
			return;
		}
		try {
			( new ReturnOrderManager( $order ) )->release();
		} catch ( \Throwable $e ) {
			Plugin::logger( '綠界退貨單放行失敗', 'error', [ 'error' => $e->getMessage() ] );
			$order->add_order_note( '❌ ' . \esc_html( $e->getMessage() ) );
		}
	}

	/**
	 * 使用綠界物流的訂單
	 *
	 * @param mixed $order 訂單
	 * @return \WC_Order|null 不是綠界物流的訂單回 null
	 */
	private static function get_ecpay_order( mixed $order ): \WC_Order|null {
		if ( !$order instanceof \WC_Order ) {
			return null;
		}
		$provider_id = ( new LogisticsMetaKeys( $order ) )->get_provider_id();
		return '' === $provider_id || EcpayLogisticsProvider::ID === $provider_id ? $order : null;
	}
}
