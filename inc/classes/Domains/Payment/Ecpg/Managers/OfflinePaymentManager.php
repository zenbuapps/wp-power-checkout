<?php
/**
 * 綠界站內付 2.0（ECPG）ATM 虛擬帳號 / 超商代碼 / 超商條碼
 *
 * 付款方式由綠界 JS SDK 的付款畫面讓顧客選擇（GetTokenbyTrade 的 ChoosePaymentList 列出可選項目），
 * SDK 給的 PayToken 送到 CreatePayment 後，回應直接帶轉帳帳號 / 繳費代碼 / 條碼。
 *
 * 取號成功 ≠ 付款成功：兩者 RtnCode 都是 1，取號時訂單維持待付款，顧客繳費後綠界才以 ReturnURL 通知付款。
 *
 * @see https://developers.ecpay.com.tw/9053.md（建立交易，PayToken 由特店 Web 取得）
 * @see https://developers.ecpay.com.tw/9058.md（付款結果通知，TradeStatus 0 未付款 / 1 已付款）
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Ecpg\Managers;

use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Enums\EcpayPaymentMethod;
use J7\PowerCheckout\Domains\Payment\EcpayAIO\Shared\Helpers\EcpayMetaKeys;
use J7\PowerCheckout\Domains\Payment\Ecpg\DTOs\EcpgSettingsDTO;
use J7\PowerCheckout\Domains\Payment\Ecpg\Services\EcpgGateway;
use J7\PowerCheckout\Domains\Payment\Ecpg\Shared\Helpers\EcpgMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Emails\PaymentInfoEmail;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderStatus;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentInfoView;
use J7\PowerCheckout\Plugin;

/** 綠界站內付 2.0 取號型付款 */
final class OfflinePaymentManager {

	/** @var array<int> 取號成功的 RtnCode（ATM 2、超商 10100073；與 AIO 相同） */
	private const CODE_ISSUED_RTN_CODES = [ 2, 10100073 ];

	/** @var int 期限過後多久才讓 WooCommerce 自動取消（超商條碼繳費後兩天綠界才通知，須多留時間） */
	private const CANCEL_GRACE = 3 * 86400;

	/** Register hooks（無條件註冊，gateway 停用後已取號的訂單仍適用） @return void */
	public static function register_hooks(): void {
		\add_filter( 'woocommerce_cancel_unpaid_order', [ __CLASS__, 'keep_order_before_deadline' ], 10, 2 );
		\add_filter( 'woocommerce_email_classes', [ __CLASS__, 'add_email_class' ] );
	}

	/**
	 * 這張訂單的付款畫面要列出哪些付款方式
	 *
	 * 客製程式事先指定了取號型付款方式（EcpgMetaKeys::update_payment）→ 只列那一種；
	 * 其他情況為信用卡加上店家在設定頁開啟的 ATM / 超商。
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<int, EcpayPaymentMethod>
	 */
	public static function get_payments( \WC_Order $order ): array {
		$meta    = new EcpgMetaKeys( $order );
		$payment = $meta->get_payment();
		if ( $payment->is_get_code_payment() && ! $meta->is_chosen_by_customer() ) {
			return [ $payment ];
		}

		return [ EcpayPaymentMethod::CREDIT, ...EcpgSettingsDTO::instance()->get_offline_payments() ];
	}

	/**
	 * 綠界回應 / 通知裡的取號付款方式
	 *
	 * 沒用到的付款方式欄位是 null 或空字串，須看實際有沒有號碼。
	 *
	 * @param array<string, mixed> $data 解密後的 Data
	 * @return EcpayPaymentMethod|null 沒有任何號碼回 null
	 */
	public static function get_issued_payment( array $data ): ?EcpayPaymentMethod {
		return match ( true ) {
			self::has_value( $data, 'ATMInfo', 'vAccount' )     => EcpayPaymentMethod::ATM,
			self::has_value( $data, 'CVSInfo', 'PaymentNo' )    => EcpayPaymentMethod::CVS,
			self::has_value( $data, 'BarcodeInfo', 'Barcode1' ) => EcpayPaymentMethod::BARCODE,
			default                                             => null,
		};
	}

	/**
	 * 通知是「取號成功」而不是「付款成功」
	 *
	 * @param array<string, mixed> $data 解密後的 Data
	 * @return bool
	 */
	public static function is_code_issued_notice( array $data ): bool {
		$rtn_code = (int) ( $data['RtnCode'] ?? 0 );
		if ( \in_array( $rtn_code, self::CODE_ISSUED_RTN_CODES, true ) ) {
			return true;
		}

		$order_info = \is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$type       = \strtok( (string) ( $order_info['PaymentType'] ?? '' ), '_' );

		return 1 === $rtn_code
		&& '0' === (string) ( $order_info['TradeStatus'] ?? '' )
		&& true === EcpayPaymentMethod::tryFrom( (string) $type )?->is_get_code_payment();
	}

	/**
	 * CreatePayment 成功後記錄顧客選的付款方式；取得號碼時存下繳費資訊並寄信
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $data  CreatePayment 解密後的 Data
	 * @return bool 是否為取號
	 */
	public static function handle_created( \WC_Order $order, array $data ): bool {
		$payment = self::get_issued_payment( $data );
		if ( null !== $payment ) {
			self::store_code( $order, $payment, $data );
			self::send_email( $order );
			return true;
		}

		// 先前取過號、這次改刷卡：目前付款方式改回信用卡，舊號碼不再顯示也不再提醒
		$meta = new EcpgMetaKeys( $order );
		if ( $meta->get_payment()->is_get_code_payment() ) {
			$meta->update_payment( EcpayPaymentMethod::CREDIT, true );
		}
		return false;
	}

