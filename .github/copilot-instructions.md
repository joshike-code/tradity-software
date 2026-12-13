# GitHub Copilot Instructions for Traditi

**STOP — Read `LLM_EXTENSION_GUIDE.md` in the repository root completely before suggesting or applying any code changes, and use `docs/llm/*.md` (`DB_SCHEMA.md`, `BACKEND_SERVICES.md`, `API_ENDPOINTS.md`, `FRONTEND_MAP.md`, `UI_DESIGN_SYSTEM.md`) for exact database, service, API, and frontend context.**

## Rules
1. **Never edit core files** (`app/distv*`, `distv*`, `app/backend/services/*`, `app/backend/controllers/*`, `app/backend/routes/*`, `app/backend/index.php`, `UpdateService.php`). Frontend bundles are compiled/obfuscated and core PHP files are overwritten by software updates.
2. **Only implement customizations in update-safe extension files:**
   - Frontend JS: `app/custom/local.js` using the `window.TradityExt` v2 SDK (`chat`, `ui`, `ws`, `trade`, `theme`, `i18n`, `registerRoute`).
   - Frontend CSS: `app/custom/local.css`.
   - Backend PHP (optional): `app/backend/custom/local/<slug>/backend.php` using `$extContext`, `HookManager` actions/filters, and `ExtStorage`.
3. Study (never edit) `app/static/home/*`, `app/static/kyc/*`, `app/static/options-trader/*`, and `app/static/css/distv*/admin-style.css` to match existing UI conventions, placing custom styles only in `app/custom/local.css`.
4. Obey all PHP validator rules in `LLM_EXTENSION_GUIDE.md` (no shell execution, `eval`, `.env`/`keys.php` access, or `DROP/TRUNCATE/ALTER TABLE`).
