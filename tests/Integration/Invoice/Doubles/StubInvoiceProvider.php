<?php
/**
 * 可指定開立結果的發票服務商替身（issue #150）
 */

declare( strict_types=1 );

namespace Tests\Integration\Invoice\Doubles;

use J7\PowerCheckout\Domains\Invoice\Shared\Helpers\MetaKeys;
use J7\PowerCheckout\Domains\Invoice\Shared\Interfaces\IInvoiceService;
use J7\PowerCheckout\Shared\Abstracts\BaseService;

/** 開立結果由建構時傳入的 callable 決定 */
final class StubInvoiceProvider extends BaseService implements IInvoiceService {

	/** @var int 開立次數 */
	public int $calls = 0;

	/** @param \Closure $on_issue fn(): \WP_Error|array，可丟例外；回陣列時寫入開立資料 */
	public function __construct( public \Closure $on_issue ) {}

	public static function get_settings( bool $with_default = true ): array {
		return [ 'auto_issue_order_statuses' => [ 'wc-processing' ] ];
	}

	public function issue( \WC_Order|int $order_or_id ): array|\WP_Error {
		++$this->calls;
		$result = ( $this->on_issue )();
		if (\is_array( $result )) {
			( new MetaKeys( $order_or_id ) )->update_issued_data( $result );
		}
		return $result;
	}

	public function cancel( \WC_Order|int $order_or_id ): array|\WP_Error {
		return [];
	}

	public function get_invoice_number( \WC_Order $order ): string {
		return (string) ( new MetaKeys( $order ) )->get_issued_data( 'no', '' );
	}
}
