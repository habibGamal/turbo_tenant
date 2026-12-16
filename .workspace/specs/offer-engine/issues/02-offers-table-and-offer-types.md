# 02: Offers table and offer types

**What to build:** One offers table replaces the per-product offer rules (see ADR 0001). Each **offer** has shared fields (name, **offer type**, coverage, dates, on/off, works-with-coupons) and per-type settings. **Offer types** are strategy classes registered through a plugin contribution tag; percent-off and fixed-off per unit are the first two. A new store admin screen «العروض» lists, creates and edits offers, showing only the settings of the chosen type. Existing rules move over automatically (covering their one product, works-with-coupons on) and the old table is dropped. The product form shows a read-only list of offers covering the product. Customers see no change.

**Blocked by:** 01.

**Status:** ready-for-agent

- [ ] Tenant migration moves every existing rule (type, value, minimum quantity, dates, active, label) into the new table; the old table is removed.
- [ ] An offer type provides its key, Arabic name, admin settings fields, default display label, and the discount calculation over the whole cart; it handles nothing else (no dates, coverage, stacking, saving, POS).
- [ ] Adding a type needs only one new class plus registration.
- [ ] «العروض» admin resource: list (type, coverage, dates, status), create, edit, delete; all strings in Modern Standard Arabic.
- [ ] Storefront product resource and cart output are unchanged for migrated offers; existing tests pass after their setup moves to the new table.
- [ ] Arabic admin guide offers page + CHANGELOG; deploy note: `tenants:plugin:migrate --force`.
