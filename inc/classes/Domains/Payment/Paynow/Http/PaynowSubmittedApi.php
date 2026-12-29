<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\Paynow\Http;

use J7\PowerCheckout\Domains\Payment\Paynow\Managers\PendingManager;
use J7\PowerCheckout\Domains\Payment\Paynow\Services\PaynowGateway;
use J7\PowerCheckout\Domains\Payment\Paynow\Shared\Helpers\PaynowMetaKeys;
use J7\PowerCheckout\Domains\Payment\Shared\Services\PendingPaymentWindow;
use J7\PowerCheckout\Plugin;
use J7\WpUtils\Classes\ApiBase;
use J7\WpUtils\Traits\SingletonTrait;

/**
 * 顧客按下付款時，前端通知後端「已送出」
 *
 * 付款由 PayNow 元件直接送到 PayNow，後端不知道；沒有這個通知時，漏收付款通知就沒有人會去查。
 * 這裡只記錄與查詢，收到的內容不會用來判斷付款結果。
 */
final class PaynowSubmittedApi extends ApiBase {
	use SingletonTrait;

	/** @var string Namespace power-checkout/paynow */
	protected $namespace = 'power-checkout/paynow';

	/**
	 * APIs
	 *
	 * @var array<array{endpoint: string, method: string, permission_callback?: callable|null, callback?: callable|null, schema?: array<string, mixed>|null}> API 列表
	 */
	protected $apis = [
		[
			'endpoint'            => 'submitted',
			'method'              => 'post',
			'permission_callback' => '__return_true', // 訪客也能付款，callback 內以 order_key 驗證
		],
	];

	/** Register hooks @return void */
	public static function register_hooks(): void {
		self::instance();
	}

	/**
	 * { order_id, order_key, rejected, reason }；rejected=yes 表示元件回報明確失敗，由後端向 PayNow 確認；reason 為元件的原始訊息，只留給商家看
	 *
	 * 成功時回傳 data.confirming：這筆付款是否仍在確認中（不是付款結果）
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function post_submitted_callback( \WP_REST_Request $request ): \WP_REST_Response {
		$order_id  = $request->get_param( 'order_id' );
		$order_key = $request->get_param( 'order_key' );
		$order     = \is_numeric( $order_id ) ? \wc_get_order( (int) $order_id ) : false;
		if ( ! $order instanceof \WC_Order || ! \is_string( $order_key ) || '' === $order_key || ! \hash_equals( $order->get_order_key(), $order_key ) ) {
			return self::response( 'error', 403 );
		}
		if ( PaynowGateway::ID !== $order->get_payment_method() || ! $order->needs_payment() || '' === ( new PaynowMetaKeys( $order ) )->get_payment_intent_id() ) {
			return self::response( 'error', 400 );
		}

		try {
			if ( 'yes' === $request->get_param( 'rejected' ) ) {
				$reason = $request->get_param( 'reason' );
				if ( \is_string( $reason ) ) {
					PendingManager::note_reason( $order, $reason );
				}
				PendingManager::check_rejected( $order );
			} else {
				PendingManager::submit( $order );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( "PayNow 記錄已送出的付款失敗 #{$order->get_id()}", 'error', [ 'error' => $e->getMessage() ] );
		}
		return self::response( 'success', 200, [ 'confirming' => PendingPaymentWindow::is_waiting( $order, PaynowGateway::ID ) ] );
	}

	/** @return string 端點網址（給前端） */
	public static function get_submitted_url(): string {
		return \rest_url( 'power-checkout/paynow/submitted' );
	}

	/**
	 * @param string                   $code   success｜error
	 * @param int                      $status HTTP 狀態碼
	 * @param array<string, bool>|null $data   回傳資料
	 * @return \WP_REST_Response
	 */
	private static function response( string $code, int $status, ?array $data = null ): \WP_REST_Response {
		return new \WP_REST_Response(
			[
				'code'    => $code,
				'message' => '',
				'data'    => $data,
			],
			$status
		);
	}
}
