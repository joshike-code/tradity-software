# Traditi Extension SDK & Architecture Guide (For LLMs)

This guide defines the **only** supported contract for building custom features, UI modifications, and backend extensions on a Traditi installation.

---

## 1. Architecture Boundary (Critical Rules)

1. **Core Files Are Read-Only:**
   - The frontend (`app/distv*/bundle.js`, `distv*/bundle.js`) is compiled and obfuscated. **Never** attempt to patch `distv*/bundle.js`.
   - Core backend files (`app/backend/services/*`, `app/backend/controllers/*`, `app/backend/routes/*`, `app/backend/index.php`, `app/backend/services/UpdateService.php`) are overwritten by software updates. **Never** modify core files.
2. **Where Extensions Live:**
   - **In-App AI Builder (DB-backed):** Stored in the `extensions` table and loaded at runtime via `app/custom/extensions.js` and `app/custom/extensions.css` (and `app/backend/custom/extensions/<slug>/backend.php`).
   - **IDE / Local File Customization (Without Admin UI):**
     - Frontend JS: `app/custom/local.js` (uses `window.TradityExt`, preserved across updates, paused automatically in `?safe_mode=1`).
     - Frontend CSS: `app/custom/local.css` (preserved across updates, paused automatically in `?safe_mode=1`).
     - Backend PHP (Optional): `app/backend/custom/local/<slug>/backend.php` (auto-loaded via `HookManager` and exposed at `/app/backend/api/ext/<slug>/<action>`).
   - **Isolated Storage:** Use `ExtStorage` (`ext_storage` key-value table) instead of altering core database tables.

---

## 2. Frontend Extension Runtime (`window.TradityExt` v3.0)

`window.TradityExt` is always available before extension scripts execute.

### Core API, Events, Filters & Custom Routes

