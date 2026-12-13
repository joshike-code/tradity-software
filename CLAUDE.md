# Claude Code Rules for Traditi (Mandatory)

**STOP — Read `LLM_EXTENSION_GUIDE.md` completely before making any changes, and check `docs/llm/*.md` (`DB_SCHEMA.md`, `BACKEND_SERVICES.md`, `API_ENDPOINTS.md`, `FRONTEND_MAP.md`, `UI_DESIGN_SYSTEM.md`) for full project schema/API/selector context.**

- **Do NOT edit core files** (`app/distv*`, `distv*`, `app/backend/services/*`, `app/backend/controllers/*`, `app/backend/routes/*`, `app/backend/index.php`, `UpdateService.php`). They are compiled or overwritten during software updates.
- **Implement all custom features ONLY inside:**
  - `app/custom/local.js` (via `window.TradityExt` v2: `chat`, `ui`, `ws`, `trade`, `theme`, `i18n`, `registerRoute`)
  - `app/custom/local.css`
  - `app/backend/custom/local/<slug>/backend.php` (via `$extContext`, `HookManager` actions/filters, and `ExtStorage`)
- **Match existing UI (read-only CSS references):** Study `app/static/home/*` (user/login), `app/static/kyc/*` (KYC), `app/static/options-trader/*` (CFDs/Options), and `app/static/css/distv*/admin-style.css` (admin) without editing them; write custom styles in `app/custom/local.css`.
- Follow the `TradityExt` SDK and PHP security rules in `LLM_EXTENSION_GUIDE.md`.
