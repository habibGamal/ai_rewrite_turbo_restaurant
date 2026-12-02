import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  assertPosTotalsMatch,
  ctl,
  seed,
  waitForOrderSent,
  type CatalogDiffResult,
  type PosOrder,
  type SiteOrder,
  type SiteProduct,
} from './support/ctl.js';
import {
  addCartItem,
  ensureLoggedIn,
  placeOrder,
  siteFetch,
  validateCoupon,
} from './support/site-api.js';

describe('pricing P1-P7', () => {
  test('P1 percentage coupon E2E-PCT10 matches discount on POS', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      coupon_code: 'E2E-PCT10',
      items: [{ product_id: s.site.products.espresso.id, quantity: 2 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(siteOrder.coupon_code).toBe('E2E-PCT10');
    expect(siteOrder.discount).toBeCloseTo(33.2, 2);
    expect(posOrder.discount).toBeCloseTo(siteOrder.discount, 2);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('P2 fixed coupon E2E-FIX20 matches discount on POS and never drops below zero', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const normal = await placeOrder(app, browser, {
      coupon_code: 'E2E-FIX20',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const normalSite = await waitForOrderSent(normal.orderNumber);
    const normalPos = await ctl<PosOrder>('web-order', normal.orderNumber);
    expect(normalSite.discount).toBe(20);
    expect(normalPos.discount).toBe(20);
    assertPosTotalsMatch(normalSite, normalPos);

    const cheap = await placeOrder(app, browser, {
      type: 'web_takeaway',
      coupon_code: 'E2E-FIX20',
      items: [{ product_id: s.site.products.water.id, quantity: 1 }],
    });

    const cheapSite = await waitForOrderSent(cheap.orderNumber);
    const cheapPos = await ctl<PosOrder>('web-order', cheap.orderNumber);
    expect(cheapSite.sub_total).toBe(10);
    expect(cheapSite.total).toBe(0);
    expect(cheapPos.total).toBe(0);
    assertPosTotalsMatch(cheapSite, cheapPos);
  });

  test('P3 category coupon E2E-CAT discounts only Espresso category lines', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_takeaway',
      coupon_code: 'E2E-CAT',
      items: [
        { product_id: s.site.products.espresso.id, quantity: 1 },
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.small.id,
          quantity: 1,
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    // 15% of Espresso (166) = 24.90; Juice Small (40) is in E2E Juices and stays full price.
    expect(siteOrder.discount).toBeCloseTo(24.9, 2);
    expect(posOrder.discount).toBeCloseTo(24.9, 2);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('P4 invalid coupons are rejected and no order is created', async ({ app, browser }) => {
    const s = seed();
    const beforeLast = await ctl<SiteOrder>('last-order').catch(() => null);

    await ensureLoggedIn(app, browser);
    await addCartItem(browser, { product_id: s.site.products.espresso.id, quantity: 1 });

    const invalidCoupons = [
      { code: 'E2E-OLD', id: s.site.coupons['E2E-OLD'].id },
      { code: 'E2E-USED', id: s.site.coupons['E2E-USED'].id },
      { code: 'E2E-MIN500', id: s.site.coupons['E2E-MIN500'].id },
    ];

    for (const c of invalidCoupons) {
      const valRes = await validateCoupon(browser, {
        code: c.code,
        address_id: s.site.addresses.main.id,
      });
      expect(valRes.status).toBe(422);

      const placeRes = await siteFetch<{ success: boolean; message?: string }>(
        browser,
        '/api/orders/place',
        {
          method: 'POST',
          json: {
            branch_id: s.site.branches.main.id,
            type: 'web_delivery',
            address_id: s.site.addresses.main.id,
            payment_method: 'cod',
            coupon_id: c.id,
          },
        },
      );
      expect(placeRes.status).toBe(422);
    }

    const afterLast = await ctl<SiteOrder>('last-order').catch(() => null);
    expect(afterLast?.id ?? null).toBe(beforeLast?.id ?? null);
  });

  test('P4b expired coupon shows an Arabic message at checkout', async ({
    app,
    browser,
    screen,
  }) => {
    const s = seed();
    await ensureLoggedIn(app, browser);
    await addCartItem(browser, { product_id: s.site.products.espresso.id, quantity: 1 });

    await app.open('/checkout');
    const couponInput = screen.getByTestId('coupon-input');
    await couponInput.waitFor();
    await couponInput.fill('E2E-OLD');
    await screen.getByTestId('coupon-apply-button').tap();

    const errorEl = screen.getByTestId('coupon-error-message');
    await errorEl.waitFor();
    const message = (await errorEl.textContent())?.trim() ?? '';
    expect(message).toBe('انتهت صلاحية هذا الكوبون.');
  });

  // Fixed in turbo_tenant PR #19: coupon rule messages come from translation files and the
  // storefront API answers in Arabic (Accept-Language).
  test(
    'P4c used-up and below-minimum coupon messages show in Arabic at checkout',
    async ({ app, browser, screen }) => {
      const s = seed();
      await ensureLoggedIn(app, browser);
      await addCartItem(browser, { product_id: s.site.products.espresso.id, quantity: 1 });

      const couponInput = screen.getByTestId('coupon-input');
      const applyBtn = screen.getByTestId('coupon-apply-button');
      const errorEl = screen.getByTestId('coupon-error-message');
      const nonArabic: string[] = [];

      for (const code of ['E2E-USED', 'E2E-MIN500']) {
        await app.open('/checkout');
        await couponInput.waitFor();
        await couponInput.fill(code);
        await applyBtn.tap();
        await errorEl.waitFor();
        const message = (await errorEl.textContent())?.trim() ?? '';
        console.log(`[P4c] ${code}: visible="${message}"`);
        if (!/[\u0600-\u06FF]/.test(message)) {
          nonArabic.push(`${code}: ${message}`);
        }
      }

      expect(nonArabic).toEqual([]);
    },
  );

  test('P5 coupon + delivery fee + COD fee match POS total to the piastre', async ({ app, browser }) => {
    const s = seed();
    try {
      await ctl('site-setting', 'cod_fee', '12');

      const { orderNumber } = await placeOrder(app, browser, {
        type: 'web_delivery',
        payment_method: 'cod',
        address_id: s.site.addresses.main.id,
        coupon_code: 'E2E-PCT10',
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });

      const siteOrder = await waitForOrderSent(orderNumber);
      const posOrder = await ctl<PosOrder>('web-order', orderNumber);

      expect(siteOrder.discount).toBeCloseTo(16.6, 2);
      expect(siteOrder.delivery_fee).toBe(20);
      expect(siteOrder.service).toBe(12);
      expect(siteOrder.total).toBeCloseTo(181.4, 2);
      expect(posOrder.service).toBe(32);
      assertPosTotalsMatch(siteOrder, posOrder);
    } finally {
      await ctl('site-setting', 'cod_fee', '0');
    }
  });

  // ADR 0001: after accept, a cashier discount on a cash order reaches the website total.
  test('P6 cashier discount on POS after accept updates the website total', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const initialPos = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', initialPos.id, 'processing');

    const updatedPos = await ctl<PosOrder>('pos-discount', initialPos.id, 30, 'value');
    expect(updatedPos.total).toBeLessThan(initialPos.total);

    const afterSite = await ctl<SiteOrder>('order', orderNumber);
    expect(afterSite.total).toBeCloseTo(updatedPos.total, 2);
    expect(afterSite.discount).toBeCloseTo(updatedPos.discount, 2);
  });

  // ADR 0003: a price change on the products-source POS is pushed to the website, so the
  // next order carries no price gap (web_pos_diff = 0).
  test('P7 POS price change reaches the website and the next order has no price gap', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const espressoId = s.site.products.espresso.id;
    try {
      await ctl('product-price', 'E2E-ESPRESSO', 199);

      const pushed = await ctl<SiteProduct>('product', espressoId);
      expect(pushed.base_price).toBe(199);
      const diff = await ctl<CatalogDiffResult>('catalog-diff');
      expect(diff.items.find((item) => item.posRef === 'E2E-ESPRESSO')).toBeUndefined();

      const { orderNumber } = await placeOrder(app, browser, {
        items: [{ product_id: espressoId, quantity: 1 }],
      });
      const siteOrder = await waitForOrderSent(orderNumber);
      const posOrder = await ctl<PosOrder>('web-order', orderNumber);

      expect(siteOrder.sub_total).toBe(199);
      expect(posOrder.lines[0]?.price).toBe(199);
      expect(posOrder.web_pos_diff).toBe(0);
      assertPosTotalsMatch(siteOrder, posOrder);
    } finally {
      await ctl('product-price', 'E2E-ESPRESSO', 166);
    }
    expect((await ctl<SiteProduct>('product', espressoId)).base_price).toBe(166);
  });
});
