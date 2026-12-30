<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\TcatPay\Services;

use Automattic\WooCommerce\Blocks\Payments\PaymentMethodRegistry;
use J7\PowerCheckout\Domains\Payment\Shared\Abstracts\AbstractPaymentGateway;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\PaymentCapabilitiesDTO;
use J7\PowerCheckout\Domains\Payment\Shared\DTOs\ProviderMetaDTO;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\OrderCreationStrategy;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\PaymentMode;
use J7\PowerCheckout\Domains\Payment\Shared\Enums\WebhookOutcome;
use J7\PowerCheckout\Domains\Payment\Shared\Interfaces\IGateway;
use J7\PowerCheckout\Domains\Payment\Shared\Utils\GatewayUtils;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\PaymentInfoResolver;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PaymentInfoView;
use J7\PowerCheckout\Domains\Payment\Shared\Helpers\HandledPayments;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentActions;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Domains\Payment\TcatPay\DTOs\CocsOrderAppendParams;
use J7\PowerCheckout\Domains\Payment\TcatPay\DTOs\CvsOrderAppendParams;
use J7\PowerCheckout\Domains\Payment\TcatPay\DTOs\TcatPaySettingsDTO;
use J7\PowerCheckout\Domains\Payment\TcatPay\Http\TcatPayApiClient;
use J7\PowerCheckout\Domains\Payment\TcatPay\Http\TcatPayCallback;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\ReturnedPaymentManager;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\StatusManager;
use J7\PowerCheckout\Domains\Payment\TcatPay\Managers\TcatPayReconcileJob;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Enums\TcatPayApnStatus;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Enums\TcatPayMethod;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Exceptions\TcatPayApiException;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Exceptions\TcatPayRetryLaterException;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayAdminView;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayAmountLimits;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayBlocksIntegration;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayChecksum;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayMetaKeys;
use J7\PowerCheckout\Domains\Payment\TcatPay\Shared\Helpers\TcatPayTradeNo;
use J7\PowerCheckout\Plugin;
use J7\PowerCheckout\Shared\Errors\ErrorCode;
use J7\PowerCheckout\Shared\Errors\NormalizedError;

/**
 * 黑貓PAY（統一客樂得 Kolet）付款閘道 `tcat_pay`
 *
 * 子方式（結帳欄位 pc_tcat_pay_method）：
 *  - credit：CocsOrderAppend → 平台回刷卡短網址 → 直接 redirect（api-redirect）
 *  - cvs_ibon / atm：CvsOrderAppend → 取號寫 payment_info → order-received 顯示代碼，訂單保持 pending
 *
 * 付款結果三條路，全部以「平台查詢」為唯一事實來源（R1）：
 *  1. APN（背景，POST JSON）：checksum 無金鑰可偽造 → 只當觸發，驗 checksum 後 CocsOrderQuery / CvsOrderQuery 確認；
 *     10 秒節流；平台查詢失敗 / 節流中 / 已收款觸發但平台尚未確認 → 回 503 RETRY 讓平台 15 分鐘後重送（R2）
 *  2. COCS 導轉回報（前景，GET + chk）：驗 chk（hash_base）+ 編號屬於本訂單 → 平台查詢確認
 *  3. 後台「查詢補單」order action
 *  4. Action Scheduler 自動補單 `pc_tcat_pay_reconcile`（建單成功即排程，見 TcatPayReconcileJob）
 *
 * 不做續期收款（ASM-5）。退款依平台 process_code 分流：已請款 CocsOrderRefund（可部分）、
 * 未請款 CocsOrderCancel（僅全額）；CVS / ATM 無退款 API。
 *
 * @see .claude/skills/tcat-pay/SKILL.md
 * @see zenbu payments/kolet/kolet.service.ts
 */
final class TcatPayGateway extends AbstractPaymentGateway implements IGateway {

	/** @var string 付款方式 ID */
	public const ID = 'tcat_pay';

	/** @var int process_code：繳款人已在刷卡頁確認，授權結果未定 */
	private const CODE_CONFIRMED = 14;

	/** @var int 平台時間與本站時間最多可以差多久（秒） */
	private const CLOCK_SKEW = 300;

	/** @var string 結帳子方式欄位名（classic POST key / block paymentMethodData key） */
	public const FIELD_NAME = 'pc_tcat_pay_method';

	/** @var string 後台訂單操作：查詢補單 */
	public const ACTION_QUERY = 'pc_tcat_pay_query_trade';

	/** @var string APN 節流 transient 前綴 */
	public const APN_THROTTLE_PREFIX = 'pc_tcat_pay_apn_';

	/** @var int APN payment_code：代收代繳（ibon / ATM）；刷卡為 1 */
	private const PAYMENT_CODE_CVS = 2;

	/** @var int APN 平台查詢節流秒數 */
	private const APN_THROTTLE_SECONDS = 10;

	/** @var string 付款方式 ID */
	public $id = self::ID;

	/** @var string 後台顯示標題 */
	public $method_title = '黑貓PAY（統一客樂得）';

	/** @var string 後台顯示描述 */
	public $method_description = '黑貓PAY 線上刷卡（導向刷卡頁）、ibon 超商代碼與 ATM 虛擬帳號繳費';

	/** @var bool 結帳有子方式欄位 */
	public $has_fields = true;

	// region 設定 / 可用性

	/**
	 * @param bool $with_default 是否含預設值（本 DTO 一律合併預設）
	 * @return array<string, mixed> 取得設定
	 */
	public static function get_settings( bool $with_default = true ): array {
		return [
			...TcatPaySettingsDTO::instance()->to_array(),
			'icon' => Plugin::$url . '/inc/assets/images/icons/tcat.png',
		];
	}

	/**
	 * 是否可用：父類（啟用 + 最小 / 最大金額）+ TWD + 憑證齊全 + 至少一種子方式在金額內
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( ! parent::is_available() ) {
			return false;
		}
		if ( \is_admin() ) {
			return true;
		}
		return $this->is_available_for_total( (float) $this->get_order_total() );
	}

	/**
	 * 指定金額下是否可用（不含 WC 啟用狀態）
	 *
	 * @param float $total 金額
	 * @return bool
	 */
	public function is_available_for_total( float $total ): bool {
		$settings = TcatPaySettingsDTO::instance();
		return 'TWD' === \get_woocommerce_currency()
		&& $settings->has_credentials()
		&& [] !== TcatPayAmountLimits::available_methods( $settings, $total );
	}

