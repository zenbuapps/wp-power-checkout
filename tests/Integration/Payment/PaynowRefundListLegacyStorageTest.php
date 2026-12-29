<?php
/**
 * PayNow 退款清單與拒絕回應：HPOS 關閉時跑同一組測試
 *
 * @group paynow
 * @group payment
 */

declare(strict_types=1);

namespace Tests\Integration\Payment;

require_once __DIR__ . '/PaynowRefundListTest.php';

/** 訂單存在 wp_posts */
final class PaynowRefundListLegacyStorageTest extends PaynowRefundListTest {

	/** @return bool 這組測試的訂單儲存方式 */
	protected function is_hpos(): bool {
		return false;
	}
}
