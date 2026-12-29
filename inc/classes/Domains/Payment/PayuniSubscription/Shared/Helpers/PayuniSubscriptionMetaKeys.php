<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniSubscription\Shared\Helpers;

/**
 * PAYUNi 定期定額專用 meta key（交易編號 / 付款明細沿用 PayuniMetaKeys 的 `_pc_payuni_*`）
 *
 * 訂閱：
 *  - _pc_payuni_sub_token_id            本外掛綁定的 WC_Payment_Token ID
 *  - _pc_payuni_sub_legacy_credit_token 沿用 woomp 舊 Token 時反查到的 CreditToken（快取）
 *  - _pc_payuni_sub_migrated_from       從哪個 woomp 付款方式改過來
 * 訂單：
 *  - _pc_payuni_sub_bind_pending        顧客剛發起綁卡付款（首期 / 付續訂單），付款成功時要存 Token
 *  - _pc_payuni_sub_bind_amount         0 元首期綁卡時實際送出的授權金額
 *  - _pc_payuni_sub_charge_started_at   續扣送出時間（防重複扣款）
 *  - _pc_payuni_sub_charge_unknown      續扣結果未知、等待對帳（'yes'）
 *  - _pc_payuni_sub_reconcile_round     續扣對帳次數
 * Token meta：
 *  - _pc_payuni_credit_token            綁定時送出的 CreditToken
 */
final class PayuniSubscriptionMetaKeys {

	public const SUB_TOKEN_ID            = '_pc_payuni_sub_token_id';
	public const SUB_LEGACY_CREDIT_TOKEN = '_pc_payuni_sub_legacy_credit_token';
	public const SUB_MIGRATED_FROM       = '_pc_payuni_sub_migrated_from';
	public const BIND_PENDING            = '_pc_payuni_sub_bind_pending';
	public const BIND_AMOUNT             = '_pc_payuni_sub_bind_amount';
	public const CHARGE_STARTED_AT       = '_pc_payuni_sub_charge_started_at';
	public const CHARGE_UNKNOWN          = '_pc_payuni_sub_charge_unknown';
	public const RECONCILE_ROUND         = '_pc_payuni_sub_reconcile_round';
	public const TOKEN_CREDIT_TOKEN      = '_pc_payuni_credit_token';

	/**
	 * 每次付款嘗試專屬、不可被 WooCommerce Subscriptions 從首期單 → 訂閱 → 續訂單複製的 meta
	 *
	 * 交易編號歷史若被複製，Notify / 查詢依編號找單會對到錯的訂單；綁卡旗標被複製會讓續訂單重跑綁卡。
	 */
	public const NOT_COPYABLE = [
		'_pc_payuni_trade_no',
		'_pc_payuni_trade_no_history',
		'_pc_payuni_redirect_pending',
		'_pc_payuni_payment_detail',
		'_pc_payuni_payment_info',
		'_pc_payuni_capture_status',
		'_pc_handled_payments',
		'_pc_timeout_cancelled',
		self::BIND_PENDING,
		self::BIND_AMOUNT,
		self::CHARGE_STARTED_AT,
		self::CHARGE_UNKNOWN,
		self::RECONCILE_ROUND,
		self::TOKEN_CREDIT_TOKEN,
	];

	/** 只留在訂閱、不複製到續訂 / 重新訂閱單的 meta */
	public const SUBSCRIPTION_ONLY = [
		self::SUB_LEGACY_CREDIT_TOKEN,
		self::SUB_MIGRATED_FROM,
	];

	/**
	 * 0 元首期綁卡授權金額（0 = 不是綁卡單）
	 *
	 * @param \WC_Order $order 訂單
	 * @return int
	 */
	public static function get_bind_amount( \WC_Order $order ): int {
		$value = $order->get_meta( self::BIND_AMOUNT );
		return \is_numeric( $value ) ? (int) $value : 0;
	}
}