	/**
	 * @return array<int|string, mixed> 啟用的子方式
	 */
	public function get_supported_payment_methods(): array {
		return TcatPaySettingsDTO::instance()->enabled_methods;
	}

	// endregion

	// region 結帳子方式欄位

	/** Classic checkout 付款欄位：描述 + 子方式 radio @return void */
	public function payment_fields(): void {
		parent::payment_fields();
		echo self::render_method_field( TcatPaySettingsDTO::instance(), (float) $this->get_order_total() ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內部已逐項 escape
	}

	/**
	 * 子方式 radio HTML（只列啟用且金額內的子方式）
	 *
	 * @param TcatPaySettingsDTO $settings 設定
	 * @param float              $total    金額
	 * @return string
	 */
	public static function render_method_field( TcatPaySettingsDTO $settings, float $total ): string {
		$methods = TcatPayAmountLimits::available_methods( $settings, $total );
		if ( [] === $methods ) {
			return '';
		}

		$field   = \esc_attr( self::FIELD_NAME );
		$options = '';
		foreach ( $methods as $index => $method ) {
			$value    = \esc_attr( $method->value );
			$label    = \esc_html( $method->label() );
			$checked  = 0 === $index ? ' checked="checked"' : '';
			$options .= <<<HTML
			<li><label><input type="radio" class="input-radio" name="{$field}" value="{$value}"{$checked} /> {$label}</label></li>
			HTML;
		}

		return <<<HTML
		<ul class="pc-tcat-pay-methods" style="list-style:none;margin:8px 0 0;padding:0;">{$options}</ul>
		HTML;
	}

	/**
	 * Block checkout 子方式資料
	 *
	 * @return array{field: string, options: array<int, array{value: string, label: string, max_amount: int}>}
	 */
	public static function get_block_method_data(): array {
		$settings = TcatPaySettingsDTO::instance();
		$options  = [];
		foreach ( TcatPayMethod::cases() as $method ) {
			if ( \in_array( $method->value, $settings->enabled_methods, true ) ) {
				$options[] = [
					'value'      => $method->value,
					'label'      => $method->label(),
					'max_amount' => TcatPayAmountLimits::max_for( $method, $settings ),
				];
			}
		}
		return [
			'field'   => self::FIELD_NAME,
			'options' => $options,
		];
	}

	/**
	 * 結帳欄位驗證（classic / Store API / order-pay 皆在 process_payment 前呼叫）
	 *
	 * @return bool
	 */
	public function validate_fields(): bool {
		try {
			self::resolve_posted_method( TcatPaySettingsDTO::instance() );
			return true;
		} catch ( \Throwable $e ) {
			\wc_add_notice( \__( '所選的黑貓PAY 付款方式無法使用，請重新選擇', 'power_checkout' ), 'error' );
			return false;
		}
	}

	/**
	 * 讀取並驗證送出的子方式（未送出 → 第一個啟用的子方式）
	 *
	 * @param TcatPaySettingsDTO $settings 設定
	 * @return TcatPayMethod
	 * @throws \InvalidArgumentException 不合法或未啟用
	 */
	private static function resolve_posted_method( TcatPaySettingsDTO $settings ): TcatPayMethod {
		// nonce 已由 WC checkout / Store API / order-pay 驗證；只讀單一欄位並以白名單比對
		$raw = $_POST[ self::FIELD_NAME ] ?? null; // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash
		if ( null === $raw || '' === $raw ) {
			$first = $settings->enabled_methods[0] ?? '';
			return TcatPayMethod::from( $first );
		}
		if ( ! \is_string( $raw ) ) {
			throw new \InvalidArgumentException( '黑貓PAY 子方式格式錯誤' );
		}

		$method = TcatPayMethod::tryFrom( \sanitize_text_field( \wp_unslash( $raw ) ) );
		if ( null === $method || ! \in_array( $method->value, $settings->enabled_methods, true ) ) {
			throw new \InvalidArgumentException( '黑貓PAY 子方式未啟用' );
		}
		return $method;
	}

	// endregion

	// region 付款

	/**
	 * Before process payment：建立平台訂單：credit 回刷卡短網址；cvs_ibon / atm 取號後回 order-received
	 *
	 * @param \WC_Order $order 訂單
	 * @return string redirect URL
	 * @throws \InvalidArgumentException 子方式不合法 / 超過上限（由 process_payment 統一處理）
	 * @throws TcatPayApiException 平台失敗（由 process_payment 統一處理）
	 */
	protected function before_process_payment( \WC_Order $order ): string {
		$settings = TcatPaySettingsDTO::instance();
		$method   = self::resolve_posted_method( $settings );
		$amount   = (int) \round( (float) $order->get_total() );

		if ( ! TcatPayAmountLimits::is_within( $method, $amount, $settings ) ) {
			throw new \InvalidArgumentException(
				\sprintf(
					/* translators: 1: 子方式 2: 上限 */
					\__( '%1$s 單筆上限為 %2$d 元', 'power_checkout' ),
					$method->label(),
					TcatPayAmountLimits::max_for( $method, $settings )
				)
			);
		}

		$trade_no = TcatPayTradeNo::generate( $order->get_id() );
		$meta     = new TcatPayMetaKeys( $order );
		$meta->update_method( $method->value );
		$meta->start_attempt( $trade_no, $amount );

		$client = new TcatPayApiClient( $settings );

		if ( TcatPayMethod::CREDIT === $method ) {
			$params = CocsOrderAppendParams::from_order( $order, $settings, $trade_no, $amount, $this->get_return_url( $order ), TcatPayCallback::get_apn_url() );
			$res    = $client->collect( TcatPayApiClient::CMD_COCS_ORDER_APPEND, $params->to_array() );
			$url    = \is_string( $res['url'] ?? null ) ? \trim( $res['url'] ) : '';
			if ( '' === $url ) {
				throw new TcatPayApiException( '黑貓PAY 未回傳刷卡網址' );
			}
			$meta->update_payment_url( $url );
			$order->add_order_note( "黑貓PAY 已建立刷卡訂單，交易編號 {$trade_no}" );
			TcatPayReconcileJob::schedule( $order );
			return $url;
		}

		$params = CvsOrderAppendParams::from_order( $order, $settings, $method, $trade_no, $amount, TcatPayCallback::get_apn_url() );
		$res    = $client->collect( TcatPayApiClient::CMD_CVS_ORDER_APPEND, $params->to_array() );
		$meta->add_code( $trade_no, $method->value, self::extract_payment_info( $res ) );
		$order->add_order_note( "黑貓PAY 已取得{$method->label()}繳費資訊，交易編號 {$trade_no}" );
		TcatPayReconcileJob::schedule( $order );

		return $this->get_return_url( $order );
	}

	/**
	 * 取號回應 → 要保存 / 顯示的欄位
	 *
	 * @param array<string, mixed> $res CvsOrderAppend 回應
	 * @return array<string, mixed>
	 */
	private static function extract_payment_info( array $res ): array {
		$keys = [ 'cust_order_no', 'order_amount', 'bill_amount', 'cs_fee', 'expire_date', 'ibon_code', 'ibon_shopid', 'virtual_account', 'bank_id', 'st_barcode1', 'st_barcode2', 'st_barcode3', 'short_url' ];
		$info = [];
		foreach ( $keys as $key ) {
			if ( isset( $res[ $key ] ) && \is_scalar( $res[ $key ] ) && '' !== (string) $res[ $key ] ) {
				$info[ $key ] = $res[ $key ];
			}
		}
		return $info;
	}

	/**
	 * Order-received 頁（WC 已驗 order key + needs_payment）：處理 COCS 導轉回報
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	protected function before_order_received( \WC_Order $order ): void {
		$this->handle_return( $order, self::get_return_query() );
	}

	/**
	 * 顧客另開分頁改選別家，舊分頁才刷完卡導回：訂單的付款方式已不是黑貓PAY，before_order_received() 不會執行
	 *
	 * @return void
	 */
	public static function handle_return_after_switch(): void {
		global $wp;
		$query    = self::get_return_query();
		$order_id = $wp->query_vars['order-received'] ?? null;
		if ( ! isset( $query['chk'], $query['ret'], $query['cust_order_no'], $query['key'] ) || ! \is_numeric( $order_id ) ) {
			return;
		}
		$order = \wc_get_order( (int) $order_id );
		if ( $order instanceof \WC_Order && self::ID !== $order->get_payment_method() && $order->needs_payment() && \hash_equals( $order->get_order_key(), $query['key'] ) ) {
			( new self() )->handle_return( $order, $query );
		}
	}

	/** @return array<string, string> 導回網址的參數 */
	private static function get_return_query(): array {
		$query = [];
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- 第三方導轉回報，以 chk 驗章 + 平台查詢確認
		foreach ( $_GET as $key => $value ) {
			if ( \is_string( $key ) && \is_string( $value ) ) {
				$query[ $key ] = \sanitize_text_field( \wp_unslash( $value ) );
			}
		}
		return $query;
	}

	/**
	 * 顧客付款期間訂單被逾時自動取消：回到訂單完成頁時仍要確認付款結果
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	protected function before_cancelled_order_received( \WC_Order $order ): void {
		$this->before_order_received( $order ); // 這裡只查詢，不會再發起付款
	}

	/**
	 * COCS 導轉回報：驗 chk → 編號屬於本訂單 → 平台查詢確認 → StatusManager（never-throw）
	 *
	 * 顧客已刷卡成功，但平台查詢逾時或還查不到付款時，由 ReturnedPaymentManager 擋下重複付款並交給背景查詢。
	 *
	 * @param \WC_Order            $order 訂單
	 * @param array<string, mixed> $query 導轉 query
	 * @return void
	 */
	public function handle_return( \WC_Order $order, array $query ): void {
		if ( ! isset( $query['chk'], $query['ret'], $query['cust_order_no'] ) ) {
			return;
		}

		try {
			$trade_no = \is_scalar( $query['cust_order_no'] ) ? (string) $query['cust_order_no'] : '';
			if ( ! ( new TcatPayMetaKeys( $order ) )->owns_trade_no( $trade_no ) ) {
				Plugin::logger( '黑貓PAY 導轉回報：交易編號不屬於此訂單，略過', 'warning', [ 'order_id' => $order->get_id() ] );
				return;
			}
			if ( ! TcatPayChecksum::verify_return( TcatPaySettingsDTO::instance()->hash_base, $query ) ) {
				Plugin::logger( '黑貓PAY 導轉回報 chk 驗章失敗，略過', 'warning', [ 'order_id' => $order->get_id() ] );
				return;
			}

			if ( 'OK' !== $query['ret'] ) {
				$order->add_order_note( "黑貓PAY 導轉回報：信用卡授權失敗（交易編號 {$trade_no}），顧客可重新付款" );
				return;
			}

			ReturnedPaymentManager::start( $order, $trade_no );
			// 只有刷卡會導轉回來
			$this->settle_from_platform( $order, $trade_no, "{$trade_no}:RETURN", null, \__( '導轉回報', 'power_checkout' ), false );
		} catch ( \Throwable $e ) {
			Plugin::logger(
				'黑貓PAY 導轉回報處理失敗',
				'error',
				[
					'order_id' => $order->get_id(),
					'error'    => $e->getMessage(),
				]
				);
		}
	}

	/**
	 * 向平台查詢並在確認已收款時認列
	 *
	 * @param \WC_Order $order           訂單
	 * @param string    $trade_no        交易編號
	 * @param string    $processed_key   冪等鍵
	 * @param mixed     $notified_amount 通知金額
	 * @param string    $source          來源
	 * @param bool      $is_cvs          這筆是否 ibon / ATM
	 * @return bool 平台是否確認已收款
	 * @throws TcatPayApiException 平台查詢失敗
	 */
	private function settle_from_platform( \WC_Order $order, string $trade_no, string $processed_key, mixed $notified_amount, string $source, bool $is_cvs ): bool {
		$query = $this->query_by_trade_no( $trade_no, $is_cvs );

		if ( ! StatusManager::is_platform_paid( $query, $is_cvs ) ) {
			Plugin::logger(
				"黑貓PAY {$source}：平台查詢未確認已付款，不入帳",
				'warning',
				[
					'order_id'     => $order->get_id(),
					'trade_no'     => $trade_no,
					'process_code' => $query['process_code'] ?? null,
				]
			);
			ReturnedPaymentManager::close_if_failed( $order, $trade_no, $query );
			return false;
		}

		( new StatusManager( $order ) )->settle_paid( $query, $trade_no, $processed_key, $notified_amount, $source, $is_cvs );
		return true;
	}

	/**
	 * Thank-you 頁：CVS / ATM 顯示繳費資訊；刷卡未完成顯示重新付款連結
	 *
	 * @param int $order_id 訂單 ID
	 * @return void
	 */
	public static function render_thankyou( int $order_id ): void {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order || self::ID !== $order->get_payment_method() || $order->is_paid() || PendingPaymentActions::should_hide_payment_entry( $order ) ) {
			return;
		}

		$meta = new TcatPayMetaKeys( $order );
		if ( ! self::is_cvs_order( $order ) ) {
			$url   = \esc_url( $order->get_checkout_payment_url() );
			$title = \esc_html__( '尚未完成信用卡付款', 'power_checkout' );
			$link  = \esc_html__( '前往付款', 'power_checkout' );
			$html  = <<<HTML
			<section class="pc-tcat-pay-pending"><p>{$title}</p><p><a class="button" href="{$url}">{$link}</a></p></section>
			HTML;
			echo \wp_kses_post( $html );
			return;
		}

		$info   = $meta->get_payment_info();
		$labels = [
			'ibon_code'       => \__( 'ibon 繳費代碼', 'power_checkout' ),
			'virtual_account' => \__( 'ATM 虛擬帳號', 'power_checkout' ),
			'bank_id'         => \__( '銀行代碼', 'power_checkout' ),
			'bill_amount'     => \__( '繳費金額', 'power_checkout' ),
			'expire_date'     => \__( '繳費期限', 'power_checkout' ),
		];
		$rows   = '';
		foreach ( $labels as $key => $label ) {
			if ( isset( $info[ $key ] ) && \is_scalar( $info[ $key ] ) && '' !== (string) $info[ $key ] ) {
				$label_html = \esc_html( $label );
				$value_html = \esc_html( (string) $info[ $key ] );
				$rows      .= "<tr><th>{$label_html}</th><td><strong>{$value_html}</strong></td></tr>";
			}
		}
		if ( '' === $rows ) {
			return;
		}

		$title = \esc_html__( '黑貓PAY 繳費資訊', 'power_checkout' );
		$html  = <<<HTML
		<section class="pc-tcat-pay-payment-info"><h2>{$title}</h2><table class="shop_table">{$rows}</table></section>
		HTML;
		echo \wp_kses_post( $html );
	}

