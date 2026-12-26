/**
 * 訂單完成頁「繳費資訊」與複製按鈕（issue #145）
 *
 * 只驗 PHPUnit 驗不到的瀏覽器行為：複製成功 / 失敗回饋、鍵盤操作、390 寬不溢出、重新整理不導轉。
 * 訂單與取號資訊以 REST 建立假資料，不對金流送任何請求。
 */
import { test, expect, type APIRequestContext, type Page } from '@playwright/test'
import { wpPost, wpDelete, createApiContext, type ApiOptions } from '../helpers/api-client.js'
import { getNonce } from '../helpers/admin-setup.js'
import { BASE_URL } from '../fixtures/test-data.js'

const ACCOUNT = '9103522175887271'

type Meta = { key: string; value: unknown }
type Case = { gateway: string; meta: Meta[]; code: string }

const CASES: Record<string, Case> = {
  綠界ATM: {
    gateway: 'ecpay_aio',
    code: ACCOUNT,
    meta: [
      { key: '_pc_ecpay_trade_no', value: 'E2E145ATM' },
      { key: '_pc_ecpay_payment_info', value: { MerchantTradeNo: 'E2E145ATM', PaymentType: 'ATM_TAISHIN', BankCode: '812', vAccount: ACCOUNT, PaymentNo: '', Barcode1: '', ExpireDate: '2099/12/31' } },
    ],
  },
  綠界條碼: {
    gateway: 'ecpay_aio',
    code: '',
    meta: [
      { key: '_pc_ecpay_trade_no', value: 'E2E145BAR' },
      { key: '_pc_ecpay_payment_info', value: { MerchantTradeNo: 'E2E145BAR', PaymentType: 'BARCODE_BARCODE', PaymentNo: '', Barcode1: '991231C09', Barcode2: '3453010376480018', Barcode3: '123145000001000', ExpireDate: '2099/12/31 23:59:59' } },
    ],
  },
  藍新ATM: {
    gateway: 'newebpay_mpg',
    code: '9876543210123456',
    meta: [
      { key: '_pc_newebpay_order_no', value: 'E2E145MPG' },
      { key: '_pc_newebpay_payment_info', value: { PaymentType: 'VACC', BankCode: '017', CodeNo: '9876543210123456', ExpireDate: '2099-12-31', ExpireTime: '23:59:59' } },
    ],
  },
  PAYUNi超商: {
    gateway: 'payuni_upp',
    code: 'CVS123456789',
    meta: [
      { key: '_pc_payuni_trade_no', value: 'E2E145UNI' },
      { key: '_pc_payuni_payment_info', value: { PaymentType: '3', Store: '7-ELEVEN', PayNo: 'CVS123456789', ExpireDate: '2099-12-31 23:59:59' } },
    ],
  },
}

