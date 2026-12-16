---
status: ready-for-agent
decided-with: Habib, 2026-12-16
adr: .workspace/adr/0001-offer-engine-strategies.md
---

# Offer engine with offer types (first new type: buy X get Y)

## Problem Statement

A store owner wants to run "buy 3 of a product, get the 4th of the same product for 1 EGP". Today the website can only run **offers** that take a percentage or a fixed amount off each unit of one cart line, so it cannot count units of one **product** spread over several cart lines (for example, two sizes of the same shirt) and cannot give a special price to only some of the units. Every new kind of promotion would need changes deep inside the cart. The owner also needs control over whether a **coupon** can be combined with an offer.

## Solution

The store gets one place to manage **offers** («العروض») in the store admin. Each offer has an **offer type** («نوع العرض») that decides how the discount is computed; the website ships with three types: percent off each unit, fixed amount off each unit (today's offers, moved over unchanged), and **buy X get Y** («اشترِ X واحصل على Y»). New offer types can be added later as one new class without touching the engine.

For buy X get Y, when the customer has, say, 4 units of the same shirt in the cart, the cheapest of them (the **reward unit**) is priced at 1 EGP, the cart shows the discount with the offer name, and the order sent to the POS carries the discount exactly like today's offers. If the offer is set to not work with coupons and it actually takes money off, the order cannot use any coupon.

## User Stories

1. As a store owner, I want one «العروض» screen listing every offer with its type, coverage, dates and status, so that I manage all automatic discounts in one place.
2. As a store owner, I want to pick an **offer type** when creating an offer, so that the form shows only the settings that type needs.
3. As a store owner, I want my existing percent and fixed offers to keep working after the update without re-entering them, so that customers see no change.
4. As a store owner, I want to create a buy X get Y offer with "buy quantity" and "get quantity", so that I can run "buy 3, get the 4th".
5. As a store owner, I want the reward to be a fixed price (e.g. 1 EGP), free, or a percentage off, so that I can shape the deal.
6. As a store owner, I want the offer to cover all products, chosen categories, or chosen products, so that I control where it applies.
7. As a store owner, I want each covered product counted on its own, so that 3 shirts and 1 pair of trousers never earn a reward.
8. As a store owner, I want a switch «احتساب المقاسات معًا» (on by default) that decides whether different sizes/variants of the same product count together, so that I choose between "any 4 of this shirt" and "4 of the exact same size".
9. As a store owner, I want the cheapest unit to always be the reward unit, so that I never give away the most expensive size.
10. As a store owner, I want the reward to repeat (8 units give 2 rewards, 7 give 1), so that bigger baskets earn more.
11. As a store owner, I want an optional "maximum rewards per order", so that I can cap my cost.
12. As a store owner, I want start and end dates and an on/off switch on every offer, so that I can schedule offers.
13. As a store owner, I want a switch «يمكن استخدامه مع الكوبونات» on every offer, so that I decide whether coupons combine with it.
14. As a store owner, I want existing offers to move over with the coupon switch on, so that today's behaviour is kept.
15. As a store owner, I want a readable offer name built automatically (e.g. «اشترِ 3 والرابعة بجنيه») that I can override, so that customers understand the deal.
16. As a store owner, I want weighed products hidden from the buy X get Y product picker, so that I cannot set up an offer that will never apply.
17. As a store owner, I want no priority field, so that I don't have to rank offers; the biggest discount wins.
18. As a customer, I want to see an offer badge on the product card and product page, so that I know about the deal before adding to cart.
19. As a customer, I want the cart to show the discount next to the line with the offer name, so that I see why I pay less.
20. As a customer, when I am exactly one unit short of a reward, I want a hint such as «أضف قطعة واحدة لتحصل عليها بجنيه», so that I know how to get the deal.
21. As a customer, I don't want items added to my cart automatically, so that I stay in control.
22. As a customer, I want extras on the reward unit charged normally, so that prices stay predictable.
23. As a customer, I want a product's sale price to apply to the paid units while the reward unit still costs the reward price, so that the deal is not lost.
24. As a customer, when two offers fit the same product, I want the one that saves me the most, so that I get the best deal; coupons are not part of that comparison.
25. As a customer, when an offer that doesn't allow coupons is giving me a discount, I want the coupon box to tell me «لا يمكن استخدام كوبون مع عرض "…"», so that I understand why my code is refused.
26. As a customer who applied a coupon and then added the unit that triggers such an offer, I want the offer to stay and the coupon to be removed with a clear message, so that I can decide to remove the unit if I prefer the coupon.
27. As a customer, when an offer only covers my product but gives no reward yet (3 of 4), I want my coupon to keep working, so that I am not blocked by an offer I don't use.
28. As a customer, I want the price at checkout to follow the offers valid at that moment, so that an offer that ended while I browsed is not charged wrongly.
29. As a customer, I want combo packages and weighed items to be unaffected by buy X get Y, so that their prices stay as shown.
30. As a cashier, I want the website order to arrive at the POS with the correct total and the offer discount included in the order discount, so that I need nothing new on the POS.
31. As a store owner, I want the saved order item to record the offer discount and offer name, so that I can see later what each customer got.
32. As a developer, I want to add a new offer type by writing one class and registering it, so that future offers (e.g. weighed items) don't change the engine.

## Implementation Decisions

- **One offers table** replaces `product_offer_rules`: shared fields (name/label, offer type, coverage mode all/categories/products with their targets, starts/ends, active, works-with-coupons) plus per-type settings. A tenant migration moves every existing rule into it as a percent or fixed offer covering its one product, with works-with-coupons on; then the old table is dropped. See ADR 0001.
- **Offer type contract**: each type provides its key, Arabic name, its admin settings fields, a default display label from its settings, and a pure calculation: given the whole cart and the offer, return the money to take off each cart line. Types are registered through a plugin contribution tag so other plugins can add types. Types never handle dates, coverage lookup, stacking, persistence or the POS.
- **Cart-level step in CartEngine**: a new contract run once after all cart lines are built (on every cart read and at locked checkout read), seeing the whole list of lines. The existing per-line price-adjuster hook is retired from product-offers (percent/fixed become offer types under the engine).
- **Engine rules**: load offers valid now; for each, the type proposes discounts; group proposals per product; keep exactly one offer per product (all its lines) — the one with the biggest total discount. Write the result into each line's existing `offerDiscount` / `offerLabel`. Never take a line below zero.
- **Buy X get Y calculation**: only product lines (not packages), not weighed products. Count units per product (or per product + variant when the sizes-together switch is off). Rewards = floor(units / (buy + get)) × get, capped by the optional maximum. Reward units are the cheapest units by unit price (variant price, or sale price when present; extras excluded). Discount per reward unit = unit price − reward price (fixed price), = unit price (free), or unit price × % (percent), never negative.
- **Coupons**: a cart line carries a flag saying an applied offer forbids coupons. The coupon check (validate endpoint and order placement) refuses any coupon when any line has an applied offer with works-with-coupons off, with message «لا يمكن استخدام كوبون مع عرض "…"». When the offer allows coupons, coupons apply to the post-offer amount as today. The checkout page drops an already-applied coupon and shows the message when a re-check refuses it.
- **Storefront**: product resource exposes the valid offers (label, type, badge text) as today; the cart line exposes offer discount and label as today plus an optional "almost there" hint (units needed, reward text) when the customer is exactly one unit short. Strings go through translation keys in both locales.
- **POS**: no change. The order payload discount stays coupon discount + sum of line offer discounts.
- **Plugin**: id stays `product-offers`; admin navigation label «العروض». Offers are edited on their own resource; the product form keeps a read-only list of offers covering the product.
- **Delivery in two PRs**: PR 1 = engine, offers table, migration, percent/fixed as offer types, coupon switch, no visible change for current offers. PR 2 = buy X get Y type, hint, badges.

## Testing Decisions

- Test external behaviour only, through the **storefront HTTP API** (add to cart, read cart, validate coupon, place order) and the **POS payload builder**; this is the one main seam. Admin screens are tested through the Filament resource with Livewire, as today.
- PR 1 must keep every existing ProductOffers test green after rewriting their setup to the new table, plus: data migration of an old rule, works-with-coupons off refusing a coupon, biggest-discount-wins between two offers on one product.
- PR 2 scenarios: 4 of one product → cheapest unit at 1 EGP; 3 + 1 different product → nothing; 8 → 2 rewards; 7 → 1; max rewards cap; two sizes counted together vs switch off; free and percent rewards; weighed product and package ignored; sale price on paid units; extras on reward unit at full price; one unit short hint; coupon refused only when a reward is given; coupon removed when offer kicks in; order item records discount/label; POS payload discount and total.
- Prior art: tests/Feature/ProductOffers/ProductOffersTest.php (cart API + POS payload + Filament), tests/Feature/CouponsPromotions/* and tests/Feature/CategoryCouponCheckoutTest.php (coupon checks), tests/e2e/plugins/product-offers (live storefront).

## Out of Scope

- Per-branch offers (later, with the branch picker work).
- An offer type for weighed products (later, as its own type).
- "Any mix of products" buy X get Y.
- Showing the offer name on the POS receipt.
- Auto-adding the reward item to the cart.
- Offers on combo packages.

## Further Notes

- Glossary terms added: offer, offer type, buy X get Y, reward unit, sale price (.workspace/GLOSSARY.md).
- Deploy needs `tenants:plugin:migrate --force`.
- Docs: update the Arabic admin guide page for offers and the developer handbook page for cart price adjustment; CHANGELOG line per PR.