	/**
	 * [Admin] 訂單頁顯示繳費資訊 / 付款明細
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public function render_after_billing_address( \WC_Order $order ): void {
		if ( self::ID !== $order->get_payment_method() ) {
			return;
		}
		$meta = new TcatPayMetaKeys( $order );
		$info = $meta->get_payment_info();
		// 取號後改刷卡：先前的取號資訊仍留在訂單上，但已不是這次的付款方式，不顯示
		if ( $info && TcatPayMethod::CREDIT->value !== $meta->get_method() ) {
			$rows = TcatPayAdminView::get_info_rows( $info );
			echo PaymentInfoView::get_admin_html( $order, \__( '黑貓PAY 繳費資訊', 'power_checkout' ), $rows ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內容已逐欄 escape
			// 訂單上沒有帳號 / 代碼時，上面只有提示文字，其餘欄位另外列出
			echo null === PaymentInfoResolver::from_order( $order ) ? TcatPayAdminView::to_html( $rows ) : ''; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內容已逐欄 escape
		}
		if ( $meta->get_payment_detail() ) {
			echo TcatPayAdminView::get_detail_html( $meta->get_payment_detail(), \__( '黑貓PAY 付款明細', 'power_checkout' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 內容已逐欄 escape
		}
	}

	// endregion

	// region APN（統一 webhook 外框掛鉤）

	/**
	 * APN checksum 驗章（無金鑰，只證明欄位自洽；入帳另以平台查詢確認）
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return bool
	 */
	public function verify_callback( \WP_REST_Request $request ): bool {
		$payload = self::decode_payload( $request );
		return null !== $payload && TcatPayChecksum::verify_apn( $payload );
	}

