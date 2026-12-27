<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

/**
 * 站內付（綠界 / PAYUNi / PayNow / SHOPLINE）訂單完成頁付款區的共用文字
 *
 * 放進各家 localize 物件的 `panel`，由 js/src/external/EmbeddedPayment 顯示。
 */
final class EmbeddedPaymentPanel {

	/**
	 * 付款區文字（皆為純文字，前端以 textContent 輸出）
	 *
	 * @param \WC_Order $order 待付款訂單
	 * @param string    $hint  標題下方的未付款提示；空字串使用信用卡的預設提示
	 * @return array<string, string>
	 */
	public static function get_texts( \WC_Order $order, string $hint = '' ): array {
		$amount = \html_entity_decode(
			\wp_strip_all_tags( \wc_price( (float) $order->get_total(), [ 'currency' => $order->get_currency() ] ) ),
			ENT_QUOTES,
			'UTF-8'
		);

		return [
			'title'         => \__( '請完成付款', 'power_checkout' ),
			'hint'          => '' !== $hint ? $hint : \__( '訂單已建立，填寫信用卡資料後才算完成付款。', 'power_checkout' ),
			/* translators: %s: 訂單金額，例：NT$1,000 */
			'amount'        => \sprintf( \__( '應付金額：%s', 'power_checkout' ), $amount ),
			'submit'        => \__( '確認付款', 'power_checkout' ),
			'processing'    => \__( '處理中…', 'power_checkout' ),
			'sent_title'    => \__( '付款已送出', 'power_checkout' ),
			'sent'          => \__( '付款已送出，正在確認結果，請勿重複付款。請稍候幾分鐘後重新整理本頁查看付款結果。', 'power_checkout' ),
			'waiting_title' => \__( '付款確認中', 'power_checkout' ),
			'waiting'       => \__( '付款確認中，請稍候幾分鐘後重新整理本頁查看付款結果，請勿重複付款。', 'power_checkout' ),
			// 剛付完款、結果通知還沒到時重新整理也可能載入失敗（PAYUNi 的 token 只能用一次），文字不可引導顧客重複付款
			'load_failed'   => \__( '付款畫面載入失敗，還沒收到這筆訂單的付款。若剛才已送出付款，請稍候幾分鐘再重新載入，請勿重複付款。', 'power_checkout' ),
			'reload'        => \__( '重新載入', 'power_checkout' ),
		];
	}
}
