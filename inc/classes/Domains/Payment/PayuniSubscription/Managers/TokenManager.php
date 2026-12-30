<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Managers;

use J7\PowerCheckout\Domains\Payment\Payuni\Http\DoActionClient;
use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Services\PayuniSubscriptionGateway;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\CreditTokenHelper;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\PayuniSubscriptionMetaKeys;
use J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers\SubscriptionBridge;
use J7\PowerCheckout\Plugin;

/**
 * 首期 / 付續訂單（綁卡）付款成功後：存 CreditHash 為付款 Token、綁到訂單所有訂閱；0 元綁卡單取消授權
 *
 * 由 StatusManager 的 `power_checkout_payuni_payment_settled` 觸發（驗章、MerID、金額防線都通過之後），
 * 只處理 payuni_subscription 且標記「綁卡中」的訂單：續扣回應即使帶 CreditHash 也不會重複建 Token。
 * 永不拋例外（不得影響已完成的入帳）。
 */
final class TokenManager {

	/** Register hooks @return void */
	public static function register_hooks(): void {
		\add_action( 'power_checkout_payuni_payment_settled', [ __CLASS__, 'handle_settled' ], 10, 2 );
		\add_filter( 'power_checkout_payuni_expected_amount', [ __CLASS__, 'filter_expected_amount' ], 10, 2 );
		\add_filter( 'wc_subscriptions_object_data', [ __CLASS__, 'filter_copied_meta' ], 10, 4 );
	}

	/**
	 * WooCommerce Subscriptions 複製 meta（首期單 → 訂閱、訂閱 → 續訂單）時，排除每次付款嘗試專屬的 meta
	 *
	 * 只處理本付款方式的物件，其他付款方式的複製行為不變。
	 *
	 * @param mixed $data        要複製的 meta（meta_key => value）
	 * @param mixed $to_object   複製目標
	 * @param mixed $from_object 複製來源
	 * @param mixed $copy_type   subscription / parent / renewal_order / resubscribe_order
	 * @return mixed
	 */
	public static function filter_copied_meta( mixed $data, mixed $to_object = null, mixed $from_object = null, mixed $copy_type = '' ): mixed {
		if ( ! \is_array( $data ) ) {
			return $data;
		}
		$ours = static fn ( mixed $object ): bool => $object instanceof \WC_Order && PayuniSubscriptionGateway::ID === $object->get_payment_method();
		if ( ! $ours( $from_object ) && ! $ours( $to_object ) ) {
			return $data;
		}
		$excluded = PayuniSubscriptionMetaKeys::NOT_COPYABLE;
		if ( 'subscription' !== $copy_type ) {
			$excluded = [ ...$excluded, ...PayuniSubscriptionMetaKeys::SUBSCRIPTION_ONLY ];
		}
		return \array_diff_key( $data, \array_flip( $excluded ) );
	}

	/**
	 * 0 元首期綁卡單：金額防線改認綁卡授權金額
	 *
	 * @param mixed     $amount 預設應收
	 * @param \WC_Order $order  訂單
	 * @return mixed
	 */
	public static function filter_expected_amount( mixed $amount, \WC_Order $order ): mixed {
		if ( PayuniSubscriptionGateway::ID !== $order->get_payment_method() ) {
			return $amount;
		}
		$bind_amount = PayuniSubscriptionMetaKeys::get_bind_amount( $order );
		return $bind_amount > 0 && (float) $order->get_total() <= 0 ? $bind_amount : $amount;
	}

	/**
	 * 付款成功
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $inner PAYUNi 已驗章解密的內層
	 * @return void
	 */
	public static function handle_settled( \WC_Order $order, array $inner ): void {
		if ( PayuniSubscriptionGateway::ID !== $order->get_payment_method() || 'yes' !== $order->get_meta( PayuniSubscriptionMetaKeys::BIND_PENDING ) ) {
			return;
		}

		try {
			self::save_token( $order, $inner );
		} catch ( \Throwable $e ) {
			$order->add_order_note( '❌ PAYUNi 定期定額儲存信用卡 Token 失敗：' . $e->getMessage() . '。續扣會失敗，請請顧客重新付款綁卡。' );
			Plugin::logger(
				'PAYUNi 定期定額儲存 Token 失敗',
				'error',
				[
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				]
				);
		}

		try {
			self::maybe_void_bind_authorization( $order, $inner );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				'PAYUNi 定期定額取消綁卡授權失敗',
				'error',
				[
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				]
				);
		}