	/**
	 * 以 order_no（cust_order_no，含歷史）找單
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WC_Order|null
	 */
	protected function resolve_callback_order( \WP_REST_Request $request ): ?\WC_Order {
		$payload  = self::decode_payload( $request ) ?? [];
		$trade_no = \is_scalar( $payload['order_no'] ?? null ) ? (string) $payload['order_no'] : '';
		return TcatPayMetaKeys::get_order_by_trade_no( $trade_no );
	}

	/**
	 * 外框冪等鍵停用（回空字串）
	 *
	 * 冪等改由 StatusManager 的 `_pc_tcat_pay_processed_status` 只在「確實處理」時寫入：
	 * 若用外框鍵，checksum 可偽造的 APN 先到（平台查詢未付）就會被記為已處理，真通知之後反被當成重送丟棄。
	 *
	 * @param \WP_REST_Request $request 請求
	 * @param \WC_Order        $order   訂單
	 * @return string
	 */
	protected function get_callback_idempotency_key( \WP_REST_Request $request, \WC_Order $order ): string {
		return '';
	}

	/**
	 * APN 業務處理
	 *
	 * @param \WP_REST_Request $request 請求
	 * @param \WC_Order        $order   訂單
	 * @return void
	 * @throws TcatPayRetryLaterException 節流中 / 已收款觸發但平台尚未確認，要求平台重送（平台查詢失敗的 TcatPayApiException 亦同樣向上拋）
	 */
	protected function process_callback( \WP_REST_Request $request, \WC_Order $order ): void {
		$payload  = self::decode_payload( $request ) ?? [];
		$trade_no = (string) $payload['order_no'];
		$status   = (string) $payload['status'];
		$key      = "{$trade_no}:{$status}";
		$meta     = new TcatPayMetaKeys( $order );
		// 取號後改刷卡時，舊代碼的通知要用取號的方式查詢；沒有紀錄的舊編號看通知的類別（只影響向平台查哪一種，入帳仍由平台確認）
		$is_cvs = $meta->is_code_trade( $trade_no, self::PAYMENT_CODE_CVS === (int) ( \is_numeric( $payload['payment_code'] ?? null ) ? $payload['payment_code'] : 0 ) );

		if ( $meta->is_processed( $key ) ) {
			return;
		}

		$enum = TcatPayApnStatus::tryFrom( $status );
		if ( null === $enum || ! $enum->is_paid_trigger( $is_cvs ) ) {
			( new StatusManager( $order ) )->record_status_note( $trade_no, $status, $is_cvs );
			return;
		}

		// 已用別家付款的訂單又收到黑貓PAY 款項：仍要向平台確認，才能提醒商家
		if ( $order->is_paid() && ! StatusManager::is_paid_by_other( $order, $trade_no ) ) {
			$meta->add_processed_status( $key );
			return;
		}

		$throttle = self::APN_THROTTLE_PREFIX . $order->get_id();
		if ( false !== \get_transient( $throttle ) ) {
			throw new TcatPayRetryLaterException( '黑貓PAY APN 平台查詢節流中' );
		}
		\set_transient( $throttle, 1, self::APN_THROTTLE_SECONDS );

		$detail   = \is_array( $payload['payment_detail'] ?? null ) ? $payload['payment_detail'] : [];
		$notified = $is_cvs ? ( $payload['pay_amount'] ?? null ) : ( $detail['pay_amount'] ?? null );
		if ( ! $this->settle_from_platform( $order, $trade_no, $key, $notified, \__( 'APN 主動通知', 'power_checkout' ), $is_cvs ) ) {
			// 已收款觸發但平台尚未確認：回 RETRY 讓平台約 15 分鐘後重送（同狀態只重送約 3 次，回 OK 就不會再來）。
			// 冪等鍵不寫（偽造 APN 只會換來一次 RETRY，無法預先污染）；之後仍有 TcatPayReconcileJob 主動補單。
			throw new TcatPayRetryLaterException( '黑貓PAY APN：平台尚未確認已收款，要求平台稍後重送' );
		}
	}

