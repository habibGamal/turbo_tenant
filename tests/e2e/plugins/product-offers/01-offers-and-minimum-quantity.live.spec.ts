import { test, expect } from '../../helpers/live-fixture';
import { pricePattern } from '../../helpers/price';

// Fixtures (E2eSeeder): product 901 "E2E Offer Mug" costs 100 with a 10% offer (any quantity),
// a 25% offer from 2 units and an expired 90% offer; product 902 "E2E Bulk Cup" costs 50 with a minimum order quantity of 3.
test.describe('ProductOffers Suite 01: offers and minimum order quantity', () => {
  test('shows only the offers valid now on the product page', async ({ page }) => {
    await page.goto('/products/901', { waitUntil: 'domcontentloaded' });
    await page.waitForResponse(r => r.url().includes('/api/catalog-products/901') && r.status() === 200);

    const offers = page.getByTestId('product-offer');
    await expect(offers).toHaveCount(2);
    await expect(offers.first()).toContainText('10%');
    await expect(page.getByTestId('product-offers')).not.toContainText('90%');
  });

  test('applies the best offer in the cart and moves to the bigger tier at quantity 2', async ({ page, theme }) => {
    await page.goto('/products/901', { waitUntil: 'domcontentloaded' });
    await page.waitForResponse(r => r.url().includes('/api/catalog-products/901') && r.status() === 200);

    await Promise.all([
      page.waitForResponse(r => r.url().includes('/api/cart/items') && r.status() === 201),
      theme.catalog.getDetailAddToCartButton().click(),
    ]);

    await theme.cart.open();
    const item = theme.cart.getItem(0);
    await expect(item).toBeVisible();
    // 1 x 100 with the 10% offer = 90
    await expect(item.getByTestId('cart-item-offer')).toContainText('10%');
    await expect(theme.cart.getSubtotal()).toContainText(pricePattern(90));

    await Promise.all([
      page.waitForResponse(r => r.url().includes('/api/cart/items/') && r.status() === 200),
      theme.cart.getQuantityIncrementButton(item).click(),
    ]);
    // 2 x 100 with the 25% offer (not stacked with 10%) = 150
    await expect(item.getByTestId('cart-item-offer')).toContainText('25%');
    await expect(theme.cart.getSubtotal()).toContainText(pricePattern(150));
  });

  test('starts at the minimum quantity and cannot go below it', async ({ page, theme }) => {
    await page.goto('/products/902', { waitUntil: 'domcontentloaded' });
    await page.waitForResponse(r => r.url().includes('/api/catalog-products/902') && r.status() === 200);

    await expect(theme.catalog.getQuantityValue()).toHaveText('3');
    await expect(theme.catalog.getQuantityDecrementButton()).toBeDisabled();

    await Promise.all([
      page.waitForResponse(r => r.url().includes('/api/cart/items') && r.status() === 201),
      theme.catalog.getDetailAddToCartButton().click(),
    ]);

    await theme.cart.open();
    const item = theme.cart.getItem(0);
    await expect(item).toBeVisible();
    await expect(theme.cart.getSubtotal()).toContainText(pricePattern(150));
    await expect(theme.cart.getQuantityDecrementButton(item)).toBeDisabled();
  });
});