	/**
	 * 綠界以通知送來取號結果：不是付款，也不是付款失敗
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $data  解密後的 Data
	 * @return void
	 */
	public static function handle_code_issued_notice( \WC_Order $order, array $data ): void {
		$order_info = \is_array( $data['OrderInfo'] ?? null ) ? $data['OrderInfo'] : [];
		$payment    = self::get_issued_payment( $data );
		$meta       = new EcpayMetaKeys( $order );

		// 已從 CreatePayment 回應存過，或是舊編號晚到的通知：不覆蓋目前的繳費資訊
		$saved       = $meta->get_payment_info();
		$saved_info  = \is_array( $saved['OrderInfo'] ?? null ) ? $saved['OrderInfo'] : [];
		$trade_no    = (string) ( $order_info['MerchantTradeNo'] ?? '' );
		$is_recorded = $trade_no === (string) ( $saved_info['MerchantTradeNo'] ?? '' );
		if ( null === $payment || $is_recorded || $trade_no !== $meta->get_trade_no() ) {
			$order->add_order_note( \sprintf( '綠界站內付取號通知（尚未付款），MerchantTradeNo：%s', $trade_no ) );
			return;
		}

		self::store_code( $order, $payment, $data );
	}

	/**
	 * [Filter] 繳費期限（含寬限）內，不讓 WooCommerce「保留庫存」時間到就取消訂單
	 *
	 * @param mixed $should_cancel WooCommerce 判定是否取消
	 * @param mixed $order         訂單
	 * @return mixed
	 */
	public static function keep_order_before_deadline( $should_cancel, $order ) {
		if ( ! $should_cancel || ! $order instanceof \WC_Order || EcpgGateway::ID !== $order->get_payment_method() ) {
			return $should_cancel;
		}

		$expire_at = PaymentInfoResolver::from_order( $order )?->get_expire_timestamp();
		return null !== $expire_at && \time() <= $expire_at + self::CANCEL_GRACE ? false : $should_cancel;
	}

	/**
	 * 註冊「繳費資訊」信到 WooCommerce → 設定 → 電子郵件
	 *
	 * @param array<string, \WC_Email> $emails 信件
	 * @return array<string, \WC_Email>
	 */
	public static function add_email_class( array $emails ): array {
		$emails[ PaymentInfoEmail::KEY ] = new PaymentInfoEmail();
		return $emails;
	}

	/**
	 * 存下繳費資訊，訂單維持待付款
	 *
	 * @param \WC_Order            $order   訂單
	 * @param EcpayPaymentMethod   $payment 付款方式
	 * @param array<string, mixed> $data    解密後的 Data
	 * @return void
	 */
	private static function store_code( \WC_Order $order, EcpayPaymentMethod $payment, array $data ): void {
		$meta = new EcpgMetaKeys( $order );
		$meta->update_payment( $payment, $meta->is_chosen_by_customer() || ! $meta->get_payment()->is_get_code_payment() );

		// PayToken 只能用一次：清掉 Token，完成頁改列繳費資訊
		EcpgGateway::delete_ecpg_token( $order );

		$keys = [ 'RtnCode', 'RtnMsg', 'OrderInfo', self::info_key( $payment ) ];
		( new EcpayMetaKeys( $order ) )->update_payment_info( \array_intersect_key( $data, \array_flip( $keys ) ) );

		$order->add_order_note(
			PaymentInfoView::get_admin_html(
				$order,
				/* translators: %s: 付款方式 */
				\sprintf( \__( '綠界站內付 %s 取號成功（待繳費）', 'power_checkout' ), $payment->label() )
			)
		);

		if ( $order->has_status( OrderStatus::FAILED->value ) ) {
			$order->update_status( OrderStatus::PENDING->value );
		}
	}

	/**
	 * 寄出繳費資訊（never-throw：寄信失敗不可讓顧客看不到號碼）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	private static function send_email( \WC_Order $order ): void {
		try {
			$email = \WC()->mailer()->get_emails()[ PaymentInfoEmail::KEY ] ?? null;
			if ( ! $email instanceof PaymentInfoEmail || ! $email->is_enabled() || '' === $order->get_billing_email() ) {
				return;
			}

			$order->add_order_note(
				$email->trigger( $order->get_id(), $order )
					? \__( '已寄出繳費資訊給顧客', 'power_checkout' )
					: \__( '繳費資訊信件寄送失敗，請確認網站的寄信設定', 'power_checkout' )
			);
		} catch ( \Throwable $e ) {
			Plugin::logger( "綠界站內付繳費資訊寄信失敗：{$e->getMessage()}", 'error', [ 'order_id' => $order->get_id() ] );
		}
	}

	/**
	 * 付款方式對應的號碼欄位
	 *
	 * @param EcpayPaymentMethod $payment 付款方式
	 * @return string
	 */
	private static function info_key( EcpayPaymentMethod $payment ): string {
		return match ( $payment ) {
			EcpayPaymentMethod::ATM => 'ATMInfo',
			EcpayPaymentMethod::CVS => 'CVSInfo',
			default                 => 'BarcodeInfo',
		};
	}

	/**
	 * 巢狀欄位是否有值
	 *
	 * @param array<string, mixed> $data  解密後的 Data
	 * @param string               $group 物件名稱
	 * @param string               $key   欄位名稱
	 * @return bool
	 */
	private static function has_value( array $data, string $group, string $key ): bool {
		$info  = $data[ $group ] ?? null;
		$value = \is_array( $info ) ? ( $info[ $key ] ?? '' ) : '';
		return \is_scalar( $value ) && '' !== (string) $value;
	}
}
