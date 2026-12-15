# Changelog

Notable changes to Turbo Tenant, newest first. Format based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/).
The project has no release tags; history is grouped by month from the git log on branch `refactoring` (93 commits, 2025-11-10 to 2026-10-28). `Unreleased` describes work present in the working tree but not yet committed.

## [Unreleased]

### Fixed
- Product page (and the options popup) refused «أضف إلى السلة» with `This product is not sold by weight.` for a product that still had a weight option attached after «البيع بالوزن» was turned off: the page sent the first weight value anyway. It now sends a weight value only for products sold by weight.
- The POS could not cancel a delivery order that was already out for delivery: the website answered `409 Disallowed status transition from out_for_delivery to cancelled`, so the order stayed open on the website. `out_for_delivery → cancelled` is now allowed ([docs](docs/dev/pos-website-link.md)).
- Store logo in the header and footer showed zoomed in and cropped on iPhone Safari: the size classes sat on the image wrapper while the `<img>` kept `w-full h-full object-cover`, so WebKit stretched the wrapper to the logo's file width and cropped it. `ImageWithFallback` takes a new `imgClassName`; the logo now sizes the `<img>` itself (`h-12`, footer `h-10`, at most 10rem wide, `object-contain`) on a transparent background.
- `/api/catalog-products/sections` returned 500 in stores with a «الأكثر مبيعًا» section: the best sellers source cached through the tenant cache, which needs tags that the production `database` cache store lacks. It no longer caches ([docs](docs/dev/features/catalog.md)).