	/**
	 * Ack：純文字 OK（平台停止重送）；處理失敗（平台查詢逾時 / 節流）回 503 RETRY 讓平台重送（R2）
	 *
	 * @param \WP_REST_Request $request 請求
	 * @param WebhookOutcome   $outcome 結果
	 * @return \WP_REST_Response
	 */
	protected function callback_ack_response( \WP_REST_Request $request, WebhookOutcome $outcome ): \WP_REST_Response {
		$retry    = WebhookOutcome::HANDLER_ERROR === $outcome;
		$response = new \WP_REST_Response( $retry ? 'RETRY' : 'OK', $retry ? 503 : 200 );
		$response->header( 'Content-Type', 'text/plain; charset=utf-8' );
		return $response;
	}

	/**
	 * 解析 APN JSON body
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return array<string, mixed>|null
	 */
	private static function decode_payload( \WP_REST_Request $request ): ?array {
		$payload = \json_decode( (string) $request->get_body(), true );
		/** @var array<string, mixed>|null $result */
		$result = \is_array( $payload ) ? $payload : null;
		return $result;
	}

	// endregion

	// region 退款 / 請款 / 取消授權 / 查詢

	/**
	 * 退款前置檢查（admin 點退款時）
	 *
	 * @param int        $order_id 訂單 ID
	 * @param float|null $amount   金額
	 * @param string     $reason   原因
	 * @return bool|\WP_Error
	 */
	public function process_refund( $order_id, $amount = null, $reason = '' ): bool|\WP_Error {
		$order = \wc_get_order( $order_id );
		if ( ! $order instanceof \WC_Order ) {
			return false;
		}

		$amount = (float) $amount;
		if ( $amount <= 0 ) {
			return false;
		}
		if ( $amount > (float) $order->get_total() ) {
			return NormalizedError::from( ErrorCode::VALIDATION, \__( '退款金額不合法（超出可退餘額）', 'power_checkout' ), [ 'provider' => $this->id ] );
		}
		if ( self::is_cvs_order( $order ) ) {
			return NormalizedError::from(
				ErrorCode::UNSUPPORTED,
				\__( '黑貓PAY 超商代碼 / ATM 繳費沒有線上退款 API，請至黑貓PAY 後台或以匯款人工處理', 'power_checkout' ),
				[ 'provider' => $this->id ]
			);
		}
		return true;
	}

	/**
	 * 退款 API（woocommerce_order_refunded）：依平台 process_code 分流取消交易 / 取消授權
	 *
	 * @param int $order_id  訂單 ID
	 * @param int $refund_id 退款 ID
	 * @return void
	 */
	public function process_gateway_refund( int $order_id, int $refund_id ): void {
		if ( ! $this->is_this_gateway( $order_id ) ) {
			return;
		}

		$refund = \wc_get_order( $refund_id );
		$order  = \wc_get_order( $order_id );
		if ( ! $refund instanceof \WC_Order_Refund || ! $order instanceof \WC_Order || ! $refund->get_refunded_payment() ) {
			return;
		}

		if ( self::is_cvs_order( $order ) ) {
			$order->add_order_note( '⚠️ 黑貓PAY 超商代碼 / ATM 繳費不支援 API 退款，請人工處理' );
			return;
		}

		try {
			$amount = (int) \round( (float) $refund->get_amount() );
			$result = $this->refund_cocs( $order, $amount );
			$order->add_order_note( "✅ 黑貓PAY {$result}已受理，金額 {$amount} 元。原因：{$refund->get_reason()}" );
		} catch ( TcatPayApiException $e ) {
			self::fail_gateway_refund( $order, $refund, '黑貓PAY', $e->getMessage(), null, $e->error_code );
		} catch ( \Throwable $e ) {
			self::fail_gateway_refund( $order, $refund, '黑貓PAY', $e->getMessage() );
		}
	}

