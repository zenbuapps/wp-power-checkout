<?php
/**
 * PAYUNi 站內付 ReturnURL：3D 驗證結束後，瀏覽器由 PAYUNi 回到商店的端點
 *
 * PAYUNi 以 Form POST 把瀏覽器送回來，這裡導回訂單完成頁：
 *  - 是否付款一律由伺服器向 PAYUNi 查詢或 NotifyURL 決定，不採用瀏覽器帶回的付款結果。
 *  - 不直接把 ReturnURL 設成完成頁：跨站 POST 不會帶登入 cookie，會員會被要求重新登入；改以 303 轉成 GET 就會帶。
 *  - 網址帶 order_key，不符就回首頁，不透露訂單是否存在。
 *
 * @see .claude/skills/payuni-uni-embed-v3/SKILL.md §API 2 ReturnURL（選填，不需在 PAYUNi 後台設定）
 */

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Http;

use J7\PowerCheckout\Domains\Payment\Payuni\Shared\Helpers\PayuniCrypto;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\DTOs\PayuniUniEmbedSettingsDTO;
use J7\PowerCheckout\Domains\Payment\PayuniUniEmbed\Managers\AttemptManager;
use J7\PowerCheckout\Plugin;
use J7\WpUtils\Classes\ApiBase;
use J7\WpUtils\Traits\SingletonTrait;

/**
 * PAYUNi 站內付 ReturnURL 端點（永遠 303）
 */
final class PayuniUniEmbedReturn extends ApiBase {
	use SingletonTrait;

	/** @var string Namespace */
	protected $namespace = 'power-checkout/payuni';

	/**
	 * APIs（GET：顧客重新整理或手動開啟網址時也能回到完成頁）
	 *
	 * @var array<array{endpoint: string, method: string, permission_callback?: callable|null, callback?: callable|null, schema?: array<string, mixed>|null}> API 列表
	 */
	protected $apis = [
		[
			'endpoint'            => 'uni-embed/return',
			'method'              => 'post',
			'permission_callback' => '__return_true',
		],
		[
			'endpoint'            => 'uni-embed/return',
			'method'              => 'get',
			'permission_callback' => '__return_true',
		],
	];

	/** Register hooks @return void */
	public static function register_hooks(): void {
		self::instance();
	}

	/**
	 * PAYUNi 送瀏覽器回來（Form POST）
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function post_uni_embed_return_callback( \WP_REST_Request $request ): \WP_REST_Response {
		return self::handle( $request );
	}

	/**
	 * 直接開啟網址
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	public function get_uni_embed_return_callback( \WP_REST_Request $request ): \WP_REST_Response {
		return self::handle( $request );
	}

	/**
	 * 送出授權時帶給 PAYUNi 的 ReturnURL
	 *
	 * @param \WC_Order $order 訂單
	 * @return string
	 */
	public static function get_return_url( \WC_Order $order ): string {
		return \add_query_arg(
			[
				'order_id' => (string) $order->get_id(),
				'key'      => $order->get_order_key(),
			],
			\rest_url( 'power-checkout/payuni/uni-embed/return' )
		);
	}

	/**
	 * 導回訂單完成頁；訂單驗證碼不符則回首頁
	 *
	 * @param \WP_REST_Request $request 請求
	 * @return \WP_REST_Response
	 */
	private static function handle( \WP_REST_Request $request ): \WP_REST_Response {
		$url = \home_url( '/' );
		try {
			$order = self::get_order( $request->get_query_params() ); // 只看網址參數，表單內容不能指定訂單
			if ( null !== $order ) {
				$url = $order->get_checkout_order_received_url();
				self::await_result( $order, $request->get_body_params() );
			}
		} catch ( \Throwable $e ) {
			Plugin::logger( 'PAYUNi UNi Embed 導回商店處理失敗', 'error', [ 'error' => $e->getMessage() ] );
		}
		return new \WP_REST_Response(
			null,
			303,
			[
				'Location'      => $url,
				'Cache-Control' => 'no-store, private',
			]
		);
	}

	/**
	 * @param array<mixed> $params 網址參數
	 * @return \WC_Order|null 訂單不存在或驗證碼不符回 null
	 */
	private static function get_order( array $params ): ?\WC_Order {
		$order_id = $params['order_id'] ?? '';
		$key      = $params['key'] ?? '';
		if ( ! \is_string( $order_id ) || ! \is_string( $key ) || '' === $key ) {
			return null;
		}
		$order = \wc_get_order( (int) $order_id );
		return $order instanceof \WC_Order && \hash_equals( $order->get_order_key(), $key ) ? $order : null;
	}

	/**
	 * 表單確實來自 PAYUNi、而且是這張訂單結果未定的付款：先向 PAYUNi 查到結果再導回，顧客一回來就看到正確結果
	 *
	 * 不採用表單內的付款結果；簽章只用來決定要不要立即查詢（任何人都能送的請求不可占用查詢與等待時間）。
	 *
	 * @param \WC_Order    $order 訂單
	 * @param array<mixed> $body  Form POST 內容
	 * @return void
	 */
	private static function await_result( \WC_Order $order, array $body ): void {
		$info     = $body['EncryptInfo'] ?? '';
		$hash     = $body['HashInfo'] ?? '';
		$settings = PayuniUniEmbedSettingsDTO::instance();
		if ( ! \is_string( $info ) || ! \is_string( $hash ) || '' === $info || '' === $settings->hash_key || '' === $settings->hash_iv ) {
			return;
		}
		$crypto = new PayuniCrypto( $settings->hash_key, $settings->hash_iv );
		if ( ! $crypto->verify_hash( $info, $hash ) ) {
			return;
		}
		$trade_no = $crypto->decrypt( $info )['MerTradeNo'] ?? '';
		if ( \is_string( $trade_no ) && '' !== $trade_no ) {
			( new AttemptManager( $order ) )->await_result( $trade_no );
		}
	}
}
