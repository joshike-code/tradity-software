# Traditi AI Assistant Rules (Mandatory)

**STOP — Read `LLM_EXTENSION_GUIDE.md` in full before editing or creating any file, and consult `docs/llm/*.md` (`DB_SCHEMA.md`, `BACKEND_SERVICES.md`, `API_ENDPOINTS.md`, `FRONTEND_MAP.md`, `UI_DESIGN_SYSTEM.md`) for exact tables, service methods, routes, page contexts, and selectors.**

## Hard Boundaries
1. **NEVER modify core files** — `app/distv*`, `distv*`, `app/index.html`, `index.html`, `app/backend/index.php`, `app/backend/services/*`, `app/backend/controllers/*`, `app/backend/routes/*`, `app/backend/core/*`, or `UpdateService.php`. Frontend bundles are compiled/obfuscated and core files are overwritten by software updates.
2. **ONLY place customizations in the update-safe extension layer:**
   - Frontend JavaScript: `app/custom/local.js` (using `window.TradityExt` SDK v2: `TradityExt.chat`, `TradityExt.ui`, `TradityExt.ws`, `TradityExt.trade`, `TradityExt.registerRoute`, etc.)
   - Frontend CSS: `app/custom/local.css` (or `TradityExt.chat.injectStyle` for the chat widget iframe)
   - Backend PHP (optional): `app/backend/custom/local/<slug>/backend.php` (exposed at `/app/backend/api/ext/<slug>/<action>` and `HookManager` actions/filters)
3. **UI Matching (Study Only — Never Edit Reference CSS):** Inspect `app/static/home/*` (user/login), `app/static/kyc/*` (KYC), `app/static/options-trader/*` (CFDs/Options trader), and `app/static/css/distv*/admin-style.css` (admin) to match the existing UI language, then place all custom styles in `app/custom/local.css`.
4. **Persistence:** Use `ExtStorage::get/set/delete` instead of altering core database tables.
5. **Security:** Follow all PHP security rules in `LLM_EXTENSION_GUIDE.md` (no `exec`, `shell_exec`, `system`, `eval`, `.env`/`keys.php` access, or destructive DDL SQL). Invalid or crashing local PHP extensions are auto-disabled via a `.disabled` marker file.
