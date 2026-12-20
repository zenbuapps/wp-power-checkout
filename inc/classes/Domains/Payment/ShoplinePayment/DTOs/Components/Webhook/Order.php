<?php

declare(strict_types=1);

namespace J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Components\Webhook;

use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Traits\AmountTrait;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\Shared\Traits\ReferenceOrderIdTrait;
use J7\WpUtils\Classes\DTO;
use J7\PowerCheckout\Domains\Payment\ShoplinePayment\DTOs\Components;

/**
 * 付款交易裡面的 order
 *
 * @see https://docs.shoplinepayments.com/api/event/model/payment/
 *  */
final class Order extends DTO {
	use ReferenceOrderIdTrait;
	use AmountTrait;

	/** @var string *特店 ID (32)*/
	public string $merchantId;

	/** @var int *訂單建立時間*/
	public int $createTime;

	/** @var Customer *顧客資訊*/
	public Customer $customer;

	/** @var int|null *訂單過期時間， 文件上沒有這個屬性 2025/07/22 SLP 回覆固定會帶 null*/
	public int|null $expireTime;

	/** @var array<string> 必填屬性 */
	protected array $required_properties = [
		'merchantId',
		'amount',
		'referenceOrderId',
		'createTime',
		'customer',
	];

	/**
	 * @param array<string, mixed> $args 參數
	 * @return self 創建實例
	 * @throws \InvalidArgumentException 缺少 amount / customer 物件時（避免存取未定義的 key 產生 PHP Warning）
	 */
	public static function create( array $args ): self {
		foreach ( [ 'amount', 'customer' ] as $key ) {
			if ( ! isset( $args[ $key ] ) || ! \is_array( $args[ $key ] ) ) {
				throw new \InvalidArgumentException( "SLP order 缺少 {$key} 物件" );
			}
		}
		$args['amount']   = Components\Amount::parse( $args['amount'] );
		$args['customer'] = Customer::parse( $args['customer'] );
		return new self($args);
	}
}
