<?php
/**
 * woomp LINE Pay gateway 替身（全域類別名與 gateway id 和 woomp 相同）
 *
 * 真實 woomp 的共存另以本機兩外掛同時啟用驗證；這裡只模擬 WC 看得到的介面。
 */

declare( strict_types=1 );

if ( ! \class_exists( 'WC_Gateway_LINEPay', false ) ) {
	// phpcs:ignore
	class WC_Gateway_LINEPay extends \WC_Payment_Gateway {

		/** @var array<int, array{0: int, 1: float|null, 2: string}> 退款呼叫紀錄 */
		public static array $refund_calls = [];

		/** @var bool|\WP_Error 退款回傳值 */
		public static bool|\WP_Error $refund_result = true;

		/** Constructor */
		public function __construct() {
			$this->id       = 'linepay';
			$this->supports = [ 'products', 'refunds' ];
			$this->init_settings();
			$this->title = (string) $this->get_option( 'title', 'woomp LINE Pay' );
		}

		/**
		 * @param int        $order_id 訂單 ID
		 * @param float|null $amount   金額
		 * @param string     $reason   原因
		 * @return bool|\WP_Error
		 */
		public function process_refund( $order_id, $amount = null, $reason = '' ) {
			self::$refund_calls[] = [ $order_id, $amount, $reason ];
			return self::$refund_result;
		}
	}
}