	/**
	 * COCS 退款分流（「請款了沒」是平台端事實，必須先查）
	 *
	 * @param \WC_Order $order  訂單
	 * @param int       $amount 退款金額
	 * @return string 執行的動作名稱
	 * @throws TcatPayApiException 平台失敗或狀態不允許
	 */
	private function refund_cocs( \WC_Order $order, int $amount ): string {
		$settings     = TcatPaySettingsDTO::instance();
		$client       = new TcatPayApiClient( $settings );
		$meta         = new TcatPayMetaKeys( $order );
		$trade_no     = $meta->get_trade_no();
		$order_amount = $meta->get_charge_amount();

		$query = $client->collect( TcatPayApiClient::CMD_COCS_ORDER_QUERY, [ 'cust_order_no' => $trade_no ] );
		$code  = \is_numeric( $query['process_code'] ?? null ) ? (int) $query['process_code'] : -1;

		if ( $code >= 20 ) {
			$client->collect(
				TcatPayApiClient::CMD_COCS_ORDER_REFUND,
				[
					'cust_order_no' => $trade_no,
					'order_amount'  => $order_amount,
					'refund_amount' => $amount,
					'acquirer_type' => $settings->acquirer_type,
					'send_time'     => self::now(),
				]
			);
			return '取消交易（退款）';
		}

		if ( 15 !== $code ) {
			throw new TcatPayApiException( "黑貓PAY 訂單目前狀態（process_code={$code}）不允許線上退款，請人工處理", ErrorCode::UNSUPPORTED );
		}
		if ( $amount < $order_amount ) {
			throw new TcatPayApiException( '黑貓PAY 尚未請款的交易僅支援全額取消授權，部分退款請待請款完成後再退或人工處理', ErrorCode::UNSUPPORTED );
		}

		$client->collect(
			TcatPayApiClient::CMD_COCS_ORDER_CANCEL,
			[
				'cust_order_no' => $trade_no,
				'order_amount'  => $order_amount,
				'acquirer_type' => $settings->acquirer_type,
				'send_time'     => self::now(),
			]
		);
		return '取消授權';
	}

	/**
	 * 請款（CocsCashRequest 全額）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public function capture( \WC_Order $order ): void {
		$this->run_credit_action(
			$order,
			'請款',
			static fn( TcatPayApiClient $client, TcatPayMetaKeys $meta, TcatPaySettingsDTO $settings ): array => $client->collect(
				TcatPayApiClient::CMD_COCS_CASH_REQUEST,
				[
					'cust_order_no' => $meta->get_trade_no(),
					'order_amount'  => $meta->get_charge_amount(),
					'cr_amount'     => $meta->get_charge_amount(),
					'send_time'     => self::now(),
				]
			)
		);
	}

	/**
	 * 取消授權（CocsOrderCancel，請款前、僅全額）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public function void_auth( \WC_Order $order ): void {
		$this->run_credit_action(
			$order,
			'取消授權',
			static fn( TcatPayApiClient $client, TcatPayMetaKeys $meta, TcatPaySettingsDTO $settings ): array => $client->collect(
				TcatPayApiClient::CMD_COCS_ORDER_CANCEL,
				[
					'cust_order_no' => $meta->get_trade_no(),
					'order_amount'  => $meta->get_charge_amount(),
					'acquirer_type' => $settings->acquirer_type,
					'send_time'     => self::now(),
				]
			)
		);
	}

	/**
	 * 信用卡專屬操作共用流程（非信用卡留 note 不打 API；失敗留 note 不拋）
	 *
	 * @param \WC_Order $order  訂單
	 * @param string    $label  動作名稱
	 * @param \Closure  $action 動作
	 * @phpstan-param \Closure(TcatPayApiClient, TcatPayMetaKeys, TcatPaySettingsDTO): array<string, mixed> $action
	 * @return void
	 */
	private function run_credit_action( \WC_Order $order, string $label, \Closure $action ): void {
		if ( self::is_cvs_order( $order ) ) {
			$order->add_order_note( "⚠️ 非信用卡付款方式不支援黑貓PAY API {$label}" );
			return;
		}

		try {
			$settings = TcatPaySettingsDTO::instance();
			$meta     = new TcatPayMetaKeys( $order );
			$action( new TcatPayApiClient( $settings ), $meta, $settings );
			$order->add_order_note( "✅ 黑貓PAY 信用卡{$label}成功，交易編號 {$meta->get_trade_no()}" );
		} catch ( \Throwable $e ) {
			$order->add_order_note( "❌ 黑貓PAY 信用卡{$label}失敗：{$e->getMessage()}" );
		}
	}

	/**
	 * 查詢交易（依子方式 CocsOrderQuery / CvsOrderQuery）
	 *
	 * @param \WC_Order $order 訂單
	 * @return array<string, mixed>
	 * @throws TcatPayApiException 查詢失敗
	 */
	public function query_trade( \WC_Order $order ): array {
		return $this->query_by_trade_no( ( new TcatPayMetaKeys( $order ) )->get_trade_no(), self::is_cvs_order( $order ) );
	}

	/**
	 * 以交易編號查詢平台
	 *
	 * @param string $trade_no 交易編號
	 * @param bool   $is_cvs   是否 CVS
	 * @return array<string, mixed>
	 * @throws TcatPayApiException 查詢失敗
	 */
	private function query_by_trade_no( string $trade_no, bool $is_cvs ): array {
		return ( new TcatPayApiClient( TcatPaySettingsDTO::instance() ) )->collect(
			$is_cvs ? TcatPayApiClient::CMD_CVS_ORDER_QUERY : TcatPayApiClient::CMD_COCS_ORDER_QUERY,
			[ 'cust_order_no' => $trade_no ]
		);
	}