```js
// 1. Events (subscribe, once, unsubscribe, emit)
TradityExt.on('app:ready', (state) => { ... });
TradityExt.on('route:change', ({ path, slug, role, query }) => { ... });
TradityExt.on('view:mounted', ({ path, slug, role, query }) => { ... });
TradityExt.on('ws:message', (packet) => { ... });
TradityExt.on('ws:status', (status) => { ... });
TradityExt.on('crm:snapshot', (msg) => { ... });
TradityExt.on('crm:activity', (msg) => { ... });
TradityExt.on('crm:user_status', (msg) => { ... });
TradityExt.on('crm:escalation', (escalation) => { ... });
TradityExt.on('crm:chat', (msg) => { ... });
TradityExt.once('extensions:loaded', ({ count }) => { ... });
TradityExt.off('route:change', handler);

// 2. Filters (transform UI display or data before core actions execute)
TradityExt.addFilter('chat:before_send', (payload) => {
  // Modify payload.text or return { ...payload, cancel: true } to block sending
  return payload;
}, 10);

// Transfer UI display-only & validation filters (backend still enforces real balance/hook limits)
// - 'transfer:account_display': (disp, { slot, account, from, to, isSwapped }) => ({ ...disp, displayBalance, subtext, badge, maxTransferable })
// - 'transfer:validate_amount': (res, { fromAccount, toAccount }) => ({ ...res, valid, message, tone }) // tone: 'error' | 'warning' | 'info' | 'success'
// - 'transfer:confirm_display': (view, { from, to, amount, receiveAmount, currency }) => ({ ...view, fromLabel, toLabel, displayAmount, displayReceive, extraRows, note })
// - 'transfer:success_display': (view, { amount, currency, accountType }) => ({ ...view, title, displayAmount, message, extraNote })
// Call TradityExt.emit('transfer:refresh_ui') after async extension fetches to re-render Transfer balances/badges live.
//
// Portfolio Transactions slide-in filters (display/data altering):
// - 'portfolio:transactions_list': (txList, { raw }) => modifiedOrExtendedTxArray
// - 'portfolio:transaction_item_display': (item, { tx }) => ({ ...item, title, date, displayAmount, isCredit, status, subtitle, badge, hidden })
// - 'portfolio:transaction_detail_display': (detail, { tx }) => ({ ...detail, title, displayAmount, isCredit, status, reference, account, method, assetNetwork, date, extraRows, note })
// Call TradityExt.emit('portfolio:transactions_refresh') to re-render the Portfolio transactions list live.

// 3. State, Query & Navigation
const state = TradityExt.getState(); // { auth, role, permissions, user, wallet, platformName, theme, language, cfdsEnabled, optionsEnabled, route }
const query = TradityExt.getQueryParams();
TradityExt.navigate('home');
TradityExt.navigateBack();

// 4. Register Custom SPA Pages at /ext/<slug>
TradityExt.registerRoute('my-calculator', (containerEl, { slug, params, query, state, ext }) => {
  containerEl.innerHTML = `<div class="p-6 max-w-2xl mx-auto">...</div>`;
}, { title: 'Profit Calculator', requireAuth: true });
// Navigate via: TradityExt.navigate('ext/my-calculator');

// 5. Authenticated API Wrapper, Toasts, Slots & Styles
const res = await TradityExt.api('/api/ext/my-feature/status', { method: 'POST', body: { ok: true } });
TradityExt.toast('Feature saved!', 'success'); // 'success' | 'error' | 'info' | 'warning'
TradityExt.registerStyle('my-feature-css', `.my-badge { color: #10b981; }`);
TradityExt.registerSlot('dashboard-banner', (containerEl, state) => `<div class="tradity-ext-card">Welcome!</div>`);
TradityExt.isSafeMode();
```

### Extended Namespaces on `window.TradityExt`

- **`TradityExt.chat` (SupportChatWidget Bridge — pierces Shadow DOM & `<iframe>`):**
  - Methods: `open(opts)`, `close()`, `isOpen()`, `sendMessage(text, opts)`, `getState()`, `getMessages()`, `getIframeDocument()`, `getShadowRoot()`, `injectStyle(id, css)`, `registerComposerAction(id, { label, iconHtml, title, onClick })`, `addLocalMessage({ sender, message, metadata })`.
  - Events: `chat:opened`, `chat:closed`, `chat:rendered`, `chat:messages_rendered`, `chat:message_sent`, `chat:message_received`.
  - Filter: `chat:before_send`.
  ```js
  // Example: customize chat iframe style + add a quick-ticket button inside composer
  TradityExt.chat.injectStyle('custom-chat-theme', `.ep-chat-window__header { background: #0f172a !important; }`);
  TradityExt.chat.registerComposerAction('quick-quote', {
    title: 'Insert Account Summary',
    label: 'ID',
    onClick: ({ input }) => {
      const u = TradityExt.getState().user;
      if (input && u) { input.value += ` [Account: ${u.email}]`; input.focus(); }
    }
  });
  ```
- **`TradityExt.ui`:** `modal({ title, body, confirmText, cancelText, onConfirm, onCancel, onClose, variant })` (automatically uses `DashboardModal` on User Dashboard/Auth/KYC, `QuillDesktop` / `Quill` on CFDs & Options Web Trader, and `ModalDialogue` on Admin Panel; optional `variant`: `'dashboard' | 'trader-desktop' | 'trader-mobile' | 'admin'`), `closeModals()`, `startLoader()`, `stopLoader()`, `observeDom(selector, cb, { once, root })` (returns `disconnect()`), `mountOnPage(slugs, { id, target, fallbackTarget, position, tag, className, render, onUnmount })` (recommended for injecting UI into existing SPA pages — survives hard reloads and skeleton-to-loaded re-renders automatically, and removes on navigation away).
- **`TradityExt.theme`:** `get()` (`{ mode, name, main, light, dark }`), `setCssVar('--name', value)`, `setColors({ main, light, dark })`.
- **`TradityExt.i18n`:** `t(key, fallback)`, `getLanguage()`.
- **`TradityExt.ws`:** `getStatus()`, `onMessage(cb)`, `onStatusChange(cb)`, `send(payload)`, `subscribeCrm(userId = 'all')`, `sendUserActivity(page, action, details)` (V2 real-time CRM WebSocket stream), `sendUserStatus(status)` (`'online' | 'away' | 'offline'`, with `OnlineActivityService.php` remaining as the HTTP presence fallback).
- **`TradityExt.trade`:** `isCfdsEnabled()`, `isOptionsEnabled()`, `getCfdsState()` (`{ symbol, marketName, accountType, marketClosed, marginMetrics, openPositionsCount, openPositions, markets }`), `getOptionsState()` (`{ symbol, marketName, tradeMode, accountType, markets }`).
- **`TradityExt.store`:** `get(key)`, `getAll()`, `set(partial, notify)` (sensitive keys blocked), `subscribe(cb)`, `fetch(methodName, ...args)` (invokes any `stateManager.fetch*`/`refresh*`), `refreshUser()`.
- **`TradityExt.page`:** `getContext()` (`{ slug, title, category, purpose, path, query }`), `getRecentActions()`, `getCatalog()` (full `V2_PAGE_CATALOG`), `reportFriction(reason, details)`.
- **`TradityExt.format`:** `balance(amount, symbol)`, `balanceWithSign(amount, symbol)`, `date(value)`, `dateTime(value)`.
- **`TradityExt.services`:** `callApi(fnName, ...args)` (calls any non-restricted helper from `src/modules/api.js` listed in `docs/llm/FRONTEND_MAP.md`).
- **`TradityExt.nav`:** `addAdminMenuItem({ id, label, href, iconHtml, onClick })`, `addUserMenuItem({ id, label, href, iconHtml, onClick })` (auto-mounts into sidebars on navigation).
- **`TradityExt.auth`:** `isAuthenticated()`, `getRole()`, `hasPermission(perm)`.

### Complete Project Reference Maps (`docs/llm/`)
For exact table/column names, backend service signatures, REST API endpoints, frontend routes, page contexts, WebSocket packet types, and DOM selectors across the entire project, always consult:
- `docs/llm/DB_SCHEMA.md` — Every MySQL table, column type, and key.
- `docs/llm/BACKEND_SERVICES.md` — Every core/service PHP class, public method signature, and live `HookManager` hook.
- `docs/llm/API_ENDPOINTS.md` — Every backend REST endpoint, HTTP methods, auth roles/permissions, and `?action=` values.
- `docs/llm/FRONTEND_MAP.md` — Every SPA route, `V2_PAGE_CATALOG` entry, `stateManager` fetcher, WS packet type, `api.js` helper, and `data-testid`/`#id` selector.
- `docs/llm/UI_DESIGN_SYSTEM.md` — Extracted CSS variables/tokens across all 5 UI zones and modal system.

### Safe Frontend Practices
- Always scope DOM queries and injected element IDs/classes with a unique prefix (e.g., `ext-my-slug-*`).
- **Preferred way to inject widgets into existing pages:** Use `TradityExt.ui.mountOnPage(slugs, { id, target, render })` — it handles hard reloads, waits for async targets, re-mounts automatically if a page swaps from a loading skeleton to loaded content, and cleans up when leaving the page:
```js
TradityExt.ui.mountOnPage('cfds', {
  id: 'ext-my-bonus-card',
  target: 'main',
  position: 'append', // 'append' | 'prepend' | 'before' | 'after'
  className: 'mt-6',
  render: (el, { slug, state }) => {
    el.innerHTML = `<div class="rounded-2xl border border-neutral-200 bg-white p-6">...</div>`;
  }
});
```
- When using `TradityExt.on('view:mounted', ...)` / `on('route:change', ...)` / `on('app:ready', ...)` directly, late subscribers automatically receive the latest active payload on hard reloads (`{ replay: false }` opts out).
- If inserting elements manually inside `view:mounted`, always check `if (document.getElementById('ext-my-id')) return;` before appending.

---

## 3. UI Design Language, Read-Only CSS References & Page Structures

Always match the exact UI system of the page where your feature renders. **Do NOT mix Admin Bootstrap classes into User/Trading pages or vice versa.**

### Read-Only Reference Stylesheets (Study Only — NEVER Modify)
When working in an IDE, inspect these compiled/static CSS files to match colors, typography, spacing, and component classes, **never edit them**:
- **User Dashboard & Auth (Login/Register):** `app/static/home/home.main.css`, `app/static/home/login.3p4es2svjbddf.css`, `app/static/home/1qmk9e72y4r3n.css`, `app/static/home/233l4174wl293.css`
- **KYC Onboarding:** `app/static/home/home.main.css`, `app/static/kyc/quill.css`
- **CFDs & Options Web Trader:** `app/static/options-trader/core.traditi-vendor.*.main.css` and `app/static/options-trader/core.vendor~*.main.css`
- **Admin Panel:** `app/static/css/distv*/admin-style.css`, `app/static/css/distv*/admin-more-styles.css`

### Shared Tokens, Theme & Global Containers
- **Fonts:** `Inter`, `IBM Plex Sans`, `IBM Plex Mono`, `Red Hat Mono`.
- **Theme Classes:** `document.documentElement` uses `light` / `dark`; `document.body` uses `theme--light` / `theme--dark`.
- **Brand CSS Variables:** `--theme-color-main`, `--theme-color-light`, `--theme-color-dark`.
- **Root DOM Containers:** `#root` (active view), `#modal_root` (modals), `#overlay`, `#tooltip`.
- **Preloaded Globals:** `window.jQuery` (`$`), `window.bootstrap` (Bootstrap 5), `window.ApexCharts`, `window.i18next`.

---

### Zone A — User Dashboard (v2)
- **Design System:** Tailwind utilities + Quill design tokens (`--quill-primitive-colour-*`, `bg-white`, `bg-neutral-50`, `text-neutral-800`, `text-neutral-600`, `rounded-2xl`, `rounded-3xl`, `bg-slate-solid-1200`).
- **Layout Shell:**
  `<div class="min-h-dvh bg-white">` → `<div class="mx-auto max-w-[1232px] flex min-h-dvh">` → `<aside class="z-60 hidden lg:flex flex-col w-74 shrink-0 border-e border-neutral-200 bg-white h-screen sticky top-0">` + `<main class="flex-1 min-w-0 px-0 lg:px-8 ... pt-0 space-y-8 lg:pt-6">`.
- **Common Route Slugs:** `home`, `portfolio`, `cfds`, `options`, `profile`, `reports`, `deposit-usd`, `crypto-address`, `withdraw-usd`, `crypto-withdrawal`, `transfer`, `free-plan`, `basic-plan`, `premium-plan`, `vip-plan`.
- **Transfer Page Layout & Slot (`/transfer` & `/transfer-successful`):**
  - Unlike main dashboard views, `<main>` on `/transfer` is a **horizontal centered flex container** (`min-h-screen bg-white flex items-start justify-center`) wrapping a single centered `max-w-[608px]` column `[data-testid="transfer-content-ready"]`.
  - **NEVER** append or prepend banners directly into `<main>` on `/transfer` (flexbox will render them side-by-side to the left of the Transfer card!).
  - Always inject into `[data-ext-slot="transfer-banner"]` (built right above the From/To cards inside `[data-testid="transfer-content-ready"]`) using `TradityExt.ui.mountOnPage('transfer', { id: 'ext-...', target: '[data-ext-slot="transfer-banner"]', render: ... })` (with `fallbackTarget: '[data-testid="transfer-content-ready"]'`).
  - Use `transfer:account_display`, `transfer:validate_amount`, `transfer:confirm_display`, and `transfer:success_display` (plus `TradityExt.emit('transfer:refresh_ui')`) to customize displayed balances, subtext, badges, amount validation/messages, confirm modal rows/notes, and success screen messages.
- **Portfolio Transactions Slide-In (`/portfolio`):**
  - Each `.portfolio-tx-item` row carries `data-tx-id` and `data-tx-ref` plus hidden `[data-testid="portfolio-tx-id"]` and `[data-testid="portfolio-tx-ref"]` elements, and semantic `[data-testid="portfolio-tx-title"]`, `portfolio-tx-date`, `portfolio-tx-amount`, `portfolio-tx-status` nodes (detail drawer card carries `data-tx-id`, `data-tx-ref`, and hidden `portfolio-tx-detail-id`).
  - Use `portfolio:transactions_list`, `portfolio:transaction_item_display`, and `portfolio:transaction_detail_display` filters (plus `TradityExt.emit('portfolio:transactions_refresh')`) to alter or inject transaction items cleanly without DOM guesswork.
- **Sample User Dashboard Card + Quill Primary Button:**
```html
<section class="ext-my-card px-4 lg:px-0">
  <div class="rounded-2xl border border-neutral-200 bg-white p-6 shadow-sm">
    <div class="flex items-center justify-between gap-4 mb-4">
      <h2 class="text-lg font-bold text-neutral-800">Feature Title</h2>
      <span class="rounded-full bg-neutral-100 px-3 py-1 text-xs font-medium text-neutral-700">Badge</span>
    </div>
    <p class="text-sm text-neutral-600 mb-5">Clean description matching dashboard typography.</p>
    <button type="button"
      class="quill-button-2ZuB7 quill-primary-s1sM6 quill-md-hH4h3 quill-normal-zedhv quill-theme-component_button-md">
      <span class="quill-label-UJ3Zt">Primary Action</span>
    </button>
  </div>
</section>
```

---

### Zone B — Login & Auth Pages (`login`, `register`, `verify`, `new-password`)
- **Design System:** `static/home/login.*.css` + `home.main.css` + Quill inputs/buttons.
- **Layout Shell:** Split-screen `<main class="flex lg:min-h-screen">` with left marketing/feature pane and right `<div class="flex w-full flex-col lg:min-h-screen lg:w-1/2">` → `<div class="flex flex-col px-6 pb-6 lg:flex-1 lg:pb-8">` → `<div class="mx-auto flex w-full max-w-100 flex-col lg:flex-1">`.
- **Sample Auth Notice Block:**
```html
<div class="mt-4 rounded-xl border border-neutral-200 bg-neutral-50 p-4 text-sm text-neutral-700">
  <strong class="font-semibold text-neutral-800">Note:</strong> Custom auth helper text.
</div>
```

---

### Zone C — KYC Onboarding (`kyc` / `new-dashboard-kyc`)
- **Design System:** `static/home/home.main.css` + `static/kyc/quill.css`. Centered single-column onboarding flow (`personal-details`, `verify-contact`, `poi`, `poa`, `poa-manual`, `account-opening-reason`, `terms-of-use` via `?tab=`).
- **Layout Shell & Key Selectors:**
```html
<div class="min-h-dvh bg-white flex flex-col p-4">
  <div class="mx-auto flex w-full max-w-[608px] flex-1 flex-col">
    <div class="sticky top-0 z-10 bg-white pt-4 pb-3 mb-6 space-y-3">
      <!-- Top bar with [data-testid="onboarding-btn-back"], [data-testid="onboarding-btn-livechat"], [data-testid="onboarding-btn-close"] -->
      <!-- Progress bar: [data-testid="onboarding-progress-track"] > [data-testid="onboarding-progress-fill"] + [data-testid="onboarding-text-step-count"] -->
    </div>
    <!-- Active KYC tab step content -->
  </div>
</div>
```

---

### Zone D — CFDs & Options Web Trader (`cfds`, `options`, `automate`)
- **Design System:** Full-viewport terminal (`static/options-trader/core.*.main.css`) with dark/light semantic tokens (`--semantic-color-slate-solid-surface-frame-low`, `--semantic-color-slate-solid-surface-frame-mid`, `--semantic-color-slate-solid-textIcon-normal-highest`, `--semantic-color-slate-solid-border-inverse-mid`, `--color-text-primary`, `--color-surface-section`, `--core-borderRadius-400`). Has separate desktop and mobile views.
- **Layout Shell (Desktop):**
```html
<div id="app_contents" class="app-contents">
  <div data-testid="dt_themed_scrollbars" class="dc-themed-scrollbars dc-themed-scrollbars__autohide">
    <div class="app-shell">
      <!-- Left icon sidebar ([data-testid="dt_sidebar_language"], settings, etc.) + .dc-flyout drawers -->
      <div class="app-shell__main-content">
        <div class="trade">
          <!-- TradeHeader (.account-header__container, #account-header-id-badge) -->
          <div class="trade__grid">
            <div class="trade__chart-tooltip">
              <section class="trade__chart trade__chart--with-borderRadius">
                <div id="trade" class="smartcharts smartcharts-main">...</div>
              </section>
              <!-- BottomPositionsPanel + BalanceBar -->
            </div>
            <div class="trade__parameter" id="trade-parameter-root">
              <div class="trade-params" id="trade-params-container">
                <div class="trade-params__content" id="trade-params-main-content">...</div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
```
- **Styling Tip:** Use CSS variables (`var(--semantic-color-slate-solid-surface-frame-low)`, `var(--semantic-color-slate-solid-textIcon-normal-highest)`) so injected widgets adapt cleanly between dark and light trader themes.

---

### Zone E — Admin Panel (`admin-home`, `lists`, `settings`, `crm-dashboard`, `add-feature`, etc.)
- **Design System:** Bootstrap 5 + DexignZone template (`static/css/distv*/admin-style.css` + `admin-more-styles.css`).
- **Layout Shell & Sample Admin Card:**
```html
<div class="page-wraper">
  <header class="header"><div class="main-bar"><div class="container"><div class="header-content">
    <div class="left-content">...</div><div class="right-content">...</div>
  </div></div></div></header>
  <div class="page-content bottom-content">
    <div class="sidebar style-2 show"><ul class="nav navbar-nav">...</ul></div>
    <div class="container mt-4">
      <div class="row g-4">
        <div class="col-12 col-md-6">
          <div class="card shadow-sm">
            <div class="card-header"><strong>Admin Widget</strong></div>
            <div class="card-body">
              <p class="text-muted mb-3">Uses Bootstrap 5 grid, cards, and form controls.</p>
              <button type="button" class="btn btn-primary btn-sm">Save</button>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>
```
- **Common Admin Route Slugs:** `admin-home`, `lists`, `users`, `user-details`, `accounts`, `trades`, `cfds-markets`, `cfds-positions`, `options-markets`, `pending-deposits`, `pending-withdrawals`, `payments`, `settings`, `platform-settings`, `crm-dashboard`, `add-feature`.
- **Important Admin CSS Note:** Never use Bootstrap's `.alert` class for inline banners inside Admin pages (`admin-more-styles.css` reserves `.alert` for hidden floating toast animations with `opacity: 0`). Use custom scoped notice classes instead.

---

## 4. Backend Extension SDK (Optional PHP)

Only include `backend_php` if the feature needs server-side logic, persistence, webhooks, or custom API endpoints.

### Custom Endpoint Dispatch (`/api/ext/<slug>/<action>`)

> **CRITICAL — Boot vs. Endpoint Execution:** `backend.php` is included on **every API request** during boot (when `$extContext` is **NOT** set) so `HookManager::addAction` / `addFilter` hooks can register, and is executed again when `/api/ext/<slug>/<action>` is requested (when `$extContext` **IS** set).
> **NEVER** write `if (!isset($extContext)) { Response::error('Direct access not allowed', 403); }` or call `Response::*`, `exit`, or `die` outside `if (isset($extContext)) { ... }` — doing so terminates all platform API requests with 403/500 and triggers auto-disable.

When a frontend calls `TradityExt.api('/api/ext/<slug>/<action>')`, the backend executes `backend.php` and provides `$extContext`:

```php
<?php
// $extContext is available when invoked via /api/ext/<slug>/<action>:
// [
//   'slug'    => string,        // Extension slug
//   'action'  => string,        // URL action segment
//   'method'  => string,        // HTTP method (GET, POST, PUT, DELETE)
//   'input'   => array,         // Decoded JSON body
//   'query'   => array,         // $_GET params
//   'user'    => object|null,   // Authenticated JWT user (user_id, role, email) or null
//   'storage' => ExtStorage::class
// ]

if (isset($extContext)) {
    $slug = $extContext['slug'];
    $action = $extContext['action'];

    if ($action === 'ping') {
        Response::success(['status' => 'ok', 'slug' => $slug]);
    }

    if ($action === 'save_note') {
        if (!$extContext['user']) {
            Response::error('Unauthorized', 401);
        }
        $note = trim((string)($extContext['input']['note'] ?? ''));
        ExtStorage::set($slug, 'note_' . (int)$extContext['user']->user_id, $note);
        Response::success(['saved' => true]);
    }

    Response::error('Unknown action', 404);
}
```

### Lifecycle Hooks (`HookManager`)
Extensions loaded on backend boot can register actions or filters:
```php
<?php
HookManager::addAction('chat.message.after_saved', function (array $msg) {
    // React to saved chat messages (e.g. forward to webhook)
}, 10, 'my-slug');

HookManager::addFilter('ai.chat.system_prompt', function (string $prompt, array $options) {
    return $prompt . "\nAlways mention our 24/7 VIP desk for verified accounts.";
}, 10, 'my-slug');
```
**Available Actions (`HookManager::addAction`):**
- Boot: `ext.init`
- Auth: `user.login.after` (`user_id, email, role, method`), `user.register.after` (`user_id, email, country, referred_by`)
- Wallet, Deposits, Transfers & Withdrawals: `wallet.credited`, `wallet.debited`, `deposit.created`, `deposit.status_updated`, `transfer.executed`, `payment.recorded`, `withdraw.created`, `withdraw.approved`, `withdraw.declined`
- Plans & Options Automation: `plan.activated`, `plan.topped_up`, `plan.withdrawn`, `plan.expired`, `plan.updated`, `options.automation.started`, `options.automation.resumed`, `options.automation.paused`, `options.automation.stopped`, `options.automation.topup_recalculated`
- Trading: `cfds.order.placed`, `cfds.position.closed`, `options.contract.bought`, `options.contract.settled`
- Mail & Notifications: `mail.after_send`, `mail.send_failed`, `notification.sent`
- CRM, Activity, Presence & Support Chat: `user.activity.logged`, `user.online_status.changed`, `crm.note.added`, `crm.note.deleted`, `crm.suggestion.created`, `crm.suggestion.activated`, `crm.suggestion.dismissed`, `crm.suggestion.cancelled`, `chat.message.after_saved` (`$payload`), `chat.escalation.created` (`$payload, $transcript`), `chat.escalation.claimed`, `chat.escalation.resolved`, `chat.admin.joined`, `chat.session.ended`, `chat.session.user_closed`, `chat.guest.details_saved`, `chat.feedback.saved`

**Available Filters (`HookManager::addFilter`):**
- Validation / Gating (return `['allowed' => false, 'message' => 'Reason', 'code' => 400]` to block): `transfer.before_execute`, `withdraw.before_create`, `cfds.order.before_place`
- Plans & Automation: `plan.cfd_limits`, `options.automation.plan_max_stake`
- Mail & Notifications: `mail.before_send` (`to, subject, body, use_template, cancel`), `mail.template_replacements` (`array $replacements, array $meta`), `notification.before_send` (`user_id, type, title, message, send_email, cta, cta_link, cancel`)
- AI & Support Chat: `ai.chat.system_prompt` (`string $systemPrompt, array $options`), `chat.message.before_send` (`array ['message', 'metadata', 'sender', 'user_id', 'persona_id', 'session_id']`), `chat.andy.context` (`array $userCtx, int $userId, int $sessionId, string $currentPage`), `chat.andy.reply` (`array $ai, int $userId, int $sessionId, string $message, array $userCtx`)

### Isolated Persistence (`ExtStorage`)
```php
ExtStorage::get($slug, 'settings', ['enabled' => true]);
ExtStorage::set($slug, 'settings', ['enabled' => false]);
ExtStorage::delete($slug, 'settings');
ExtStorage::all($slug); // returns associative array of all keys for this extension
```

### Database Access (Read-Only Core Queries)
If reading core tables via `Database::getConnection()`, always use **prepared statements** (`$conn->prepare(...)`) and **never** run `DROP`, `TRUNCATE`, `ALTER`, or modify core schema.

### Strict PHP Security Rules (Enforced by Static Validator)
The following are **blocked** and will fail validation:
- Process/shell execution: `exec`, `shell_exec`, `system`, `passthru`, `proc_open`, `popen`, `pcntl_exec`, backticks (`` ` ``)
- Dynamic code execution: `eval`, `assert`, `create_function`
- System/env tampering: `dl`, `ini_set`, `putenv`, `apache_setenv`, `chmod`, `chown`, `symlink`, `link`
- Accessing sensitive paths: `.env`, `keys.php`, `UpdateService.php`, `AuthMiddleware.php`, or `../..` directory traversal
- Destructive / schema-altering SQL & unsafe writes: `DROP TABLE/DATABASE/INDEX/VIEW`, `TRUNCATE TABLE`, `ALTER TABLE/DATABASE`, `CREATE TABLE/DATABASE/TRIGGER/EVENT/PROCEDURE/FUNCTION`, `RENAME TABLE`, `GRANT`/`REVOKE`, unfiltered `UPDATE`/`DELETE` queries without a `WHERE` clause, and direct writes to `extensions` or `extension_versions` tables.

---

## 5. IDE / Local File Customization (Without Admin UI)

When customizing this installation directly from an AI IDE (Cursor, VS Code, Claude Code, Antigravity, Windsurf):

1. **Frontend Customizations:**
   - Edit `app/custom/local.js` using `window.TradityExt` (`TradityExt.on('view:mounted', ...)`, `TradityExt.api(...)`, `TradityExt.toast(...)`).
   - Edit `app/custom/local.css` for custom styles.
   - Do **not** edit `app/custom/extensions.js` or `app/distv*/bundle.js`.
2. **Backend Customizations (Optional PHP):**
   - Create `app/backend/custom/local/<slug>/backend.php` (where `<slug>` is lowercase `a-z`, `0-9`, `-`, `_`).
   - It is automatically loaded by `HookManager` on boot and exposed at `/app/backend/api/ext/<slug>/<action>` with `$extContext` and `ExtStorage`.
   - Before loading, `ExtensionValidator::validatePhp()` checks syntax and security rules. If validation fails or a runtime/fatal error occurs, a `.disabled` marker file (`app/backend/custom/local/<slug>/.disabled`) is created automatically so the core app stays online. Fix the error and delete `.disabled` to re-enable.
3. **Update Safety & Recovery:**
   - All files inside `app/custom/` and `app/backend/custom/` are excluded from core update ZIPs.
   - Append `?safe_mode=1` to any URL to pause both DB-backed and local extensions immediately.

---

## 6. Required JSON Output Format (For In-App AI Generation)

When generating or updating a feature, return a **single valid JSON object** with these exact keys:

```json
{
  "name": "Human-readable feature title",
  "slug": "lowercase-kebab-slug",
  "description": "Short 1-2 sentence summary of what the feature does",
  "frontend_js": "// Vanilla JS using window.TradityExt (or empty string)",
  "style_css": "/* Scoped CSS (or empty string) */",
  "backend_php": "<?php\n// Optional PHP for /api/ext/<slug>/<action> or HookManager (or empty string)",
  "notes": "Brief usage/testing notes for the site owner"
}
```
