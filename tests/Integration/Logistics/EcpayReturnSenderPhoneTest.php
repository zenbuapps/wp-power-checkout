<?php
/** 綠界超商退貨送出的寄件人手機 */

declare( strict_types=1 );

namespace Tests\Integration\Logistics;

use J7\PowerCheckout\Domains\Invoice\Ecpay\Shared\Helpers\AesCrypto;
use J7\PowerCheckout\Domains\Logistics\Ecpay\DTOs\EcpayLogisticsSettingsDTO;
use J7\PowerCheckout\Domains\Logistics\Ecpay\Services\EcpayLogisticsProvider;
use J7\PowerCheckout\Domains\Logistics\Shared\Helpers\LogisticsMetaKeys;
use J7\PowerCheckout\Shared\Utils\ProviderUtils;
use Tests\Integration\TestCase;

/**
 * SenderPhone：綠界規定 09 開頭共 10 碼；萊爾富必填，全家與 7-11 選填。
 *
 * @group logistics
 * @group ecpay
 */
final class EcpayReturnSenderPhoneTest extends TestCase {

	private const HASH_KEY = '5294y06JbISpM5x9';
	private const HASH_IV  = 'v77hoKGq4kWxNNIS';

	/** @var array<int, array<string, mixed>> 送給綠界的 Data */
	private array $sent = [];

	/** 無外部依賴 */
	protected function configure_dependencies(): void {}

	public function set_up(): void {
		parent::set_up();
		\putenv( 'API_MODE=sandbox' );
		\add_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10, 2 );
	}

	public function tear_down(): void {
		\remove_filter( 'pre_http_request', [ $this, 'fake_ecpay' ], 10 );
		\delete_option( ProviderUtils::get_option_name( EcpayLogisticsProvider::ID ) );
		EcpayLogisticsSettingsDTO::reset();
		\putenv( 'API_MODE=mock' );
		parent::tear_down();
	}

	/**
	 * 攔下請求並回覆成功
	 *
	 * @param mixed                $pre  前值
	 * @param array<string, mixed> $args 請求
	 * @return array<string, mixed>
	 */
	public function fake_ecpay( mixed $pre, array $args ): array {
		$crypto       = new AesCrypto( self::HASH_KEY, self::HASH_IV );
		$body         = \json_decode( (string) $args['body'], true );
		$this->sent[] = $crypto->decrypt( (string) $body['Data'] );
		return [
			'headers'  => [],
			'cookies'  => [],
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'body'     => (string) \wp_json_encode(
				[
					'TransCode' => 1,
					'Data'      => $crypto->encrypt(
						[
							'RtnCode'           => 1,
							'ReturnLogisticsID' => 'R1',
						]
					),
				]
			),
		];
	}

	/**
	 * @param string $sender_phone 設定頁的寄件人電話
	 * @param string $sub_type     物流子類型
	 */
	private function create_order( string $sender_phone, string $sub_type ): \WC_Order {
		$this->enable_provider(
			EcpayLogisticsProvider::ID,
			[
				'mode'             => 'test',
				'account_type'     => 'b2c',
				'b2c_merchant_id'  => '2000132',
				'b2c_hash_key'     => self::HASH_KEY,
				'b2c_hash_iv'      => self::HASH_IV,
				'sender_phone'     => $sender_phone,
				'server_reply_url' => 'https://example.com/callback',
			]
		);
		EcpayLogisticsSettingsDTO::reset();
		$order = $this->create_wc_order(
			[
				'status' => 'processing',
				'total'  => 100,
			]
		);
		$meta  = new LogisticsMetaKeys( $order );
		$meta->update_ref( '1234567890' );
		$meta->update_sub_type( $sub_type );
		return $order;
	}

	/**
	 * @group happy
	 * @dataProvider provide_mobiles
	 * @param string $sender_phone 設定頁的寄件人電話
	 */
	public function test_三家超商都送出十碼手機且設定不變( string $sender_phone ): void {
		foreach ( [ 'FAMI', 'UNIMART', 'HILIFE' ] as $index => $sub_type ) {
			EcpayLogisticsProvider::instance()->create_return( $this->create_order( $sender_phone, $sub_type ) );
			$this->assertSame( '0912345678', $this->sent[ $index ]['SenderPhone'], $sub_type );
		}
		$this->assertSame( $sender_phone, ProviderUtils::get_option( EcpayLogisticsProvider::ID, 'sender_phone' ) );
	}

	/** @return array<string, array{0: string}> */
	public static function provide_mobiles(): array {
		return [
			'原本就合格' => [ '0912345678' ],
			'橫線'    => [ '0912-345-678' ],
			'國碼'    => [ '+886 912-345-678' ],
			'全形'    => [ '０９１２３４５６７８' ],
		];
	}

	/**
	 * @group error
	 * @testWith [""]
	 *           ["02-26550557"]
	 *           ["091234567"]
	 *           ["+85291234567"]
	 * @param string $sender_phone 設定頁的寄件人電話
	 */
	public function test_萊爾富沒有合格手機時不送出並說明原因( string $sender_phone ): void {
		$order = $this->create_order( $sender_phone, 'HILIFE' );

		$message = '';
		try {
			EcpayLogisticsProvider::instance()->create_return( $order );
		} catch ( \Exception $e ) {
			$message = $e->getMessage();
		}

		$this->assertStringContainsString( '萊爾富退貨必須有寄件人手機', $message );
		$this->assertSame( [], $this->sent );
	}

	/**
	 * @group edge
	 * @testWith ["FAMI"]
	 *           ["UNIMART"]
	 * @param string $sub_type 物流子類型
	 */
	public function test_選填的超商不合格時不帶電話並寫在訂單備註( string $sub_type ): void {
		$order = $this->create_order( '02-26550557', $sub_type );

		EcpayLogisticsProvider::instance()->create_return( $order );

		$this->assertArrayNotHasKey( 'SenderPhone', $this->sent[0] );
		$this->assert_order_note_contains( $order, '這次退貨單沒有帶寄件人電話' );
	}

	/** @group happy */
	public function test_選填的超商沒有填電話時維持原本的送出內容(): void {
		EcpayLogisticsProvider::instance()->create_return( $this->create_order( '', 'FAMI' ) );

		$this->assertSame(
			[ 'LogisticsID', 'GoodsAmount', 'ServerReplyURL', 'ServiceType', 'SenderName' ],
			\array_values( \array_diff( \array_keys( $this->sent[0] ), [ 'GoodsName', 'MerchantID', 'dto_error' ] ) )
		);
	}

	/** @group edge */
	public function test_宅配退貨不受寄件人電話影響(): void {
		EcpayLogisticsProvider::instance()->create_return( $this->create_order( '02-26550557', 'HOME' ) );

		$this->assertArrayNotHasKey( 'SenderPhone', $this->sent[0] );
	}
}
