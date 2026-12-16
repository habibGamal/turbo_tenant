# Offer engine: one offers table with pluggable offer types

Habib wants to add new kinds of offers at any time (buy X get Y now, weighed-item offers later). We replace `product_offer_rules` with one `offers` table holding the shared fields (name, coverage, dates, on/off, coupon switch) plus a `type` and per-type `settings`, and each **offer type** is a strategy class registered through a plugin tag. A cart-level step sees the whole cart, asks each valid offer's type what to take off, and keeps one offer per product line (the biggest total discount wins). Existing percent/fixed rules become the first two offer types, migrated with no customer-visible change.

## Considered Options

- Keep `product_offer_rules` and add a second table for new types: rejected, two systems to maintain forever.
- Keep the per-line `cart-engine.price-adjusters` hook only: rejected, buy X get Y must count units across lines (sizes of one product sit on separate lines).

## Consequences

- Strategies only decide the discount; dates, coverage, stacking, saving and the POS payload stay in the engine.
- The discount still lands in each line's `offerDiscount`, so the POS payload and order items need no change.
- The plugin id stays `product-offers` (renaming would break stores that have it switched on); the admin shows «العروض».