	/**
	 * 後台訂單操作：查詢補單
	 *
	 * @param array<string, string> $actions 既有操作
	 * @param \WC_Order|null        $order   訂單
	 * @return array<string, string>
	 */
	public static function add_order_actions( array $actions, ?\WC_Order $order = null ): array {
		if ( $order instanceof \WC_Order && self::has_tcat_payment( $order ) ) {
			$actions[ self::ACTION_QUERY ] = \__( '黑貓PAY 重新查詢付款狀態（補單）', 'power_checkout' );
		}
		return $actions;
	}

	/**
	 * 「查詢補單」handler（APN 漏接時以平台查詢認列）
	 *
	 * @param \WC_Order $order 訂單
	 * @return void
	 */
	public static function handle_query_action( \WC_Order $order ): void {
		if ( ! self::has_tcat_payment( $order ) ) {
			return;
		}
		$meta     = new TcatPayMetaKeys( $order );
		$trade_no = $meta->get_trade_no();
		// 已由別家付清：每一筆都要查完，才知道顧客是不是付了兩次
		$is_paid_elsewhere = $order->is_paid() && self::ID !== $order->get_payment_method();
		self::query_and_settle( $order, $trade_no, $meta->is_code_trade( $trade_no ), '' );

		// 取號後改刷卡：先前的代碼仍可能已經繳費（最多查最近 3 組）
		foreach ( \array_slice( \array_diff( \array_map( 'strval', \array_keys( $meta->get_codes() ) ), [ $trade_no ] ), -3 ) as $code_trade_no ) {
			if ( $order->is_paid() && ! $is_paid_elsewhere ) {
				return;
			}
			self::query_and_settle( $order, $code_trade_no, true, "先前取號 {$code_trade_no} " );
		}

		// 刷卡結果未定時又改成取號：先前的刷卡也要查
		foreach ( \array_slice( \array_diff( PendingPaymentWindow::get_unresolved( $order, self::ID ), [ $trade_no ] ), -3 ) as $card_trade_no ) {
			if ( $order->is_paid() && ! $is_paid_elsewhere ) {
				return;
			}
			self::query_and_settle( $order, $card_trade_no, false, "先前刷卡 {$card_trade_no} " );
		}
	}

	/**
	 * 向平台查一筆並留備註，已收款就認列（never-throw）
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 交易編號
	 * @param bool      $is_cvs   是否 ibon / ATM
	 * @param string    $label    備註用的說明
	 * @return void
	 */
	private static function query_and_settle( \WC_Order $order, string $trade_no, bool $is_cvs, string $label ): void {
		try {
			$query = ( new self() )->query_by_trade_no( $trade_no, $is_cvs );
			$order->add_order_note( "黑貓PAY {$label}查詢結果：process_code=" . ( \is_scalar( $query['process_code'] ?? null ) ? (string) $query['process_code'] : '-' ) );
			if ( ! StatusManager::is_platform_paid( $query, $is_cvs ) ) {
				ReturnedPaymentManager::close_if_failed( $order, $trade_no, $query );
			} elseif ( ! $order->is_paid() || StatusManager::is_paid_by_other( $order, $trade_no ) ) { // 已用別的方式付清的，只會留「疑似重複付款」備註
				( new StatusManager( $order ) )->settle_paid( $query, $trade_no, "{$trade_no}:QUERY", null, \__( '查詢補單', 'power_checkout' ), $is_cvs );
			}
		} catch ( \Throwable $e ) {
			$order->add_order_note( "❌ 黑貓PAY {$label}查詢失敗：{$e->getMessage()}" );
		}
	}

	// endregion

	// region 共用

	/**
	 * [Filter] 顧客要改用別家付款時，上一筆黑貓PAY 是否結果未定（見 PendingPaymentGuard::FILTER）
	 *
	 * 顧客在黑貓PAY 的刷卡頁送出，我方不會收到「已送出」的通知，因此每次都向平台查詢；查詢失敗也先擋，最多 30 分鐘。
	 * ⚠️ process_code 14（繳款人確認）在收單行為統一金流或開啟「跳過刷卡確認頁」時，開啟刷卡頁就會觸發，
	 * 規格書沒有更細的狀態可分辨有沒有刷卡，所以一律先擋，30 分鐘由顧客前往刷卡頁時起算。
	 * 選黑貓PAY 本身不擋（照舊可以重新付款），只在查到已付款時結算；例外是刷卡成功導回後結果未定，
	 * 這時確定顧客刷過卡，黑貓PAY 也先擋（見 ReturnedPaymentManager）。
	 *
	 * @param string    $message 攔截原因
	 * @param \WC_Order $order   訂單
	 * @param string    $chosen  顧客選的付款方式
	 * @return string
	 */
	public static function get_pending_message( string $message, \WC_Order $order, string $chosen ): string {
		$meta     = new TcatPayMetaKeys( $order );
		$trade_no = $meta->get_trade_no();
		if ( '' !== $message || '' === $trade_no ) {
			return $message;
		}

		$is_cvs    = self::is_cvs_order( $order );
		$trade_nos = PendingPaymentWindow::get_unresolved( $order, self::ID );
		// 目前這筆有取號或開過刷卡頁才需要查（建單失敗的不用）
		if ( $is_cvs ? [] !== $meta->get_payment_info() : '' !== $meta->get_payment_url() ) {
			$trade_nos[] = $trade_no;
		}
		foreach ( \array_slice( \array_unique( $trade_nos ), -3 ) as $no ) {
			// 只有刷卡會記成結果未定；目前這筆才可能是 ibon / ATM
			self::check_pending( $order, $no, $is_cvs && $no === $trade_no );
			if ( ! $order->needs_payment() ) {
				return $message;
			}
		}

		$is_waiting = self::ID === $chosen ? ReturnedPaymentManager::is_waiting( $order ) : PendingPaymentWindow::is_waiting( $order, self::ID );
		return $is_waiting ? PendingPaymentWindow::get_message( '黑貓PAY' ) : $message;
	}