		$order->delete_meta_data( PayuniSubscriptionMetaKeys::BIND_PENDING );
		$order->save_meta_data();
		self::note_cancelled_subscriptions( $order );
	}

	/**
	 * 首期訂單取消時訂閱會一起取消，之後訂單收款恢復，WooCommerce Subscriptions 不會恢復訂閱：提醒商家處理（never-throw）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	private static function note_cancelled_subscriptions( \WC_Order $order ): void {
		try {
			$ids = [];
			foreach ( SubscriptionBridge::get_related_subscriptions( $order ) as $subscription ) {
				if ( $subscription->has_status( [ 'cancelled', 'pending-cancel' ] ) ) {
					$ids[] = '#' . $subscription->get_id();
				}
			}
			if ( [] !== $ids ) {
				$order->add_order_note( '⚠️ 已收到款項，但訂閱 ' . \implode( '、', $ids ) . ' 先前已隨訂單取消，不會自動恢復，也不會自動續扣。請聯絡顧客，再決定重新建立訂閱或退款。' );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "PAYUNi 定期定額檢查訂單 #{$order->get_id()} 的訂閱狀態失敗", 'error', [ 'error' => $e->getMessage() ] );
		}
	}

	/**
	 * 存 Token 並綁到相關訂閱
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $inner 內層
	 * @return void
	 * @throws \RuntimeException 回應沒有 CreditHash / 訪客訂單
	 */
	private static function save_token( \WC_Order $order, array $inner ): void {
		$credit_hash = \is_scalar( $inner['CreditHash'] ?? null ) ? (string) $inner['CreditHash'] : '';
		if ( '' === $credit_hash ) {
			throw new \RuntimeException( 'PAYUNi 回應沒有 CreditHash（商店可能未開通信用卡 Token 功能）' );
		}

		$customer_id = (int) $order->get_customer_id();
		if ( $customer_id <= 0 ) {
			throw new \RuntimeException( '訪客訂單無法綁定信用卡 Token' );
		}

		$token = self::find_existing_token( $customer_id, $credit_hash ) ?? new \WC_Payment_Token_CC();
		$token->set_token( $credit_hash );
		$token->set_gateway_id( PayuniSubscriptionGateway::ID );
		$token->set_user_id( $customer_id );
		$token->set_card_type( self::card_type( $inner ) );
		$token->set_last4( self::last4( $inner ) );
		[ $month, $year ] = self::expiry( $inner );
		$token->set_expiry_month( $month );
		$token->set_expiry_year( $year );

		$credit_token = self::credit_token_for( $order );
		$token->update_meta_data( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN, $credit_token );
		$token->save();

		$order->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, (string) $token->get_id() );
		$order->save_meta_data();

		$bound = [];
		foreach ( SubscriptionBridge::get_related_subscriptions( $order ) as $subscription ) {
			$subscription->update_meta_data( PayuniSubscriptionMetaKeys::SUB_TOKEN_ID, (string) $token->get_id() );
			$subscription->add_payment_token( $token );
			// 付續訂單重新綁卡：訂閱若還是別的付款方式（例如 woomp），改為本付款方式才會由新卡續扣
			if ( PayuniSubscriptionGateway::ID !== $subscription->get_payment_method() && SubscriptionBridge::is_subscription( $subscription ) ) {
				$subscription->update_meta_data( PayuniSubscriptionMetaKeys::SUB_MIGRATED_FROM, $subscription->get_payment_method() );
				$subscription->set_payment_method( PayuniSubscriptionGateway::ID );
			}
			$subscription->save();
			$bound[] = '#' . $subscription->get_id();
		}

		$order->add_order_note(
			\sprintf(
				'PAYUNi 定期定額已綁定信用卡（末四碼 %1$s，Token #%2$d）%3$s',
				$token->get_last4() ?: '----',
				$token->get_id(),
				$bound ? '，套用到訂閱 ' . \implode( '、', $bound ) : ''
			)
		);
	}

	/**
	 * 綁卡時送出的 CreditToken（建單時記在訂單上；沒有就用訂單 email 規則）
	 *
	 * @param \WC_Order $order 訂單
	 * @return string
	 */
	public static function credit_token_for( \WC_Order $order ): string {
		$stored = $order->get_meta( PayuniSubscriptionMetaKeys::TOKEN_CREDIT_TOKEN );
		return \is_string( $stored ) && CreditTokenHelper::is_valid( $stored ) ? $stored : CreditTokenHelper::for_order( $order );
	}

	/**
	 * 0 元首期綁卡單：付款成功後立刻取消授權（顧客不會真的被扣綁卡金額）
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $inner 內層
	 * @return void
	 */
	private static function maybe_void_bind_authorization( \WC_Order $order, array $inner ): void {
		$bind_amount = PayuniSubscriptionMetaKeys::get_bind_amount( $order );
		if ( $bind_amount <= 0 ) {
			return;
		}

		$trade_no = \is_scalar( $inner['TradeNo'] ?? null ) ? (string) $inner['TradeNo'] : '';
		try {
			( new DoActionClient( $order ) )->cancel_auth( $trade_no );
			( new PayuniMetaKeys( $order ) )->update_capture_status( 'voided' );
			$order->add_order_note( "PAYUNi 定期定額綁卡授權 {$bind_amount} 元已取消授權（TradeNo：{$trade_no}），顧客不會被扣款" );
		} catch ( \Throwable $e ) {
			$order->add_order_note( "⚠️ PAYUNi 定期定額綁卡授權 {$bind_amount} 元取消授權失敗：{$e->getMessage()}。請到 PAYUNi 商家後台手動取消授權（TradeNo：{$trade_no}）" );
			throw $e;
		}
	}

	/**
	 * 同一顧客、同一 CreditHash 已存在的 Token（重新付款不重複建）
	 *
	 * @param int    $customer_id 顧客 ID
	 * @param string $credit_hash CreditHash
	 * @return \WC_Payment_Token_CC|null
	 */
	private static function find_existing_token( int $customer_id, string $credit_hash ): ?\WC_Payment_Token_CC {
		foreach ( \WC_Payment_Tokens::get_customer_tokens( $customer_id, PayuniSubscriptionGateway::ID ) as $token ) {
			if ( $token instanceof \WC_Payment_Token_CC && \hash_equals( (string) $token->get_token(), $credit_hash ) ) {
				return $token;
			}
		}
		return null;
	}

	/**
	 * 卡號末四碼
	 *
	 * @param array<string, mixed> $inner 內層
	 * @return string
	 */
	private static function last4( array $inner ): string {
		$value = \is_scalar( $inner['Card4No'] ?? null ) ? (string) $inner['Card4No'] : '';
		return 1 === \preg_match( '/^\d{4}$/', $value ) ? $value : '0000';
	}

	/**
	 * Token 到期月 / 年（CreditLife MMYY；沒有就給遠期，避免 WC 驗證失敗）
	 *
	 * @param array<string, mixed> $inner 內層
	 * @return array{0: string, 1: string}
	 */
	private static function expiry( array $inner ): array {
		$life = \is_scalar( $inner['CreditLife'] ?? null ) ? (string) $inner['CreditLife'] : '';
		if ( 1 === \preg_match( '/^(0[1-9]|1[0-2])(\d{2})$/', $life, $m ) ) {
			return [ $m[1], '20' . $m[2] ];
		}
		return [ '12', (string) ( (int) \gmdate( 'Y' ) + 10 ) ];
	}

	/**
	 * 卡別（PAYUNi 只回卡號前六碼時以 BIN 粗判，判不出來給 visa 讓 WC 正常顯示）
	 *
	 * @param array<string, mixed> $inner 內層
	 * @return string
	 */
	private static function card_type( array $inner ): string {
		$bin = \is_scalar( $inner['Card6No'] ?? null ) ? (string) $inner['Card6No'] : '';
		return match ( true ) {
			\str_starts_with( $bin, '4' ) => 'visa',
			1 === \preg_match( '/^(5[1-5]|2[2-7])/', $bin ) => 'mastercard',
			1 === \preg_match( '/^35/', $bin ) => 'jcb',
			1 === \preg_match( '/^3[47]/', $bin ) => 'american express',
			1 === \preg_match( '/^62/', $bin ) => 'unionpay',
			default => 'visa',
		};
	}
}