### Added
- One branch grid for POS links in every form: the product tab, the size (variant) modal, the add-on item and the combo package now share «الربط مع نقطة البيع» (a «كل الفروع» row plus one row per active branch, each branch listing the items of its own POS, with manual entry when a POS is unreachable). New setting **فرع مصدر المنتجات** (`products_source_branch_id`) replaces the products repository link and key for import, price sync and the grid (the old fields keep working until a branch is chosen); a tenant migration picks the branch automatically when the old link equals exactly one branch's link. New extension tag `catalog.product-variant.form`; needs `php artisan tenants:plugin:migrate --plugin=pos-integration --force` ([docs](docs/dev/features/pos-integration.md)).
- Automatic storefront sections: a section's «طريقة اختيار المنتجات» can be «الأكثر مبيعًا» (units sold in the last 90 days, else all time), «خصومات» (products with a price after discount or a product offer valid now, biggest first, offer label shown as the card badge) or «وصل حديثًا», instead of picking products by hand. Any section with no active products is hidden on the storefront. New extension tag `catalog.section-sources`; new column `sections.type`, needs `php artisan tenants:plugin:migrate --force` ([docs](docs/dev/features/catalog.md)).
- Product offers (new plugin `product-offers`) and a per-product minimum order quantity: offer rules per product (percentage or fixed discount, optional start/end date-time, optional minimum quantity tier; the biggest discount wins, no stacking) apply automatically in the cart and checkout and show on the product page; `products.min_order_quantity` is enforced when adding, changing and placing an order. Offer discounts are stored on the order items (`order_items.offer_discount`, `offer_label`) and added to the `discount` sent to the POS. New extension tag `cart-engine.price-adjusters`. Needs `php artisan tenants:plugin:migrate --force` ([docs](docs/dev/features/product-offers.md)).
- Stuck POS order email alert: `pos:alert-stuck-orders` runs every 5 minutes and emails the platform owner (`POS_STUCK_ALERT_EMAIL`) one Arabic digest of website orders, across all stores, that have not reached their branch POS 30 minutes after being placed; each order is reported once (central `pos_stuck_order_alerts` table, needs `php artisan migrate --force`) ([operations](docs/dev/ops/operations.md#stuck-pos-order-email-alert)).
- Production deploy script `deploy.sh`: pulls the branch, restores the `tenant-storage` symlinks, runs composer, a frontend build only when frontend files changed, the three migration scopes, caches and `queue:restart`, keeps files writable by the web user, and warns when the scheduler cron is missing or `APP_DEBUG` is on. `bootstrap/cache/packages.php` and `services.php` are no longer tracked in git ([docs](docs/dev/ops/production-server.md#after-every-git-pull-on-production)).
- Lost Paymob webhook recovery: added `PaymobService::inquire(Order $order)` using Paymob's Retrieve Intention endpoint (`GET /v1/intention/element/{publicKey}/{clientSecret}/`, storing `client_secret` and intention metadata in `orders.payment_data`), shared `PaymentWebhookService::applyInquiry()` / `PaymentInquiryService` idempotent transition path recording `event_type = 'INQUIRY'` in `payment_events` and `confirmation_source = 'inquiry'`, scheduled `payments:reconcile` command every 5 minutes for pending online orders aged 10 minutes–48 hours (per active tenant, 25/run cap, 5-minute per-order cooldown), synchronous callback inquiry on `PaymentCallbackService::handleCallback()`, and Filament `ViewOrder` header action **«تحقق من الدفع»** contributed cleanly via `OrderViewHeaderActionContributor` ([docs](docs/dev/integrations/paymob.md), [payments](docs/dev/features/payments.md)).
- POS returns reach the website (`POST /api/order-return`): a full return makes the order «مرتجع» with payment «مسترجع»; a partial return keeps it «مكتمل» and records the returned lines and amount («مسترد جزئياً»). Edits the cashier makes to an accepted cash order (`POST /api/order-update`) update the website totals. The admin order page lists them under «تغييرات نقطة البيع» ([docs](docs/dev/features/pos-integration.md)).
- Catalog push from the products-source POS (`POST /api/pos-catalog`): a POS price or on/off change updates every linked website product; a website discount is kept ([docs](docs/dev/features/pos-integration.md)).
- «فرق سعر بين الموقع ونقطة البيع» alert on the POS price sync page when website and POS prices differ.
- Products with no POS link are blocked from the cart and from checkout once the store maps products to the POS, with a dashboard widget «منتجات غير مربوطة بنقطة البيع» ([docs](docs/dev/features/pos-integration.md)).
- Shared docs theme check: `scripts/docs-theme.sh` (verify / lock / pull) and `docs/.vitepress/theme.lock` keep the theme identical across the POS, website and platform docs; `docs-check.sh` fails when they differ. The style guide explains how to run the three sites together.
- POS 24-hour delayed retries for unreachable branch POS systems (`PosRetrySchedule`, `1h, 2h, 4h, 8h, 9h` after each 5-attempt quick round), including idempotent replay of `PosDeliveryOutcomeUnknown` (connection errors and POS 5xx) with the stable order `idempotencyKey`, new `PosIntegration` tenant migration adding `long_retry_round` and `unreachable_since` to `order_pos_deliveries`, and Filament delivery progress («إعادة المحاولة المؤجلة X من 5») plus immediate «إعادة الإرسال الآن» action while waiting ([docs](docs/dev/features/pos-integration.md)).
- Shared VitePress docs theme and six-section layout (`start/`, `guide/`, `admin/`, `integrations/`, `dev/`, `dev/ops/`): Arabic store admin guide as the default `/` locale with generated glossary (`docs/start/glossary.md`) and Arabic integration how-to pages (`docs/integrations/`), English developer handbook under `docs/dev/`, `DOCS_PUBLIC=1` public-only build mode, client-side redirects for legacy `/ar/` and English URLs, shared `docs/dev/style-guide.md`, and updated `scripts/docs-check.sh` dialect/build checks.
- Production web server page: nginx vhost for tenant images (host → tenant `map` for custom domains, `disable_symlinks off;` on the image locations), the 2026-11-21 image 404 incident, and a checklist to run after every `git pull` on production ([docs](docs/dev/ops/production-server.md)).
- Documentation website (VitePress, `docs/`): the technical handbook in English (`docs/dev/`) plus the Arabic store admin guide (right-to-left) covering setup, catalog, sizes, add-ons, weight options, packages, branches and delivery areas, orders, POS connection, payments, coupons, content, notifications, Meta and FAQ. New technical pages: [Connecting a POS to the website](docs/dev/pos-website-link.md) and [Queue, workers and scheduler](docs/dev/ops/queue-and-workers.md) ([development guide](docs/dev/development.md#documentation)).
- Developer handbook in `docs/dev/` with a page per feature, integration guides (`docs/dev/integrations/`), [security overview](docs/dev/security.md), [themes and test IDs](docs/dev/themes.md), deployment and operations guides, and this reconstructed changelog ([docs](docs/dev/index.md)).
- Repository docs cleanup: consolidated root and `.github/docs/` Markdown files into `docs/`, extracted open `.plan/` items into `.workspace/specs/`, added committed `.workspace/` tracking and `CLAUDE.md`, moved reusable skills to `.claude/skills/`, dropped the `engineering-atlas` skill/output, and added `scripts/docs-check.sh` with `.github/workflows/docs-check.yml` CI checks.
- Meta marketing plugin: Conversions API purchase and relayed browser events, Meta catalog feed (CSV/XML, Arabic override) and a diagnostics page ([docs](docs/dev/features/meta-marketing.md)).
- POS delivery tracking: per-order delivery state, attempt history, uncertain-delivery verification by admins, overdue filter and failed-orders widget ([docs](docs/dev/features/pos-integration.md)).
- Combo packages are purchasable end to end ([docs](docs/dev/features/combo-packages.md)):
  - customer choices, sizes, add-ons and per-item notes;
  - server-side pricing and order component snapshots;
  - POS delivery as a package-level product or as component products;
  - coupon targeting and per-package coupon exclusion;
  - weekly availability, branch, order-type, per-order and daily limits;
  - an admin health column, sales widgets and a product-page upsell.
  New tenant migrations land in CartEngine, OrderManagement, PosIntegration and ComboPackages. **Rolling back the cart/order migrations is unsafe once package lines exist.**
- Plugin contribution points (bootstrap data, settings tabs, order rules/resolvers/responses, cart line types, admin form/table/checklist extensions) and settings tabs contributed by plugins; theme presets for the storefront ([architecture](docs/dev/architecture.md#extension-points)).
- Commands `tenants:plugin:migrate`, `plugin:clear` and `serve:fast`.
- Uniform JSON error envelope for `api/*` requests.
- Per-tenant storefront conversion & shipping controls: automatic free shipping threshold (`free_shipping_threshold`) enforced in checkout pricing with progress bar in cart/checkout, simplified single-field checkout address toggle (`simplified_address_enabled`), and floating WhatsApp CTA (`whatsapp_number`) ([docs](docs/dev/features/checkout-and-orders.md), [docs](docs/dev/features/store-settings.md)).
- Mobile product page sticky add-to-cart bar (`ThemedProductShow`) and compact mobile product image height (`ProductImage`).

### Changed
- POS links moved to a single `pos_links` table (`product`, `variant`, `extra_item`, `package`; per branch or for all branches) read and written only through `PosLinkRepository`, replacing `product_pos_mappings` and `pos_line_mappings` (kept as read-only history). Fixes add-on links that applied to that add-on on every product, two links for the same add-on and branch where the first one found won, and variant links pointing at another product's variant. Rows the copy cannot carry over safely are listed on a new dashboard widget «روابط تحتاج مراجعة». The product form's POS tab now has only branch (optional) and POS item. Needs `php artisan tenants:plugin:migrate --plugin=pos-integration --force` ([docs](docs/dev/features/pos-integration.md)).
- POS API key fields in the admin now say where to copy the key on the POS (الإعدادات › إدارة الفروع › مفتاح الربط (API)).
- Plugin Marketplace (`/admin/plugins`) now uses a native Filament Table with `PluginStatsOverview` header stats, status tabs, category filter, and per-row lifecycle actions ([docs](docs/dev/features/plugin-marketplace.md)).
- Checkout hides the branch selector when only one active branch exists, syncs branch from the selected delivery area, hides the mobile bottom nav bar on `/checkout` so the sticky place-order bar anchors cleanly to the bottom, and displays localized deduplicated governorate/area labels with shipping fees (`locationFormatters.ts`).
- POS calls send `X-Api-Key`, which the POS now requires on its website endpoints. Each branch has a POS API key (`branches.pos_api_key`, encrypted, new PosIntegration tenant migration), and the master POS key is the `products_repo_api_key` setting ([docs](docs/dev/features/pos-integration.md#configuration)). The branch form gained the `admin.form.locations-delivery.branch` contribution point.
- Coupons can target line types (e.g. packages).

### Fixed
- Store admin login no longer fails with 419 «Page Expired» after a deploy: `livewire/update` and the Livewire file preview route always carry `universal` + `InitializeTenancyByDomain`, so the route cache built by `php artisan optimize` (run from the CLI on a central host) keeps tenancy on them ([docs](docs/dev/ops/production-server.md#incident-2026-12-05-419-on-tenant-admin-login)).
- `deploy.sh` no longer resets and recreates `public/tenant-storage` on every pull (it uses `git update-index --skip-worktree`), and warns when a tenant-storage link's owner differs from `storage/`. The first production run recreated the link as the SSH user and every tenant image returned 404 ([docs](docs/dev/ops/production-server.md#what-the-script-does)).
- A wrong branch POS key (POS answers 401/403) now fails the delivery at once with «مفتاح الربط مع نقطة البيع غير صحيح.» instead of being retried for 24 hours ([docs](docs/dev/features/pos-integration.md)).
- Coupon error messages are translated on the server (Arabic and English) and follow the storefront language sent as `Accept-Language`, so «coupon used up» and «minimum order» no longer reach Arabic customers in English ([docs](docs/dev/features/coupons.md)).
- The cart API keeps `notes` on regular products; they reach the order item and the POS ([docs](docs/dev/features/cart.md)).
- Double-submit order placement: `PlaceOrderService` now locks the customer's cart row (`SELECT ... FOR UPDATE`) via `CartServiceInterface::lockAndGetLines` inside the order transaction, stores optional `Idempotency-Key` headers on `orders.idempotency_key` (new `OrderManagement` migration) to replay matching orders for the same customer (`HTTP 200`), refuses parallel empty-cart submits with `422` («تم تقديم هذا الطلب بالفعل.»), and the default checkout guards in-flight submits while sending `Idempotency-Key` ([docs](docs/dev/features/checkout-and-orders.md)).
- Server-side enforcement of `online_payments_enabled`: `PlaceOrderRequest` and `ValidateOnlinePaymentAvailablePipe` now reject online payment methods with `422` («الدفع الإلكتروني غير متاح حالياً.») through `OnlinePaymentAvailability` (`order.payment.availability` tag provided by `PaymentProcessingOnlineAvailability`) when disabled or `payment-processing` is inactive ([docs](docs/dev/features/payments.md)).
- POS orders: the chosen size (variant) now always reaches the POS in the item notes («النوع»), even when the size is mapped to a POS item; before, a mapped size was dropped and the cashier could not see it ([docs](docs/dev/pos-website-link.md)).
- Takeaway web orders can be completed: the POS status callback (and the already-received catch-up) now accepts `processing → completed` for `web_takeaway` orders. Before, the website answered 409 and the POS rolled its completion back ([docs](docs/dev/pos-website-link.md#contract)).
- Meta Purchase (Pixel and Conversions API): weighted lines are sent as quantity 1 (not a fractional kg quantity) at the catalog unit price, and `num_items` counts each weighted line as one unit ([docs](docs/dev/features/meta-marketing.md)).
- Cash-on-delivery orders are marked paid («مكتمل (مدفوع)») when they are completed, including when the POS reports the completion ([docs](docs/dev/features/checkout-and-orders.md#flow)).
- POS add-on lines carry a short note naming the item they belong to («إضافة على: كوف محوج») and nothing else ([docs](docs/dev/features/pos-integration.md#flow)).
- POS orders now read like the website order: each mapped add-on is its own POS line counted per piece (or per weight multiplier for items sold by weight, never x the weight in kg) with no copied notes; add-on and variant names in notes and the delivery address (labels, area, governorate) are in Arabic ([docs](docs/dev/features/pos-integration.md#flow)).
- Retried POS deliveries no longer fail on a duplicate order: the site sends a stable `idempotencyKey`, a POS that already saved the same order answers `already_received` and the site marks it sent and catches up its status; a different order under the same number fails with the mismatched fields instead of retrying ([docs](docs/dev/features/pos-integration.md#flow)).
- Prevent central database foreign key integrity violation (`1452`) on `tenant_plugins` during tenant creation by self-healing missing central catalog records in `PluginLifecycleService::activate`.
- Prevent tenant dashboard 500 query exceptions (`42S02`) on new tenant accounts by gating `PendingReviewsStat` and `OrderManagement` widgets with tenant plugin activation and schema table existence checks.
- Resolve cross-plugin circular dependency in `orders` tenant migration: decoupled `coupon_id` foreign key from `OrderManagement` and added idempotency guards (`Schema::hasTable`) to prevent `1824` / `1050` table creation crashes.
- Storefront UX/UI, RTL/BiDi, accessibility, and checkout fixes across the default React theme and UI primitives: fixed coupon validation hitting `/coupons/validate` (`405`) instead of `/api/coupons/validate`, prevented unauthenticated `/orders` 401 errors with a guest sign-in/tracking prompt, added Meta CAPI `419` XSRF refresh retry, aligned mobile drawers/sheets and Sonner toasts with RTL direction and z-index layering above mobile bottom navigation, fixed hero contrast/dots/badge clipping, standardized `44px` mobile touch targets, localized weight/area/error/review formatting, and eliminated duplicate mobile checkout CTAs.
- Guest payment callback **View Order** (`عرض الطلب`) and secondary links now route guests directly to signed order tracking (`/orders/track?order_number=...&token=...`) instead of `/orders/:id` ("Sign in to view your orders") ([docs](docs/dev/features/payments.md#how-it-works)).

### Upgrade notes
- Rebuild the route cache after pulling the 419 login fix: `./deploy.sh` does it (it runs `php artisan optimize`); otherwise run `php artisan optimize:clear && php artisan optimize` as the deploy user.
- Run `php artisan plugin:discover` and `php artisan tenants:plugin:migrate --force` so active plugins get their new tenant tables (notably POS delivery tracking and Meta tables).
- Set `DB_QUEUE_CONNECTION` to the central connection; restart queue workers after deploying.
- Run `php artisan tenants:plugin:migrate --force` for the new tenant tables and columns: `orders.idempotency_key` (double submit) and `order_pos_changes` (POS returns and edits).
- Run the Laravel scheduler every minute (`* * * * * php artisan schedule:run`): `payments:reconcile` (lost Paymob webhooks) runs every 5 minutes from it.
- If the server uses an optimized class map, run `composer dump-autoload -o` after pulling (new classes; a stale class map gives a 500 on every page).

## 2026-10 (untagged)

### Added
- Admin panel UX overhaul: catalog, orders, promotions/content, delivery/CRM, settings page tabs and navigation groups.
- Storefront: live order tracking, checkout/cart feedback and accessibility, compact mobile category menu, shared money formatter using the store currency, RTL and theme tokens across views.
- Facebook Pixel purchase tracking in checkout.
- Theme adapter architecture for end-to-end tests; feature tests for CMS pages, combo packages, favorites, hero banners and reviews.
- Store setting to allow manual order status updates.

### Changed
- Features reorganized into per-tenant plugins with dependency-ordered activation and activation-gated event listeners ([docs](docs/dev/features/plugin-marketplace.md)).
- Storefront moved from Inertia/Ziggy to a React SPA with a theme registry and a checkout login guard.
- Deterministic test suite with a tenant database per test process and a `security` test group.

### Security
- Payments: read-only browser callback, fail-closed webhooks, explicit payment state machine, idempotent webhook processing.
- POS: order-status callbacks require the integration token; branch endpoints guarded against private addresses.
- Auth: Google ID tokens verified; passwords no longer logged.
- Plugins boot isolated per tenant.

### Fixed
- POS: TypeError on every order fixed; payment methods sent in the format the POS contract defines; place-order responses handled as documented; Scenario B orders marked failed instead of sent.
- Plugins: crashes from optional plugin relations removed.

## 2026-08 (untagged)

### Fixed
- Product image paths and default width/quality for optimized images.
- Address/area forms in admin; null addresses when building order payloads.

### Changed
- Order service charge handling.

## 2026-06 (untagged)

### Added
- Custom pages guide and project overview documentation.

## 2026-03 (untagged)

### Added
- Product availability checks in cart and order placement.
- More order details in the admin order view.

### Fixed
- POS order job retries more and backs off longer.
- Default guest billing data for online payments.

## 2026-02 (untagged)

### Added
- Guest checkout: ordering without an account, order tracking, guest emails, admin list ([docs](docs/dev/features/guest-checkout.md)).
- Arabic names/labels for categories, sections, products, variants, extras, governorates, areas and site settings; Arabic admin resources.
- Checkout components: order type, payment method, notes, order summary.
- Social links management in the footer and navigation.
- Quick-add variants bulk action for products; sample governorate/area seeder.

## 2026-01 (untagged)

### Added
- Kashier payment gateway ([docs](docs/dev/features/payments.md)).

## 2025-12 (untagged)

### Added
- Google sign-in for web and native apps; `app:create-tenant` command.
- Filament multi-factor authentication, Expo push notification support, multi-tenancy configuration.

## 2025-11 (untagged)

### Added
- Core commerce: catalog with variants, extras and weight-sold products; cart; orders; reviews; user management; Filament admin.
- Tenant management in the central panel with tenant setup.
- POS order service and product importer with tests.
- PWA manifest settings; image fallback component.
- Registration and password reset pages; Google OAuth with per-store settings.
- Storefront layout and home page.
