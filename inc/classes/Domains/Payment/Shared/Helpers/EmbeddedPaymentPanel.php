<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Shared\Helpers;

use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Services\PayuniUniEmbedGateway;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Services\EmbeddedGateway;
use J7\PowerCheckout\Domains\Settings\Services\SettingTabService;
use J7\PowerCheckout\Plugin;

/**
 * 站內付（綠界 / PAYUNi / PayNow / SHOPLINE）訂單完成頁付款區的共用文字
 *
 * 放進各家 localize 物件的 `panel`，由 js/src/external/EmbeddedPayment 顯示。
 * 應付金額屬於訂單資料，另由 {@see self::localize_amount()} 輸出：訪客還沒登入或驗證 Email 時不會出現在頁面上。
 */
final class EmbeddedPaymentPanel {

	/** @var string 應付金額的 localize 物件名稱 */
	private const AMOUNT_DATA_NAME = 'power_checkout_embedded_payment_amount';

	/** @return void */
	public static function register_hooks(): void {
		\add_action( 'woocommerce_before_thankyou', [ __CLASS__, 'localize_amount' ] );
		\add_action( 'woocommerce_thankyou', [ __CLASS__, 'localize_amount' ] ); // 佈景的舊版範本可能沒有 before_thankyou
	}

	/**
	 * 輸出付款區的應付金額
	 *
	 * 是否可以看訂單由 WooCommerce 判斷：傳統與區塊的訂單完成頁都只在允許查看時才觸發這兩個 hook，
	 * 需要登入或驗證 Email 時不會執行到這裡。前端 bundle 在 footer 輸出，此時仍來得及附加資料。
	 *
	 * @param mixed $order_id 訂單 ID
	 * @return void
	 */
	public static function localize_amount( mixed $order_id ): void {
		try {
			$order  = \wc_get_order( $order_id );
			$handle = SettingTabService::$handle;
			if ( ! $order instanceof \WC_Order
				|| ! \in_array( $order->get_payment_method(), [ EcpgGateway::ID, PayuniUniEmbedGateway::ID, PaynowGateway::ID, EmbeddedGateway::ID ], true )
				|| ! $order->needs_payment()
				|| ! \wp_script_is( $handle, 'enqueued' )
				|| \str_contains( (string) \wp_scripts()->get_data( $handle, 'data' ), self::AMOUNT_DATA_NAME ) ) {
				return;
			}

			$amount = \html_entity_decode(
				\wp_strip_all_tags( \wc_price( (float) $order->get_total(), [ 'currency' => $order->get_currency() ] ) ),
				ENT_QUOTES,
				'UTF-8'
			);
			\wp_localize_script(
				$handle,
				self::AMOUNT_DATA_NAME,
				/* translators: %s: 訂單金額，例：NT$1,000 */
				[ 'text' => \sprintf( \__( '應付金額：%s', 'power_checkout' ), $amount ) ]
			);
		} catch ( \Throwable $e ) {
			Plugin::logger( "EmbeddedPaymentPanel::localize_amount 失敗：{$e->getMessage()}", 'error' );
		}
	}

	/**
	 * 付款區文字（皆為純文字，前端以 textContent 輸出）
	 *
	 * @param string $hint 標題下方的未付款提示；空字串使用信用卡的預設提示
	 * @return array<string, string>
	 */
	public static function get_texts( string $hint = '' ): array {
		return [
			'title'         => \__( '請完成付款', 'power_checkout' ),
			'hint'          => '' !== $hint ? $hint : \__( '訂單已建立，填寫信用卡資料後才算完成付款。', 'power_checkout' ),
			'submit'        => \__( '確認付款', 'power_checkout' ),
			'processing'    => \__( '處理中…', 'power_checkout' ),
			'sent_title'    => \__( '付款已送出', 'power_checkout' ),
			'sent'          => \__( '付款已送出，正在確認結果，請勿重複付款。請稍候幾分鐘後重新整理本頁查看付款結果。', 'power_checkout' ),
			'waiting_title' => \__( '付款確認中', 'power_checkout' ),
			'waiting'       => \__( '付款確認中，請稍候幾分鐘後重新整理本頁查看付款結果，請勿重複付款。', 'power_checkout' ),
			'unconfirmed'   => \__( '沒有收到付款結果，請重新載入本頁查看訂單狀態，請勿重複付款。', 'power_checkout' ), // 瀏覽器或商店沒有收到明確回應
			// 剛付完款、結果通知還沒到時重新整理也可能載入失敗（PAYUNi 的 token 只能用一次），文字不可引導顧客重複付款
			'load_failed'   => \__( '付款畫面載入失敗，還沒收到這筆訂單的付款。若剛才已送出付款，請稍候幾分鐘再重新載入，請勿重複付款。', 'power_checkout' ),
			'reload'        => \__( '重新載入', 'power_checkout' ),
		];
	}
}