test.describe('訂單完成頁 — 繳費資訊', () => {
  let ctx: APIRequestContext
  let opts: ApiOptions
  let productId = 0
  const urls: Record<string, string> = {}
  const orderIds: number[] = []

  // 顧客以訪客身分開訂單完成頁
  test.use({ storageState: { cookies: [], origins: [] }, extraHTTPHeaders: {} })

  test.beforeAll(async () => {
    ctx = await createApiContext(BASE_URL)
    opts = { request: ctx, baseURL: BASE_URL, nonce: getNonce() }

    const product = await wpPost<{ id: number }>(opts, 'wc/v3/products', { name: '[E2E] 繳費資訊商品', type: 'simple', regular_price: '1000', status: 'publish' })
    expect(product.status).toBeLessThan(300)
    productId = product.data.id

    for (const [name, item] of Object.entries(CASES)) {
      const order = await wpPost<{ id: number; payment_url: string }>(opts, 'wc/v3/orders', {
        status: 'pending',
        payment_method: item.gateway,
        payment_method_title: name,
        billing: { first_name: '[E2E]', last_name: name, email: 'e2e-payment-info@example.com', country: 'TW' },
        line_items: [{ product_id: productId, quantity: 1 }],
        meta_data: item.meta,
      })
      expect(order.status).toBeLessThan(300)
      orderIds.push(order.data.id)
      const pay = new URL(order.data.payment_url)
      urls[name] = `${pay.origin}${pay.pathname.replace('order-pay', 'order-received')}?key=${pay.searchParams.get('key')}`
    }
  })

  test.afterAll(async () => {
    for (const id of orderIds) await wpDelete(opts, `wc/v3/orders/${id}?force=true`).catch(() => {})
    if (productId) await wpDelete(opts, `wc/v3/products/${productId}?force=true`).catch(() => {})
    await ctx.dispose()
  })

  /** 攔截剪貼簿：不依賴瀏覽器權限，並可模擬非 https 與舊式複製失敗 */
  async function stubClipboard(page: Page, mode: 'ok' | 'legacy' | 'fail'): Promise<void> {
    await page.addInitScript((m) => {
      const w = window as unknown as { copied: string }
      w.copied = ''
      Object.defineProperty(window, 'isSecureContext', { value: m === 'ok' })
      Object.defineProperty(navigator, 'clipboard', {
        value: m === 'ok' ? { writeText: (t: string) => { w.copied = t; return Promise.resolve() } } : undefined,
      })
      document.execCommand = () => {
        if (m === 'fail') return false
        w.copied = String(window.getSelection())
        return true
      }
    }, mode)
  }

  for (const [name, item] of Object.entries(CASES).filter(([, c]) => c.code)) {
    test(`${name}：用鍵盤按「複製」會複製號碼並顯示已複製`, async ({ page }) => {
      const errors: string[] = []
      page.on('pageerror', (e) => errors.push(e.message))
      await stubClipboard(page, 'ok')
      await page.goto(urls[name])

      const button = page.locator('.pc-payment-info__copy')
      await expect(button).toBeVisible()
      await button.focus()
      await page.keyboard.press('Enter')

      await expect(button).toHaveText('已複製')
      await expect(page.locator('.pc-payment-info__status')).toHaveText('已複製')
      expect(await page.evaluate(() => (window as unknown as { copied: string }).copied)).toBe(item.code)
      await expect(button).toHaveText('複製', { timeout: 5_000 })
      expect(errors).toEqual([])
    })
  }

  test('非 https：改用舊式複製仍成功', async ({ page }) => {
    await stubClipboard(page, 'legacy')
    await page.goto(urls['綠界ATM'])
    await page.locator('.pc-payment-info__copy').click()
    await expect(page.locator('.pc-payment-info__copy')).toHaveText('已複製')
    expect(await page.evaluate(() => (window as unknown as { copied: string }).copied)).toBe(ACCOUNT)
  })

  test('複製失敗：選取號碼並提示手動複製，頁面不出錯', async ({ page }) => {
    const errors: string[] = []
    page.on('pageerror', (e) => errors.push(e.message))
    await stubClipboard(page, 'fail')
    await page.goto(urls['綠界ATM'])
    await page.locator('.pc-payment-info__copy').click()

    await expect(page.locator('.pc-payment-info__status')).toContainText('請手動複製')
    await expect(page.locator('.pc-payment-info__copy')).toHaveText('複製')
    expect(await page.evaluate(() => String(window.getSelection()))).toBe(ACCOUNT)
    expect(errors).toEqual([])
  })

  test('重新整理不會導向綠界', async ({ page }) => {
    const external: string[] = []
    page.on('request', (r) => { if (r.url().includes('ecpay.com.tw')) external.push(r.url()) })
    await page.goto(urls['綠界ATM'])
    await page.reload()
    await expect(page.locator('.pc-ecpay-aio-payment-info')).toContainText(ACCOUNT)
    await expect(page.locator('form[action*="ecpay.com.tw"]')).toHaveCount(0)
    expect(external).toEqual([])
  })

  for (const name of ['綠界ATM', '綠界條碼']) {
    test(`${name}：390 寬時繳費資訊不超出畫面`, async ({ page }) => {
      await page.setViewportSize({ width: 390, height: 844 })
      await page.goto(urls[name])
      const section = page.locator('.pc-payment-info')
      await expect(section).toBeVisible()
      const overflow = await section.evaluate((el) =>
        [el, ...el.querySelectorAll('*')].some((n) => n.getBoundingClientRect().right > window.innerWidth + 1),
      )
      expect(overflow).toBe(false)
    })
  }
})
