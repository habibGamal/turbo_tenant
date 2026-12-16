# 03: Coverage and "biggest wins"

**What to build:** An **offer** can cover all products, chosen categories, or chosen products. When more than one offer fits the same **product**, exactly one applies to all of that product's lines: the one that takes the most money off in total (coupons not counted). No priority field.

**Blocked by:** 02.

**Status:** ready-for-agent

- [ ] Admin can choose coverage all / categories / products; categories include their products as the storefront groups them.
- [ ] An all-products 10% offer and a 20% offer on one product: that product gets 20%, others get 10%.
- [ ] Ties resolve the same way on every cart read (stable order).
- [ ] Storefront product resource lists the offers valid now for each product, whatever the coverage mode.
- [ ] Docs + CHANGELOG.
