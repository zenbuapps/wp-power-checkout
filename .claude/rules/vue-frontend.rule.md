---
globs:
  - "js/src/**/*.ts"
  - "js/src/**/*.vue"
---

# Vue 3 Frontend Rules

## Architecture: 4 App Instances from 1 Bundle

Entry point `js/src/index.ts` creates four independent instances:

1. **Settings SPA** -- mounted on `#power-checkout-wc-setting-app` (injected into WC `#mainform`)
   - Full router + Element Plus + TanStack Vue Query
   - Memory history never scrolls by itself: `router.afterEach` (skips the initial `START_LOCATION`) calls `utils/settings-scroll.ts` `scrollSettingsAppToTop()` so list ↔ settings / left-menu navigation brings the app top back under the fixed WP admin bar + WC「設定」header (issue #103; only scrolls up, never down; pure logic in `pnpm test:js`)
   - Only mounts on its own tab (`page=wc-settings&tab=power_checkout_wc_settings`, guard `utils/settings-mount.ts`, covered by `pnpm test:js`). The bundle also loads on other admin pages and every WC settings tab shares `#mainform`, so never strip `#mainform` / `.submit` elsewhere (issue #67: removed the「儲存設定」button on all WC / woomp tabs)

2. **RefundDialog** -- `MountRefundDialog()` from `external/RefundDialog/`
   - Mounts on order detail pages
   - Standalone mini-app for gateway refund actions

   - Auto-refund button follows `GET refund/state` (NewebPay / ECPay AIO / ECPG / PAYUNi UNi Embed credit: 取消授權 / 取消請款並取消授權 / 退款 / disabled with reason; ECPay「要關帳」= `cancel_close_or_refund`, shown as 退款 with partial allowed); `null` / `unknown` keeps「自動退款」

   - Refund requests can take over a minute (PayNow waits up to 60 s): both this dialog and WooCommerce's own refund area (`RefundState`) show a waiting hint, and when the connection breaks they say「結果不明」and only offer to reload the order page, never「退款失敗」. Texts and the client timeout live in `utils/refund-result.ts` (`pnpm test:js`)

2b. **RefundState** -- `MountRefundState()` from `external/RefundState/`
   - Plain TS on order detail pages: on the WC「退款」button click (capture-phase listener; WC returns false) fetches `refund/state` and relabels / disables `button.do-api-refund` (keeps WC's `.wc-order-refund-amount` span), checks `#refund_amount` (full-only modes / max) via `utils/refund-state.ts`

3. **InvoiceApp** -- `MountInvoiceApp()` from `external/InvoiceApp/`
   - Mounts on order detail pages (admin MetaBox) AND checkout page (frontend invoice form)
   - Renders on multiple DOM elements identified by `render_ids` from PHP

4. **EcpgPayment** -- `MountEcpgPayment()` from `external/EcpgPayment/`
   - Mounts on order-received page for ECPay ECPG embedded payment
   - Loads ECPay JS SDK, renders card form (`#ECPayPayment`), sends PayToken to `ecpg/create-payment`, handles 3DS redirect
   - Not a Vue app — plain TypeScript module called from `index.ts`

5. **PayuniUniEmbed** -- `MountPayuniUniEmbed()` from `external/PayuniUniEmbed/`
   - Mounts on order-received page for PAYUNi UNi Embed V3 embedded payment
   - Fetches SDK token, renders PAYUNi iframe, sends buyer credential to `uni-embed/create-payment`, handles 3DS redirect
   - Not a Vue app — plain TypeScript module called from `index.ts`

6. **ShoplineEmbedded** -- `MountShoplineEmbedded()` from `external/ShoplineEmbedded/`
   - Mounts on order-received page for SLP embedded payment (`shopline_payment_embedded`); guards itself on `SLP_EMBEDDED_DATA` (`window.power_checkout_slp_embedded_data`, read via `utils/env.ts`) so it is a no-op elsewhere
   - Loads the official SDK (`window.ShoplinePayments`), POSTs `/pay/{order_id}/dispatch` (init → SDK `createPayment()` → confirm → `payment.pay(nextAction)`); `awaiting_confirmation=yes` means a trade is already in flight → do not render the cashier (double-charge guard)
   - Plain TypeScript module (types in `external/ShoplineEmbedded/types.ts`)

### Shared embedded payment panel (`external/EmbeddedPayment/`)

`EcpgPayment` / `PayuniUniEmbed` / `PaynowPayment` / `ShoplineEmbedded` all render inside one `EmbeddedPaymentPanel` (≤ 600px section placed at the very top of the order-received content; block themes: before the order-confirmation status block; login / verify-email pages have no `.woocommerce-order`, so it goes into the wrapper of WooCommerce's notice / form). It owns the title / unpaid hint / amount, the submit button, the fixed「付款已送出」message (fields and button removed, no second submit) and the fixed load-failure message with「重新載入」. Texts come from PHP `Payment/Shared/Helpers/EmbeddedPaymentPanel::get_texts()` (localized as `panel`), never hardcoded in TS. The amount is order data: it is localized separately (`localize_amount()`, `EMBEDDED_PAYMENT_AMOUNT`) on `woocommerce_before_thankyou` / `woocommerce_thankyou`, which WooCommerce only fires when the visitor may view the order (login / email verification done), so it is absent from the page otherwise. Put any other order data for the panel there too, never in `panel`.

- Put the SDK container into the panel with `panel.container(id)` **before** the SDK initialises; moving an iframe later reloads it. Keep the SDK / button ids and the `el-button el-button--primary` classes (themes may target them)
- SDK load / init failures → `panel.showLoadError()`, not `ElMessage`; submit failures → `ElMessage` + `panel.setLoading(false)`
- `showSent()` / `showLoadError()` scroll the panel into view only when the title or message is not actually visible (`elementFromPoint`, so a theme's fixed header counts as hidden); `showSent()` also moves focus to the message for screen readers
- Payment sent but result unknown → `showUnconfirmed(text, withReload)` (title「付款確認中」, no submit button), never `showLoadError()` / a failure text; used by all four gateways (`panel.unconfirmed`). A 5xx or a failed fetch counts as unknown; SDK errors are classified in `utils/embedded-payment.ts`
- The panel is only for an order that can still be paid here: after an ATM / CVS code is issued PHP does not localize the data and `PaymentInfoView::render_pending_notice()` lists the code instead (ECPG: sub-method in `_pc_ecpay_ecpg_payment`; PayNow: intent queried on order-received). PayNow `awaiting_confirmation=yes` → `showWaiting()`
- CSS lives in `external/EmbeddedPayment/style.css`, every rule scoped under `.pc-embedded-payment`

## Composition API Only

```vue
<script setup lang="ts">
// CORRECT: Composition API with script setup
import { ref, computed } from 'vue'
</script>

<!-- NEVER use Options API -->
```

## Import Paths

Always use `@/` alias (resolves to `js/src/`). Never use relative paths:

```typescript
// CORRECT
import { API_URL } from '@/utils/env'
import apiClient from '@/api/index'

// WRONG
import { API_URL } from '../../utils/env'
```

## Environment Access

Access PHP-bridged data through `utils/env.ts` only. Never read `window` directly:

```typescript
// CORRECT
import { NONCE, API_URL, SITE_URL } from '@/utils/env'

// WRONG
const nonce = window.power_checkout_data.env.NONCE
```

Available env values: `SITE_URL`, `API_URL`, `CURRENT_USER_ID`, `CURRENT_POST_ID`, `PERMALINK`, `APP_NAME`, `KEBAB`, `SNAKE`, `NONCE`, `APP1_SELECTOR`

## URLs the merchant pastes elsewhere

Webhook / notify URLs shown on settings pages use `components/CopyableUrl.vue` (readonly monospace input + 「複製」 button, description in the default slot below; `utils/clipboard.ts` falls back to `execCommand('copy')` on non-https admins). Do not print them in `<code>`. The URL must be visible while the provider is disabled: `GET /settings/{id}` adds `track_push_url` (sf_express) / default `notify_url` (payuni_logistics) to the disabled-provider response without writing `wp_options` (issue #138).

## API Client

Use the centralized `apiClient` from `@/api/index.ts`:

- Base URL: `{API_URL}/power-checkout/v1/`
- Auto-attaches `X-WP-Nonce` header
- Response interceptor auto-shows `ElNotification` for non-GET success responses
- Error interceptor handles 403 (session expired) with reload prompt
- **Do NOT manually trigger `ElNotification`** for API responses -- the interceptor handles it

## TanStack Vue Query Defaults

Configured in `index.ts` QueryClient:

```typescript
queries: {
    staleTime: 15 * 60 * 1000,    // 15 min
    gcTime: 15 * 60 * 1000,       // 15 min cache
    retry: 0,                      // No retry
    refetchOnWindowFocus: false,   // No auto-refetch
}
mutations: { retry: 0 }
```

## Element Plus Only

- UI library: Element Plus (`element-plus`) + `@element-plus/icons-vue`
- Do NOT use Ant Design, Vuetify, or any other UI library in Vue code
- Import Element Plus components as needed (auto-import via `app.use(ElementPlus)`)

## Router

Memory mode router (`createMemoryHistory`):

```
/payments                               → Payments list
/payments/shopline_payment_redirect     → SLP settings
/payments/ecpay_aio                     → ECPay AIO settings
/payments/ecpay_ecpg                    → ECPay ECPG settings
/payments/payuni_upp                    → PAYUNi UPP settings (js/src/pages/Payments/PayuniUpp/index.vue)
/payments/payuni_uni_embed              → PAYUNi UNi Embed settings (js/src/pages/Payments/PayuniUniEmbed/index.vue)
/payments/paynow                        → PayNow settings (js/src/pages/Payments/Paynow/index.vue)
/payments/shopline_payment_embedded     → SLP Embedded settings (js/src/pages/Payments/ShoplineEmbedded/index.vue)
/payments/tcat_pay                      → 黑貓PAY settings (js/src/pages/Payments/TcatPay/index.vue)
/payments/linepay                       → LINE Pay direct settings (js/src/pages/Payments/Linepay/index.vue)
/payments/payuni_subscription           → PAYUNi 定期定額 settings (js/src/pages/Payments/PayuniSubscription/index.vue)
/logistics                              → Logistics list (js/src/pages/Logistics/index.vue)
/logistics/ecpay_logistics              → ECPay Logistics settings (js/src/pages/Logistics/Ecpay/index.vue)
/logistics/paynow_logistics             → PayNow Logistics settings (js/src/pages/Logistics/Paynow/index.vue)
/logistics/tcat_logistics               → 黑貓宅急便 settings (js/src/pages/Logistics/Tcat/index.vue; 測試連線 button)
/logistics/hct_logistics                → 新竹物流 settings (js/src/pages/Logistics/Hct/index.vue; waybill range + remaining count, 測試連線)
/logistics/sf_express                   → 順豐 settings (js/src/pages/Logistics/SfExpress/index.vue; 測試連線, push URL, TW→TW warning)
/logistics/kerrytj_logistics            → 嘉里大榮 settings (js/src/pages/Logistics/Kerrytj/index.vue; ambient/cold ranges, 測試連線)
/invoices                               → Invoice list
/invoices/amego                         → Amego settings
/invoices/ecpay                         → ECPay Invoice settings
/invoices/ezpay                         → ezPay Invoice settings (js/src/pages/Invoices/Ezpay/index.vue)
/invoices/paynow_invoice                → PayNow Invoice settings (js/src/pages/Invoices/Paynow/index.vue)
/invoices/tax                           → 商品課稅別 (js/src/pages/Invoices/Tax/index.vue; not in ROUTER_MAPPER, entry button on /invoices)
/checkout                               → 結帳強化設定 (js/src/pages/Checkout/index.vue)
```

`ROUTER_MAPPER` in `router/index.ts` maps provider IDs to routes.

Settings pages carry `meta.title` (provider name). `App.vue` shows it as the page heading (placed after each page's「← 回《…》」link via flex `order`) and adds `.pc-settings-page`, whose shared CSS makes the form's **last** `el-form-item` (the 儲存 button) `position: sticky; bottom: 0` (issue #83). List pages have no `meta.title` and are untouched. New settings pages: add `meta.title` and keep 儲存 as the last `el-form-item` of the single root `el-form`.

The heading row also carries the enable switch (issue #136): `App.vue` resolves the provider id from the route via `ROUTER_MAPPER` (`resolveStatusProviderId()`; `checkout_enhancement` has none) and renders `components/ProviderStatusSwitch.vue`, shared with `Card.vue`. The switch keeps no state of its own — it shows `enabled` from the `['settings']` list cache (`utils/provider-status.ts`). Toggling must **never refetch the open `['settings', id]` query**: the page's `watch(data)` merges the response into the form and would wipe unsaved input, so details are only marked stale (`refetchType: 'none'`) and removed when the page is left. Save and toggle share the mutation `scope: { id: 'settings' }` (sent one after another; the backend rewrites the whole option); long-running pings use their own scope.

## Error Messages by Domain

`utils/error-code.ts` maps the normalized `error_code` to friendly text. The default table is payment/invoice wording (e.g. AUTH →「金流 / 發票憑證錯誤」); requests whose path is under `logistics/…` use the **logistics** table (`ERROR_DOMAIN.LOGISTICS`: AUTH →「物流憑證錯誤，請檢查帳號密碼」, NETWORK →「連線逾時」; codes not in it fall back to the backend `message`, which is already specific). Add new domain wording by extending `DOMAIN_ERROR_CODE_MESSAGE`, not by hardcoding text in pages. Provider-side failures reach the UI as HTTP **424** with `error_code` / `raw_code` / `message` (never 5xx, so CDN pages cannot swallow the message). The pure logic is covered by `pnpm test:js` (`tests/js/error-code.test.ts`).

## Provider Capability Gating

`GET /settings` returns `data.provider_meta.{payments,logistics}` (capability meta per provider) intended for hiding unsupported buttons (refund / capture / void / print / return) instead of letting the backend answer 501. **Not consumed by any Vue page yet** (no `provider_meta` reference in `js/src`); new pages that expose such buttons should read it from the settings query.

## Type Declarations

- Global types: `js/src/types/global.d.ts` (declares `window.power_checkout_data` etc.)
- Shared types: `js/src/types/index.ts`
- Page-specific types: `js/src/pages/{Domain}/{Provider}/Shared/types.ts`
- Page-specific enums: `js/src/pages/{Domain}/{Provider}/Shared/enums.ts`

## Build

- Vite dev server: port 5182
- Output: `js/dist/index-{hash}.js` + `js/dist/index-{hash}.css` + chunks `js/dist/assets/*-{hash}.js` + `js/dist/manifest.json`
- Single entry point: `js/src/index.ts`
- File names always carry a content hash (hosts may ignore `?ver=` and cache static files for a year); PHP resolves them through `Shared\Utils\ViteAsset` (reads `manifest.json`) — never hardcode `js/dist/index.js`
- `base: './'` for build (chunk preloads relative to the entry, not the site root)
- Settings card gear: route resolution in `utils/settings-route.ts` (pure logic, `pnpm test:js`); missing route →「外掛已更新，請重新整理頁面（Ctrl+Shift+R）」