	/**
	 * 向平台查一筆付款：已付款就結算，確定還沒付款就不再等待，其餘記成結果未定
	 *
	 * @param \WC_Order $order    訂單
	 * @param string    $trade_no 交易編號
	 * @param bool      $is_cvs   是否 ibon / ATM（取號後還沒繳費，可以改用別家）
	 * @return void
	 */
	private static function check_pending( \WC_Order $order, string $trade_no, bool $is_cvs ): void {
		$since = 0;
		try {
			$query   = ( new self() )->query_by_trade_no( $trade_no, $is_cvs );
			$is_paid = StatusManager::is_platform_paid( $query, $is_cvs );
			if ( $is_paid ) {
				( new StatusManager( $order ) )->settle_paid( $query, $trade_no, "{$trade_no}:QUERY", null, \__( '改用其他付款方式前查詢', 'power_checkout' ), $is_cvs );
				// 這筆已處理過、商家又把訂單改回等待付款：由商家決定，不再記成結果未定
				if ( ! $order->needs_payment() || ( new HandledPayments( $order ) )->contains( $trade_no ) ) {
					return;
				}
			}
			if ( ! $is_paid && ! $is_cvs && ReturnedPaymentManager::is_undecided( $order, $trade_no ) ) {
				ReturnedPaymentManager::close_if_failed( $order, $trade_no, $query ); // 其餘代碼不代表沒刷卡，繼續等
				return;
			}
			$code       = $query['process_code'] ?? null;
			$is_unknown = ! \is_numeric( $code ) || self::CODE_CONFIRMED === (int) $code;
			if ( ! $is_paid && ( $is_cvs || ! $is_unknown ) ) {
				PendingPaymentWindow::close( $order, $trade_no );
				return;
			}
			$meta = new TcatPayMetaKeys( $order );
			if ( \is_numeric( $code ) && $trade_no === $meta->get_trade_no() ) {
				$since = self::get_confirmed_at( $meta->get_payment_url_at(), $query['process_code_update_time'] ?? null );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "黑貓PAY 改用別家付款前查詢失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
			if ( $is_cvs ) {
				return;
			}
		}
		PendingPaymentWindow::open( $order, self::ID, $trade_no, $since );
	}

	/**
	 * 代碼 14 從何時起算：前往刷卡頁與平台狀態時間取較晚的（顧客可能在刷卡頁停留很久才按確認）
	 *
	 * 兩個時間對不上（缺漏、格式不符、時區不符、未來時間，或早於前往刷卡頁）就不採用，回 0 由第一次改用別家起算：
	 * 不會立刻放行，也最多只等 30 分鐘。
	 *
	 * @param int   $opened_at  前往刷卡頁的時間（0 = 舊訂單沒有記錄）
	 * @param mixed $updated_at 平台回傳的狀態變更時間（台灣時間 Y-m-d H:i:s）
	 * @return int 時間戳；0 = 由現在起算
	 */
	private static function get_confirmed_at( int $opened_at, mixed $updated_at ): int {
		$updated_at = \is_string( $updated_at ) ? \trim( $updated_at ) : '';
		$date       = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $updated_at, new \DateTimeZone( 'Asia/Taipei' ) );
		if ( $opened_at <= 0 || ! $date || $date->format( 'Y-m-d H:i:s' ) !== $updated_at ) {
			return 0;
		}
		$now       = \time();
		$timestamp = $date->getTimestamp();
		if ( $timestamp < $opened_at - self::CLOCK_SKEW || $timestamp > $now + self::CLOCK_SKEW ) {
			return 0;
		}
		return \min( $now, \max( $opened_at, $timestamp ) );
	}

	/**
	 * 這張訂單是否用黑貓PAY 付款，或還有結果未定的黑貓PAY 付款（顧客已改選別家）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function has_tcat_payment( \WC_Order $order ): bool {
		return self::ID === $order->get_payment_method() || [] !== PendingPaymentWindow::get_unresolved( $order, self::ID );
	}

	/**
	 * Provider meta：api-redirect；COCS 支援退款 / 部分退款 / 請款 / 取消授權 / 查詢；不做定期定額（ASM-5）
	 *
	 * @return ProviderMetaDTO
	 */
	public function get_provider_meta(): ProviderMetaDTO {
		return new ProviderMetaDTO(
			id: self::ID,
			payment_mode: PaymentMode::API_REDIRECT,
			order_creation_strategy: OrderCreationStrategy::PRE_CREATE_PENDING,
			capabilities: new PaymentCapabilitiesDTO(
				refund: true,
				partial_refund: true,
				capture: true,
				void: true,
				query: true,
				recurring: false,
			),
		);
	}

	/**
	 * 訂單是否為 CVS / ATM（依我方寫入的子方式 meta，不信任外部輸入）
	 *
	 * @param \WC_Order $order 訂單
	 * @return bool
	 */
	private static function is_cvs_order( \WC_Order $order ): bool {
		$method = TcatPayMethod::tryFrom( ( new TcatPayMetaKeys( $order ) )->get_method() );
		return null !== $method && $method->is_cvs();
	}

	/** @return string 平台 send_time 格式的當下時間（站台時區） */
	private static function now(): string {
		return \wp_date( 'Y-m-d H:i:s' ) ?: \gmdate( 'Y-m-d H:i:s' );
	}

	/** 初始化（gateway 啟用時）：thank-you 顯示、後台查詢補單 @return void */
	public static function init(): void {
		\add_action( 'woocommerce_thankyou_' . self::ID, [ __CLASS__, 'render_thankyou' ] );
		\add_filter( 'woocommerce_order_actions', [ __CLASS__, 'add_order_actions' ], 10, 2 );
		\add_action( 'woocommerce_order_action_' . self::ACTION_QUERY, [ __CLASS__, 'handle_query_action' ] );
	}

	/** 註冊區塊結帳整合（含子方式選項） @return void */
	public static function register_checkout_blocks(): void {
		\add_action(
			'woocommerce_blocks_payment_method_type_registration',
			static function ( PaymentMethodRegistry $registry ): void {
				if ( ! \class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
					return;
				}
				$gateway = GatewayUtils::get_gateway( self::ID );
				if ( $gateway instanceof AbstractPaymentGateway ) {
					$registry->register( new TcatPayBlocksIntegration( $gateway ) );
				}
			}
		);
	}

	// endregion
}
