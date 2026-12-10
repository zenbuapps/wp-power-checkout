<?php
/**
 * Standalone synthetic tests for issue #63 (光貿「只傳開立發票必要欄位」).
 * No WordPress bootstrap and no invoice requests: run with `php tests/standalone/amego-minimal-buyer-data.php`.
 */
declare(strict_types=1);

namespace J7\WpUtils\Classes { class DTO { public function __construct( array $args = [] ) { foreach ( $args as $k => $v ) { $this->$k = $v; } } } }
namespace J7\PowerCheckout\Shared\Enums { enum Mode: string { case PROD = 'prod'; case TEST = 'test'; } }
namespace J7\PowerCheckout\Shared\DTOs { class BaseSettingsDTO extends \J7\WpUtils\Classes\DTO { public \J7\PowerCheckout\Shared\Enums\Mode $mode = \J7\PowerCheckout\Shared\Enums\Mode::PROD; } }
namespace J7\PowerCheckout\Shared\Utils {
	class ProviderUtils { public static function get_option( ...$args ) { return null; } }
	class OrderUtils { public static function get_full_address( $order ): string { return '台北市中正區重慶南路一段 122 號'; } }
}
namespace J7\PowerCheckout\Domains\Invoice\Amego\Services { class AmegoProvider { const ID = 'amego'; } }
namespace {
	class WC_Order {
		public function get_billing_phone(): string { return '0912345678'; }
		public function get_billing_email(): string { return 'buyer@example.com'; }
	}
	$root = dirname( __DIR__, 2 ) . '/inc/classes/Domains/Invoice/Amego/DTOs/';
	require $root . 'AmegoSettingsDTO.php';
	require $root . 'IssueInvoiceParamsDTO.php';

	use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\AmegoSettingsDTO;
	use J7\PowerCheckout\Domains\Invoice\Amego\DTOs\IssueInvoiceParamsDTO;

	function check( bool $cond, string $msg ): void { if ( ! $cond ) { throw new Exception( $msg ); } }
	$count = 0;

	// 1. 預設 no：維持現狀
	$settings = new AmegoSettingsDTO();
	check( false === $settings->is_minimal_buyer_data(), '預設應關閉' );
	$args = IssueInvoiceParamsDTO::get_buyer_contact_args( new WC_Order(), $settings->is_minimal_buyer_data() );
	check( '0912345678' === $args['BuyerTelephoneNumber'], '關閉時送電話' );
	check( '' !== $args['BuyerAddress'], '關閉時送地址' );
	$count++;

	// 2. 開啟：地址、電話為空，Email 保留
	$settings = new AmegoSettingsDTO( [ 'minimal_buyer_data' => 'yes' ] );
	$args     = IssueInvoiceParamsDTO::get_buyer_contact_args( new WC_Order(), $settings->is_minimal_buyer_data() );
	check( '' === $args['BuyerAddress'], '開啟後不送地址' );
	check( '' === $args['BuyerTelephoneNumber'], '開啟後不送電話' );
	check( 'buyer@example.com' === $args['BuyerEmailAddress'], 'Email 保留' );
	check( [ 'BuyerAddress', 'BuyerTelephoneNumber', 'BuyerEmailAddress' ] === array_keys( $args ), '只回這三個欄位' );
	$count++;

	// 3. 設定值正規化
	foreach ( [ 'yes' => true, 'YES' => true, '1' => true, 'true' => true, 'no' => false, '' => false, '0' => false ] as $raw => $expected ) {
		check( $expected === ( new AmegoSettingsDTO( [ 'minimal_buyer_data' => (string) $raw ] ) )->is_minimal_buyer_data(), "正規化 {$raw}" );
	}
	$count++;

	echo "PASS {$count} cases\n";
}
