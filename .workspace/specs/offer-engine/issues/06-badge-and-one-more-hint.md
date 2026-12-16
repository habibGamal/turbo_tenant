# 06: Badge and "one more" hint

**What to build:** Customers see the **offer** name as a badge on the product card and product page. The name is built from the settings (e.g. «اشترِ 3 والرابعة بجنيه») unless the admin typed one. When the cart is exactly one unit short of a **buy X get Y** reward for a product, the cart shows a hint such as «أضف قطعة واحدة لتحصل عليها بجنيه». Nothing is ever added to the cart automatically.

**Blocked by:** 05.

**Status:** ready-for-agent

- [ ] Auto label correct for fixed price, free and percent rewards and for get quantity > 1; admin label overrides it.
- [ ] Badge on product card and product page (all themes keep their data-testid contracts).
- [ ] Hint shows only when exactly one unit short; disappears once the reward applies.
- [ ] Strings via translation keys in ar and en; RTL, dark mode, mobile-first.
- [ ] Live e2e spec under the product-offers plugin covers badge, hint and 1 EGP unit.
- [ ] Docs + CHANGELOG.
