# POS integration

## Overview

Sends online orders to the branch's point-of-sale system, tracks every delivery attempt, receives order status updates back from the POS, and lets admins import products and sync prices from a master POS product repository.

**Status:** live (add-on) · **Plugin:** `pos-integration` ([plugin.json](../../../app/Plugins/PosIntegration/plugin.json)) · **Depends on:** order-management, catalog-products, locations-delivery, store-settings · **Related:** [Checkout](checkout-and-orders.md), [Locations](locations-delivery.md) (branch `link`), [Payments](payments.md). POS API contract: [POS website integration contract](https://github.com/habibGamal/ai_rewrite_turbo_restaurant/blob/master/docs/dev/website-integration.md). Detailed delivery design: [order-pos-delivery-monitor.md](../order-pos-delivery-monitor.md). End-to-end setup of both sides (keys, token, status mapping): [Connecting a POS to the website](../pos-website-link.md). Store admin guide in Arabic: [الربط مع نقطة البيع](../../integrations/pos.md)

## How to use

### Store admin: connect branches

1. In **التوصيل والمناطق › الفروع** (Delivery & areas › Branches), set each branch's **link** to its POS base URL (public HTTPS address) and **مفتاح API لنقطة البيع** (POS API key) to the POS web API key (POS: الإعدادات › إدارة الفروع › مفتاح الربط (API) › «مفتاح API للموقع والفروع»; `.env` `WEB_API_KEY` is only the POS fallback). The POS rejects website calls without it (401).
2. On the orders list, open **رمز التكامل** (Integration token), generate a token and paste it into the POS setting «رمز التكامل من الموقع» (same section), with the store address in the POS setting «رابط الموقع». The POS sends it as `Authorization: Bearer <token>` to `POST https://<store domain>/api/order-status`.
3. Map products: every link form uses one grid, **الربط مع نقطة البيع**, built by [`PosLinksGrid`](../../../app/Plugins/PosIntegration/src/Filament/Components/PosLinksGrid.php): a fixed row **كل الفروع** (the general link, `branch_id` NULL) followed by one row per active branch, each with a searchable POS item select (empty = no link for that row; under branch rows «اتركه فارغاً لاستخدام ربط كل الفروع»). The grid is in the product form (tab **ربط نقطة البيع (POS)**), the size (variant) create/edit modal (empty = the product's ref is sent and the size goes in the notes), the add-on item (only when its type is «عنصر POS») and the combo package form. The **كل الفروع** row lists the products of the products source branch; a branch row lists the products of **that branch's** POS (read with the branch `link` and POS API key). If a branch POS cannot be reached the row shows «تعذر الاتصال بنقطة بيع هذا الفرع؛ يمكنك كتابة الرقم يدوياً» and accepts a typed ref; the saved ref is always selectable even when the POS no longer lists it.

### Store admin: import and price sync

1. Store settings › **نظام نقاط البيع (POS)** → **فرع مصدر المنتجات** (products source branch): the branch whose POS owns the catalog. Import, price sync, the catalog diff and the **كل الفروع** row of the link grid use that branch's `link` and POS API key. Only while no source branch is chosen are the two legacy fields shown (under «إعداد قديم: اختر فرع مصدر المنتجات بدلاً منه»): **رابط مستودع المنتجات** and **مفتاح API لمستودع المنتجات**; they keep working as the fallback.
2. **الكتالوج والمنتجات › استيراد منتجات POS** (Import POS products): **تحديث القائمة** (refresh) lists POS products with category, name, reference number and type; select and **استيراد المحدد** (import selected).
3. **مزامنة الأسعار** (Sync prices): compare and update local prices from the POS.

### Store admin: monitor deliveries

1. Orders list: POS delivery column, failure filters and an overdue filter; the dashboard failed-orders widget lists failed deliveries.
2. Open an order: the delivery panel shows state, attempt/failure counts, queued/latest/next/sent times, latest error and who requested it; an attempts table holds history.
3. Actions: **إرسال لنقطة البيع** (send to POS) / **إعادة الإرسال لنقطة البيع** (resend), and **تسجيل نتيجة التحقق مع الفرع** (record branch verification result) for uncertain deliveries: call the branch, then record received / not received with **تفاصيل التحقق مع الفرع** (evidence). Not received enables a new retry.

Unlinked products: once the store maps any product to the POS, a product with no POS link cannot be added to the cart (422 «هذا المنتج غير متاح حالياً.») and checkout re-checks every line for the chosen branch ([`PosLinkChecker`](../../../app/Plugins/PosIntegration/src/Services/PosLinkChecker.php), cart contribution `cart-engine.product-availability`, validation pipe `ValidatePosLinkedLinesPipe` at priority 220). A variant uses its own link or the product's; a branch-only link counts only for that branch; packages need a package link or linked components; unmapped extras are still allowed (they travel as notes). The dashboard widget **منتجات غير مربوطة بنقطة البيع** lists active products without a link.

Manual actions require an admin and an active POS plugin. They are refused, with the reason shown, for cancelled/completed orders (لا يمكن إرسال طلب ملغي أو مكتمل), non-web orders, refunded payments, online orders not yet paid (بانتظار تأكيد سداد الطلب), and orders without a valid branch ([`OrderDeliveryEligibility`](../../../app/Plugins/PosIntegration/src/Services/OrderDeliveryEligibility.php)).

## How it works

### Flow

```mermaid
sequenceDiagram
  participant O as Order events
  participant L as SendOrderToPosListener
  participant D as OrderDeliveryDispatcher
  participant J as SendOrderToPosJob (pos-database queue)
  participant P as Branch POS
  O->>L: OrderFinalized (COD) / OrderPaymentCompleted / pos_status=ready
  L->>D: enqueue(order)
  D->>D: lock order, check eligibility, reserve generation
  D->>J: dispatch after commit
  J->>J: claim generation, record attempt, re-check eligibility
  J->>P: GET /api/can-accept-order
  J->>P: GET /api/get-shift-id
  J->>P: POST /api/web-orders/place-order (payload)
  alt accepted
    J->>J: pos_status = sent
  else unreachable after quick round (canAccept=false / getShiftId / connection error / 5xx)
    J->>J: retry_wait -> dispatch delayed SendOrderToPosJob (1h, 2h, 4h, 8h, 9h)
  else rejected / 24h exhausted
    J->>J: failed (reason recorded)
  else other error after POST
    J->>J: needs_verification (no auto replay)
  end
  P->>O: POST /api/order-status (Bearer token) -> status transitions
```

1. **Triggers:** [`SendOrderToPosListener`](../../../app/Plugins/PosIntegration/src/Listeners/SendOrderToPosListener.php) on `OrderFinalized` (cash orders), `OrderPaymentCompleted` (paid online orders), and `OrderCreated`/`OrderStatusUpdated` when `pos_status` is `ready`.
2. **Dispatch:** [`OrderDeliveryDispatcher`](../../../app/Plugins/PosIntegration/src/Services/OrderDeliveryDispatcher.php) locks the order, checks eligibility, rotates a delivery *generation* and dispatches after the tenant transaction commits via `dispatchJob()`. All automatic and manual paths go through it; orders already queued/sending/sent/uncertain are not queued again. Manual resend is also allowed while waiting in a delayed long-retry `retry_wait` (`long_retry_round > 0`), which rotates the generation so the old delayed job no-ops.
3. **Job:** [`SendOrderToPosJob`](../../../app/Plugins/PosIntegration/src/Jobs/SendOrderToPosJob.php): 5 tries per round, 3 s backoff, 60 s timeout, on the `pos-database` connection pinned to the central DB ([config/queue.php](../../../config/queue.php)). It checks tenant identity, claims the generation under lock, records the attempt ([`OrderDeliveryTracker`](../../../app/Plugins/PosIntegration/src/Services/OrderDeliveryTracker.php)), re-checks eligibility, then calls [`OrderPOSService`](../../../app/Plugins/PosIntegration/src/Services/OrderPOSService.php).
4. **POS calls:** [`POSApiClient`](../../../app/Plugins/PosIntegration/src/Services/POS/POSApiClient.php) builds URLs from `branch.link` + `/api/can-accept-order`, `/api/get-shift-id`, `/api/web-orders/place-order` and sends `branch.pos_api_key` as `X-Api-Key` (the master client sends the source branch's key, or `products_repo_api_key` as the fallback, the same way), after [`PublicEndpointGuard`](../../../app/Support/Network) rejects private addresses (unless `NETWORK_ALLOW_PRIVATE_HOSTS`). HTTP timeout 30 s per request. Payload: [`OrderPOSPayloadBuilder`](../../../app/Plugins/PosIntegration/src/Services/POS/OrderPOSPayloadBuilder.php) with item ids from [`POSProductResolver`](../../../app/Plugins/PosIntegration/src/Services/POS/POSProductResolver.php) (`product_pos_mappings`, `pos_line_mappings`) and customer data from [`POSCustomerDataFormatter`](../../../app/Plugins/PosIntegration/src/Services/POS/POSCustomerDataFormatter.php); responses interpreted by [`POSErrorResponseHandler`](../../../app/Plugins/PosIntegration/src/Services/POS/POSErrorResponseHandler.php).
5. **Outcomes & 24-hour retry schedule:**
   - **Within a round:** up to 5 attempts, 3 s apart. Branch `canAcceptOrder = false` records a deferral (`deferred`, not counted as a failure).
   - **Unreachable branch:** `canAcceptOrder` returns `false` or throws, `getShiftId` fails, or `sendOrder` hits a connection error / POS 5xx (`PosDeliveryOutcomeUnknown`, safe to replay using the stable `idempotencyKey`). When the 5th attempt of a round ends unreachable (and the queue connection is not `sync`), [`OrderDeliveryTracker`](../../../app/Plugins/PosIntegration/src/Services/OrderDeliveryTracker.php) schedules a new `SendOrderToPosJob` for the same generation with the next delay from [`PosRetrySchedule`](../../../app/Plugins/PosIntegration/src/Support/PosRetrySchedule.php): **`[3600, 7200, 14400, 28800, 32400]`** seconds (1 h, 2 h, 4 h, 8 h, 9 h — 24 h cumulative), setting `status = retry_wait`, incrementing `long_retry_round` (1..5), setting `unreachable_since`, and storing `next_retry_at`. The finishing job returns normally so `failed()` is not invoked. When the 5th delayed round finishes unreachable, the delivery becomes `failed` with «تعذر الوصول إلى الفرع لمدة 24 ساعة. تأكد من تشغيل نقطة البيع ثم أعد الإرسال يدوياً.». On `SENT` or a new generation, `long_retry_round` and `unreachable_since` reset.
   - **Never long-retried:** eligibility failures (e.g. cancelled order — re-checked at the start of every round), `PosDeliveryBlocked`, missing products / 409 conflict (`success = false`), and 4xx POS rejections (`400`/`422`). The `sync` queue connection does not schedule quick or long retries.
   - **Uncertain outcome:** unexpected non-`PosDeliveryOutcomeUnknown` errors after submission starts, or worker death/timeout after submission (`submitted_at !== null`), go to `needs_verification` without automatic replay.
6. **Line mapping:** the ref comes from `pos_links` through `PosLinkRepository`: a product's branch link, else its general link; a variant's branch link, else its general link, else the product's link (the variant name always goes in the notes); an add-on item's own link (branch, then general) when its `pos_mapping_type` is `pos_item` (an add-on link is the same on every product); a package's link, else its components are exploded. Each product line goes out with its main POS ref only (`quantity` = the item quantity, which is the weight in kg for items sold by weight). Every add-on mapped as `pos_item` follows as its own line: `quantity` = add-on quantity x item count (x `weight_multiplier` for weighted items, matching `CartPriceCalculator`), with only the note «إضافة على: &lt;item name&gt;» (Arabic product name first). Add-ons of type `notes` or without a mapping stay in the item notes. Note values prefer Arabic names (`extra_name_ar`, `variant_name_ar`, then the catalog `name_ar`), and the address uses Arabic labels (عمارة، الدور، شقة) and the area/governorate `name_ar`.
7. **Idempotency:** the payload carries `order.idempotencyKey`, a SHA-256 of tenant key, order id and order number, identical for every send of the order. A POS that already saved the order (same key, customer phone, total and items) answers 200 with `already_received: true` and its `order.status`; [`OrderPOSService`](../../../app/Plugins/PosIntegration/src/Services/OrderPOSService.php) records it as sent and moves the site order forward to that status through allowed transitions (never backwards), logging `order_status_events` with source `integration`. A POS that holds a *different* order under the number answers 409 `conflict: true` with `mismatches`; the delivery fails without retry and shows the mismatched fields.
8. **Review:** [`OrderDeliveryReview`](../../../app/Plugins/PosIntegration/src/Services/OrderDeliveryReview.php) records admin verification; "received" marks sent, "not received" starts a new generation.
9. **Status callback:** the POS calls `POST /api/order-status` ([`OrderStatusController`](../../../app/Plugins/OrderManagement/src/Http/Controllers/Api/OrderStatusController.php)), authenticated by [`VerifyIntegrationToken`](../../../app/Plugins/OrderManagement/src/Http/Middleware/VerifyIntegrationToken.php) (`hash_equals` against the stored token), 60 requests/min, transition-checked, recorded in `order_status_events` with `source=integration`.
10. **Changes after accept (POS → website, ADR 0001/0002):** the POS sends them through its sync queue with the same bearer token.
    - `POST /api/order-return` ([`OrderPosChangeController`](../../../app/Plugins/OrderManagement/src/Http/Controllers/Api/OrderPosChangeController.php), [`OrderPosChangeService`](../../../app/Plugins/OrderManagement/src/Services/OrderPosChangeService.php)): body `orderNumber`, `returnId`, `type` (`full`/`partial`), `refundAmount`, `lines[]` (`name`, `productRef`, `quantity`, `amount`). A full return moves a `completed` order to `returned` («مرتجع») and a `completed` payment to `refunded`; a partial return keeps the order `completed` and records the lines and amount («مسترد جزئياً»). A return for an order that is not completed gets 409 «لا يمكن إرجاع طلب غير مكتمل.».
    - `POST /api/order-update`: body `orderNumber`, `updateId`, `subTotal`, `discount`, `total`, `lines[]` (`name`, `productRef`, `quantity`, `price`, `total`, `notes`). Only cash-on-delivery orders that are not finished: the order takes the POS totals and the lines are kept for the admin. A card order gets 409 «لا يمكن تعديل طلب مدفوع إلكترونياً.».
    - Both answer JSON 404 «الطلب غير موجود» for an unknown order and 200 with `already_received: true` when the same `returnId`/`updateId` was already applied. The admin order page shows them under **تغييرات نقطة البيع**.
11. **Catalog push (ADR 0003):** the products-source POS calls `POST /api/pos-catalog` ([`PosCatalogPushController`](../../../app/Plugins/PosIntegration/src/Http/Controllers/PosCatalogPushController.php)) with `items[]` (`productRef`, `price`, `isActive`). [`PosCatalogPushReceiver`](../../../app/Plugins/PosIntegration/src/Services/PosCatalogPushReceiver.php) updates every website product linked to that POS item (product-level links only; variant and add-on links are left alone) through [`ProductCatalogUpdater`](../../../app/Plugins/CatalogProducts/src/Contracts/ProductCatalogUpdater.php): the base price follows the POS, a website discount (price after discount below the base price) stays, and the product is switched on or off. Example: espresso is linked to `ESP` for two branches; the POS changes `ESP` from 100 to 120 → both website products show 120.
12. **Catalog:** [`HttpPosMasterClient`](../../../app/Plugins/PosIntegration/src/Services/POS/HttpPosMasterClient.php) reads the products source POS (5 s timeout) through [`PosCatalogClient`](../../../app/Plugins/PosIntegration/src/Services/POS/PosCatalogClient.php) (base URL + `X-Api-Key`, behind `PublicEndpointGuard`; `PosCatalogClient::forBranch()` reads one branch's POS, `::forSource()` the source). `PosIntegrationConfig` resolves `masterRepoUrl` / `masterApiKey` from the source branch, else from the legacy settings. [`PosCatalogOptions`](../../../app/Plugins/PosIntegration/src/Services/PosCatalogOptions.php) feeds the link grid: each catalog is cached 5 minutes per tenant, and a POS that failed is remembered for 1 minute so one dead branch never slows or breaks a form. The grid saves through `PosLinkRepository::set()` (only the rows it shows, so links of inactive branches are kept) from `saveRelationshipsUsing`, which runs after create and edit on pages, relation manager modals and repeater items. The variant modal is extended through `catalog.product-variant.form` ([`ProductVariantFormExtender`](../../../app/Plugins/CatalogProducts/src/Contracts/ProductVariantFormExtender.php)); the other forms use `catalog.product.form`, `catalog.extra-option.form` and `admin.form.combo-packages.package`. [`PosProductImporter`](../../../app/Plugins/PosIntegration/src/Services/PosProductImporter.php) [`PosProductImporter`](../../../app/Plugins/PosIntegration/src/Services/PosProductImporter.php) and [`PosCatalogDiff`](../../../app/Plugins/PosIntegration/src/Services/PosCatalogDiff.php) drive the import and price pages.

### States

`orders.pos_status` ([`OrderPosStatus`](../../../app/Plugins/OrderManagement/src/Enums/OrderPosStatus.php)):

```mermaid
stateDiagram-v2
  [*] --> not_ready
  not_ready --> queued : eligible event / admin send
  pending --> queued
  ready --> queued
  queued --> sending : job claims generation
  sending --> sent : POS accepted
  sending --> retry_wait : error, retries left
  retry_wait --> sending
  retry_wait --> queued : admin «إعادة الإرسال الآن» (long retry)
  sending --> failed : rejected or 24h exhausted
  sending --> needs_verification : unexpected error after POST
  needs_verification --> sent : branch confirms receipt
  needs_verification --> queued : branch confirms not received (new generation)
  failed --> queued : admin resend
```

### Data

| Entity | Notes |
| --- | --- |
| [`OrderPosDelivery`](../../../app/Plugins/PosIntegration/src/Models/OrderPosDelivery.php), [`OrderPosDeliveryAttempt`](../../../app/Plugins/PosIntegration/src/Models/OrderPosDeliveryAttempt.php) | Current delivery cycle (`long_retry_round`, `unreachable_since`, `next_retry_at`) and every attempt/verification |
| [`PosLink`](../../../app/Plugins/PosIntegration/src/Models/PosLink.php) (`pos_links`) | One link from a local thing to a POS item: `linkable_type` ([`PosLinkType`](../../../app/Plugins/PosIntegration/src/Enums/PosLinkType.php): `product`, `variant`, `extra_item`, `package`; other composite `line_type` values keep their own string), `linkable_id`, `branch_id` (NULL = every branch), `pos_item_id`. Unique per type + id + branch, with NULL branch counted as one value (virtual `branch_key = COALESCE(branch_id, 0)`). Only [`PosLinkRepository`](../../../app/Plugins/PosIntegration/src/Services/PosLinkRepository.php) reads or writes it (`forBranch`, `refsForBranch`, `resolveRef`, `hasLink`, `set`, `replaceForTarget`, `deleteForTarget`). Links are removed when their product, variant or add-on item is deleted; package links stay (the combo-packages plugin soft-deletes packages and this plugin does not depend on it) |
| [`PosLinkReview`](../../../app/Plugins/PosIntegration/src/Models/PosLinkReview.php) (`pos_link_reviews`) | Old mappings the data migration did not carry over: `variant_not_of_product`, `conflicting_extra_mapping` (also `conflicting_mapping` for other duplicate targets) and `orphan`, with the old table and row id. Listed on the dashboard widget «روابط تحتاج مراجعة»; the «تم» action sets `resolved_at` |
| `product_pos_mappings`, `pos_line_mappings` | Old tables, kept as read-only history; no code writes them any more |
| `orders.pos_status`, `pos_failure_reason`, `shift_id` | On the order |

## Configuration

| Setting | Where | Effect |
| --- | --- | --- |
| Branch `link` | Branches resource | POS base URL per branch |
| Branch `pos_api_key` | Branches resource (added by this plugin) | Sent as `X-Api-Key` to that branch's POS; stored encrypted |
| Integration token | Orders list › رمز التكامل | Auth for POS callbacks |
| `products_source_branch_id` | Store settings › POS (**فرع مصدر المنتجات**) | Branch whose `link` and POS key are used for import, price sync, the catalog diff and the **كل الفروع** row of the link grid. Migration `2026_12_08_000004` sets it when the legacy link equals exactly one branch's link |
| `products_repo_link` | Store settings › POS (legacy, shown only without a source branch) | Fallback products repository |
| `products_repo_api_key` | Store settings › POS (legacy) | Fallback `X-Api-Key` |
| `POS_QUEUE_DB_CONNECTION`, `DB_QUEUE_RETRY_AFTER` | `.env` | Queue storage (central) and visibility timeout (> 60 s) |
| `NETWORK_ALLOW_PRIVATE_HOSTS` | `.env` | Allow LAN POS URLs (development) |

**Moving from the old mapping tables:** the old `product_pos_mappings` mixed product, variant and add-on links (add-on rows made in a product form carried a `product_id` that the resolver ignored, so they applied to that add-on on every product, and the same add-on could have two rows for one branch). Migrations `2026_12_08_000001`–`000003` create `pos_links` and `pos_link_reviews` and copy the rows: a variant row only when the variant belongs to the row's product (else `variant_not_of_product`); for the same add-on and branch the row made in the add-on form (no product) wins, else the newest, and the losers with a different POS item are recorded as `conflicting_extra_mapping`; rows pointing at something that no longer exists are `orphan`; rows with the same target and POS item are deduplicated silently. The copy is idempotent and never overwrites an existing `pos_links` row. After deploying, run `php artisan tenants:plugin:migrate --plugin=pos-integration --force`, then check «روابط تحتاج مراجعة» on each store's dashboard.

**Rollout:** activate the plugin (runs its migrations, including delivery tracking tables `2026_11_05_000001_create_order_pos_deliveries`). For tenants that already had the plugin before that migration existed, run `php artisan tenants:plugin:migrate --plugin=pos-integration --force` before serving the new UI or starting workers. A central queue worker must run. Restart workers after deploying. Map products before going live; unmapped items cause delivery failures.

## Testing

- Automated: [tests/Feature/PosIntegration](../../../tests/Feature/PosIntegration) (lifecycle, delivery tracking, request/response contracts for can-accept, shift id, place-order), [OrderDeliveryMonitorTest](../../../tests/Feature/Filament/Resources/OrderDeliveryMonitorTest.php), [ComboPackagePosFlowTest](../../../tests/Feature/Integration/ComboPackagePosFlowTest.php), unit tests in [tests/Unit/Services/POS](../../../tests/Unit/Services/POS), [PublicEndpointGuardTest](../../../tests/Feature/Security/PublicEndpointGuardTest.php). HTTP is faked.
- Manual: `php artisan app:create-test-order` inside a tenant creates an order with variants, extras and weights for POS testing ([command](../../../app/Plugins/PosIntegration/src/Console/Commands/CreateTestOrder.php)).
- Not covered: real POS deduplication and availability; worker availability in production.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Orders stay `queued` | No worker on the central `jobs` table | `jobs` rows with queue `default`; worker process | Start `queue:work` |
| `retry_wait` repeatedly | POS unreachable or erroring | `long_retry_round` (1..5), `next_retry_at`, latest error in delivery panel | Wait for scheduled 24h retry (1h, 2h, 4h, 8h, 9h) or fix POS/network and click **إعادة الإرسال الآن** |
| `failed` with missing product | Item not mapped for that branch | Failure reason | Map the product/variant/add-on, then resend |
| `failed` at once with «مفتاح الربط مع نقطة البيع غير صحيح.» | The POS answered 401/403: the branch POS key is wrong | Branch form, POS API key | Fix the key, then **إعادة الإرسال لنقطة البيع**. A wrong key is not retried for 24 hours any more |
| Customer sees «هذا المنتج غير متاح حالياً.» | Product has no POS link | Dashboard widget **منتجات غير مربوطة بنقطة البيع** | Link the product to a POS item |
| `needs_verification` | Uncertain outcome after POST | Attempts table | Call the branch; record the result. Do not resend before confirming |
| Overdue warning (> 5 min) | Worker killed mid-send or queue stalled | Worker logs | Verify with branch, then record result |
| POS URL rejected | Private/loopback address blocked | Log from endpoint guard | Use a public URL, or `NETWORK_ALLOW_PRIVATE_HOSTS=true` locally |
| Status callbacks 401 | Token missing/rotated | Response message | Share the current token |
| Delivery failed: «رقم الطلب مستخدم في الفرع لطلب مختلف» | POS has another order with this number (409 conflict) | Message lists what differs (key, customer, total, items) | Check the order on the POS; resend only if it is really missing |
| Status callback 409 | Disallowed transition | Response `from_status`/`to_status` | POS must send states in order |
| `queue:retry` did nothing useful | Old generation is stale by design | — | Use the order's resend action |

## History

- Unreleased: a wrong branch key (POS 401/403) fails the delivery at once instead of retrying for 24 hours; unlinked products are blocked from the cart and checkout, with a dashboard widget.
- Unreleased (working tree): delivery tracking tables, attempt history, verification flow, failed-orders widget.
- 2026-10: POS contract fixes (place-order response handling, doc-valid payment methods, Scenario B orders marked failed), authenticated status callbacks, guarded branch endpoints.
- 2026-03: longer job backoff and more retries.
- 2025-11: first POS client, product importer, test-order command.
