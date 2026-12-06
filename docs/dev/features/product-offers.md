# Product offers and minimum order quantity

## Overview

Two independent product-level controls:

- **Offer rules** (plugin `product-offers`): a percentage or fixed discount on one product, optionally valid only between two dates and/or only from a given quantity. Offers apply automatically in the cart and at checkout and show on the product page.
- **Minimum order quantity** (plugin `catalog-products`, field `products.min_order_quantity`): the smallest quantity of a product a customer may order. It has nothing to do with offers.

**Status:** live · **Plugin:** `product-offers` ([plugin.json](../../../app/Plugins/ProductOffers/plugin.json)) · **Depends on:** catalog-products, cart-engine · **Related:** [Cart](cart.md), [Coupons](coupons.md), [POS integration](pos-integration.md)

## How to use

### Store admin: offers

Product form › **العروض** tab › **إضافة عرض**. Each rule has:

| Field (Arabic label) | Meaning |
| --- | --- |
| نص العرض | Optional customer-facing text; generated when empty («خصم 20%», «خصم 10% عند طلب 2 أو أكثر») |
| نوع الخصم / قيمة الخصم | Percentage (1–100) or a fixed amount off **each unit** |
| الحد الأدنى للكمية لتفعيل العرض | `1` = any quantity, `2` = from two units |
| يبدأ في / ينتهي في | Optional validity window |
| مفعّل | Switch |

Examples: "20% off until Friday 23:59" is one rule with `ends_at`. "Buy 2 or more and get 25% off" is one rule with `min_quantity = 2`. Both can exist together.

**Rule choice.** Offers never stack. Among the rules that are active, inside their window and whose minimum quantity the line reaches, the one that takes the most money off wins. The static «السعر بعد الخصم» is the starting price; offers are applied on top of it (and on the chosen variant's price).

### Store admin: minimum order quantity

Product form › **التسعير والتنويعات** › **الحد الأدنى لكمية الطلب** (default 1). Hidden for products sold by weight, which are ordered in weight packs and have no quantity minimum.

### Customer

The product page lists the offers valid now (with the end date) and the minimum order quantity. The quantity stepper starts at the minimum and cannot go below it; the cart lines work the same way. A cart line with an offer shows the offer text and the pre-offer total struck through.

## How it works

```mermaid
flowchart LR
  req[Cart read / add / update] --> cs[CartService.buildCartLine]
  cs --> calc[CartPriceCalculator: list subtotal]
  calc --> adj{{cart-engine.price-adjusters}}
  adj --> po[ProductOfferPriceAdjuster]
  po --> res[ProductOfferResolver.bestFor]
  res --> line[CartLine: subtotal net of offerDiscount]
  line --> order[Order items: total, offer_discount, offer_label]
  order --> pos[POS payload: discount = order discount + offer discounts]
```

- **Pricing is recomputed on every cart read**, so an offer that expired or started between add-to-cart and checkout is reflected immediately; checkout uses the same lines. Nothing about offers is trusted from the client.
- **Quantity for a tier** is the line quantity (units for normal products, the weight multiplier for weighed products). It is counted per cart line, not across lines of the same product with different options.
- **Extras are never discounted.** Percentage and fixed offers apply to the product (or variant) unit price only; a fixed amount is capped at the unit price. For weighed products a fixed amount is taken off per kg.
- `CartLine.subtotal` is already net of `offerDiscount`, so the coupon pipes, minimum order check, tax, service and delivery fees all see the discounted amount; coupons stack on top of offers.
- **Orders.** `order_items.total` is the discounted line total; `order_items.offer_discount` and `offer_label` record what the offer took off (snapshots, they do not change later).
- **POS.** The POS prices items at its own list prices and uses the website `total`. The payload `discount` field is the order discount (coupon) **plus** the sum of `offer_discount`, so the POS computes a zero price gap for an intended offer and shows the discount on the order, instead of raising «فرق سعر بين الموقع ونقطة البيع».
- **Minimum quantity** is enforced in `CartService::addItem` / `updateItem` (`ProductValidator::validateQuantity`, 422 with a quantity error) and again at checkout by `ValidateMinimumQuantityPipe` (priority 205) for carts that predate a raised minimum.

### Extension point

`cart-engine.price-adjusters` (contract `CartLinePriceAdjuster`): any plugin may reduce a product line's price. The first adjuster that returns a discount wins.

### Data

Tenant table `product_offer_rules` (`product_id`, `label`, `discount_type`, `discount_value`, `min_quantity`, `starts_at`, `ends_at`, `is_active`); `products.min_order_quantity`; `order_items.offer_discount`, `order_items.offer_label`. Run `php artisan tenants:plugin:migrate --force` after deploying.

## Configuration

Activate `product-offers` for the store in the plugin marketplace. No settings. Dates use the application timezone.

## Testing

- Automated: [ProductOffersTest](../../../tests/Feature/ProductOffers/ProductOffersTest.php), [MinimumOrderQuantityTest](../../../tests/Feature/ProductOffers/MinimumOrderQuantityTest.php).
- Browser: [tests/e2e/plugins/product-offers](../../../tests/e2e/plugins/product-offers) against the `e2e` tenant (fixtures: products 901 and 902 in `E2eSeeder`). In sandboxes without Playwright's browser download set `E2E_CHROMIUM_PATH`.
- Manual: create a 20% rule ending in a few minutes, add the product, watch the cart line lose the offer after the end time; set a minimum of 3 and try to add 2.

## Troubleshooting

| Symptom | Likely cause | Check | Fix |
| --- | --- | --- | --- |
| Offer not applied | Plugin inactive, rule off, outside its window, or quantity below the tier | `tenant:plugin:list`, rule dates | Activate / fix the rule |
| Two offers, only one applies | By design: the biggest discount wins | n/a | Combine into one rule |
| POS shows a price gap on an offer order | POS not yet on the build that reads `discount` | POS payload `order.discount` | Update the POS |

## History

- Unreleased: product offer rules and per-product minimum order quantity.
