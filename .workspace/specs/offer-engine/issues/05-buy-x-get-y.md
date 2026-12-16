# 05: Buy X get Y

**What to build:** A new **offer type** **buy X get Y** («اشترِ X واحصل على Y»). Settings: buy quantity, get quantity, reward (fixed price, free, or percent off), optional maximum rewards per order, and «احتساب المقاسات معًا» (on by default). Units are counted per **product** (or per product + size when the switch is off). Rewards = floor(units / (buy + get)) × get, capped by the maximum. The cheapest units become **reward units**; unit price is the variant price or **sale price** when present, extras excluded and charged normally. Weighed products and combo packages never count; the product picker hides weighed products. The discount appears on the cart line with the offer name, is saved on the order item, and reaches the POS inside the order discount.

**Blocked by:** 03.

**Status:** ready-for-agent

- [ ] 4 of one product → cheapest unit at 1 EGP; 3 + 1 of another product → nothing.
- [ ] 8 units → 2 rewards; 7 → 1; maximum caps the count.
- [ ] Two sizes counted together with the switch on, separately with it off; cheapest size gets the reward.
- [ ] Free and percent rewards; reward never makes a line negative.
- [ ] Sale price used for paid units; extras on the reward unit at full price.
- [ ] Weighed products and packages ignored.
- [ ] Order item records offer discount and label; POS payload discount = coupon + offer discounts and total matches.
- [ ] Competes with other offers under "biggest wins" (ticket 03) and respects the coupon switch (ticket 04).
- [ ] Docs + CHANGELOG.
