# 01: Whole-cart offer step (prep)

**What to build:** CartEngine gains one step that runs after every cart line is built and sees the whole cart, so an **offer** can look across lines. Today's percent and fixed **offers** are routed through this step instead of the per-line price adjuster. Customers see exactly the same prices, labels, orders and POS payload as before.

**Blocked by:** None (can start immediately).

**Status:** ready-for-agent

- [ ] Cart read and locked checkout read both run the whole-cart step once, after all lines are built.
- [ ] The step writes each line's existing offer discount and offer label; a line never goes below zero.
- [ ] Today's per-line offer behaviour is unchanged (every existing ProductOffers test passes without changing expectations).
- [ ] The per-line price adjuster hook is no longer used by product-offers.
- [ ] Developer handbook page for cart pricing describes the new step; CHANGELOG line.
