# Spec: email alert for website orders stuck before the POS

Requested by Habib (2026-12-02). Branch `claude/project-thread-u008nk`, PR into `refactoring`.

## Goal

Every few minutes, check every tenant. If a website order has not reached its branch POS
more than 30 minutes after it was placed, email the platform owner once for that order.
One digest email per run lists all newly stuck orders across all tenants. An order that was
already alerted is never alerted again.

## Which orders count as "stuck"

In each tenant where the `pos-integration` plugin is ACTIVE (`TenantPlugin`, same pattern as
`app/Plugins/PaymentProcessing/src/Console/Commands/ReconcilePendingPaymentsCommand.php`):

- `type` in `web_delivery`, `web_takeaway`
- `status` NOT in `cancelled`, `delivered`, `returned`
- `pos_status` is NULL or anything except `sent`
- `payment_status` is not `refunded`
- if `payment_method->requiresOnlinePayment()`, then `payment_status` must be `completed`
  (unpaid online checkouts are abandoned carts, not stuck orders)
- `created_at <= now - threshold` (default 30 min) and `created_at >= now - max age`
  (default 48 h, so the first run after deploy does not email about ancient orders)
- not already recorded in the central `pos_stuck_order_alerts` table for this tenant + order

Do not reuse `OrderDeliveryEligibility::blockingReason()` directly because it also requires a
valid branch, and an order with no valid branch IS stuck and must be reported.

## Pieces

1. **Config** `config/pos_alerts.php` (env() only in config/):
   - `email` => env('POS_STUCK_ALERT_EMAIL') (empty = feature disabled, command exits 0 with a line)
   - `threshold_minutes` => (int) env('POS_STUCK_ALERT_MINUTES', 30)
   - `max_age_hours` => (int) env('POS_STUCK_ALERT_MAX_AGE_HOURS', 48)
   Add the three keys (commented/empty) plus a Gmail SMTP example to `.env.example`.

2. **Central migration** `database/migrations/2026_12_02_000001_create_pos_stuck_order_alerts_table.php`
   (central DB, host migration, no `down()`): id, `tenant_id` string, `order_id` unsignedBigInteger,
   `order_number` string, `alerted_at` timestamp, timestamps, unique(`tenant_id`, `order_id`).
   Model `App\Models\PosStuckOrderAlert` (central connection, final, strict types).

3. **Command** `pos:alert-stuck-orders` in
   `app/Plugins/PosIntegration/src/Console/Commands/AlertStuckPosOrdersCommand.php`, registered in
   `PosIntegrationServiceProvider` next to `CreateTestOrder`. Options `--tenant=` and `--dry-run`
   (print what would be sent, send nothing, record nothing).
   - Collect stuck orders per tenant inside `$tenant->run(...)`, wrapping each tenant in try/catch
     + `Log::error` so one broken tenant never stops the others.
   - Limit 50 orders per tenant per run (oldest first).
   - For each order capture: tenant id, store domain (first domain of the tenant), order id,
     order_number, branch name (or «بدون فرع»), customer name + phone, total, created_at,
     minutes waiting, pos_status label (`OrderPosStatus::label()`, «لم يبدأ الإرسال» when null),
     last error (`order_pos_deliveries.last_error` via `OrderPosDelivery`, else `orders.pos_failure_reason`),
     and admin link `https://{domain}/admin/orders/{id}` (check the real Filament order view route).
   - If nothing new: exit 0 quietly.
   - Else send ONE mail synchronously (`Mail::to(...)->send(...)`, not queued) and only after a
     successful send insert one `pos_stuck_order_alerts` row per order (insertOrIgnore). If the send
     throws, log it, record nothing (next run retries), exit FAILURE.

4. **Mailable** `App\Plugins\PosIntegration\src\Mail\StuckPosOrdersAlert` + Blade view in the
   plugin (`resources/views/mail/stuck-pos-orders.blade.php`, plugin view namespace as other plugin
   views use). HTML email, `dir="rtl"`, `lang="ar"`, inline CSS only, Modern Standard Arabic (فصحى),
   never Egyptian dialect.
   - Subject: «تنبيه: {n} طلب لم يصل إلى نقطة البيع منذ أكثر من {threshold} دقيقة»
   - Grouped by store, a table per store: رقم الطلب، الفرع، العميل، الإجمالي، منذ (دقيقة)،
     حالة الإرسال، آخر خطأ، رابط «فتح الطلب».
   - Footer line: «لن يصلك تنبيه آخر عن هذه الطلبات. يعيد النظام المحاولة تلقائيًا لمدة 24 ساعة،
     ويمكنك إعادة الإرسال يدويًا من صفحة الطلب.»

5. **Schedule** in `routes/console.php`:
   `Schedule::command('pos:alert-stuck-orders')->everyFiveMinutes()->withoutOverlapping();`
   with a one-line comment like the existing ones.

6. **Tests** (Pest, `tests/Feature/PosIntegration/AlertStuckPosOrdersTest.php`, follow the tenant
   setup used by existing tests there / for payments:reconcile):
   - stuck paid/COD order older than 30 min -> one mail, one alert row
   - second run -> no mail (no repeat)
   - order younger than 30 min, sent order, cancelled/delivered order, unpaid online order,
     refunded order, order older than max age -> not alerted
   - no email configured -> no mail, exit 0
   - `--dry-run` -> no mail, no rows
   - mail send throws -> no rows recorded
   - mail subject/body contains the Arabic subject, order number and store domain (Mail::fake + assertSent)

7. **Docs + changelog**
   - `docs/dev/ops/operations.md` (or a new section in `docs/dev/order-pos-delivery-monitor.md`):
     what the alert checks, env keys, Gmail App Password setup, that `schedule:run` cron must run,
     how to test with `php artisan pos:alert-stuck-orders --dry-run`.
   - `docs/dev/ops/production-server.md` post-pull checklist: `php artisan migrate --force` (central
     table) and the new env keys.
   - `CHANGELOG.md` Unreleased: one Added line.
   - `bash scripts/docs-check.sh` must pass.

## Rules

- `declare(strict_types=1);`, final classes, Pint clean, PHPStan level 5 clean.
- No secrets in code or docs, only placeholders.
- Do not touch `bootstrap/cache/*.php`, `vendor/`, `public/build`.
- Respect plugin boundaries (`tests/Feature/Architecture/PluginBoundariesArchTest.php`): the
  PosIntegration plugin may read OrderManagement models (it already does) and host models.
