# 04: "Works with coupons" switch

**What to build:** Every **offer** has a switch «يمكن استخدامه مع الكوبونات» (migrated offers: on). When an offer with the switch off actually takes money off a cart line, the order cannot use any **coupon**: checking a code refuses it with «لا يمكن استخدام كوبون مع عرض "…"», and placing the order refuses it too. If a coupon was already applied and such an offer starts applying, checkout drops the coupon and shows the message. An offer that covers a product but gives nothing yet does not block coupons. With the switch on, coupons apply to the post-offer amount as today.

**Blocked by:** 02.

**Status:** ready-for-agent

- [ ] Coupon check endpoint refuses any coupon when a line has an applied offer with the switch off, naming the offer.
- [ ] Order placement refuses the same case (no bypass by skipping the check).
- [ ] Checkout page removes an applied coupon on refusal and shows the message (both locales via translation keys).
- [ ] Covered-but-no-discount does not block coupons.
- [ ] Switch on keeps today's coupon behaviour (existing coupon tests pass).
- [ ] Docs + CHANGELOG.
