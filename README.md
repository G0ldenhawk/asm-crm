# ASM.CRM

A customized [Krayin CRM v2.2.6](UPSTREAM.md) application for lead pipelines, Russian-language sales workflows, WhatsApp conversations and [stage robots](ROBOTS.md). The web application includes the bridge, not a WhatsApp server, speech recognition service or external intake agent.

## Local installation

Use PHP 8.3, Composer 2, MySQL and Node.js 22 with npm. Start with a new, empty local database. Do not point the installer at an existing CRM.

```sh
cp .env.example .env
mkdir -p bootstrap/cache storage/framework/{cache/data,sessions,views} storage/logs storage/app/public
# Set APP_URL, database connection, timezone and locale in .env.
composer install
php artisan key:generate
php artisan krayin-crm:install
php artisan migrate
php artisan storage:link
php artisan serve --host=127.0.0.1
```

Set a unique administrator password before exposing the app. Provision users and pipelines locally; no deployment accounts, records or message history are distributed. The web root is public/. Use a disposable test database for Pest. For asset development run `npm ci && npm run build` at the root and again in packages/Webkul/Admin. The supplied public bundles capture the customized runtime UI; a rebuild can replace bundle-only localization.

## Optional integrations

Leave credentials unset for offline use. Supply WHATSAPP_API_URL, WHATSAPP_API_KEY, WHATSAPP_HOOK_HMAC_KEY and the reachable WHATSAPP_WEBHOOK_URL for a compatible WAHA service. Configure AIDOS_ASM_* in the process environment for signed intake; the key file must be outside the web root. ASM_*_ACCOUNT values for website forms are host/path without a scheme or trailing slash. Owner identity, verifier public key, dataset IDs and speech socket are tenant-specific; see config/tenant.php. Missing required settings reject the operation.

Native automation and staging are off in config/aidos_native_flow.php. Before enabling either, reconcile local pipeline/stage mappings, account fingerprint, UTC cutover, permissions, consent and duplicate protections in isolation. Historical one-off authorizations are intentionally disabled. Use a single scheduler (php artisan schedule:work) only after reviewing all scheduled commands in routes/console.php.

## Checks

Run bash tests/Architecture/secret-scan.sh and php tests/offline-gates.php. With dependencies installed, run php scripts/generate-sbom.php build/sbom.json and php scripts/check-license-policy.php build/sbom.json. See [license](LICENSE) and [notices](THIRD_PARTY_NOTICES.md).
