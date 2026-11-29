import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  ctl,
  seed,
  waitForOrderSent,
  type PosOrder,
  type SiteOrder,
} from './support/ctl.js';
import { placeOrder, siteFetch } from './support/site-api.js';

describe('status sync S1-S10', () => {
  test('S1 accept on POS moves website order to processing and displays Arabic labels', async ({
    app,
    browser,
    screen,
  }) => {
    const s = seed();
    const { orderId, orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', posOrder.id, 'processing');

    const siteOrder = await ctl<SiteOrder>('order', orderNumber);
    expect(siteOrder.status).toBe('processing');

    await app.open(`/orders/${orderId}`);
    const badge = screen.getByTestId('order-status-badge');
    await badge.waitFor();
    const badgeText = (await badge.textContent())?.trim() ?? '';
    expect(badgeText).toBe('قيد المعالجة');

    const timeline = screen.getByTestId('order-status-timeline');
    const timelineText = (await timeline.textContent())?.trim() ?? '';
    expect(timelineText).toContain('قيد التحضير');
  });

  test('S2 out_for_delivery on POS updates website order and badge', async ({
    app,
    browser,
    screen,
  }) => {
    const s = seed();
    const { orderId, orderNumber } = await placeOrder(app, browser, {
      type: 'web_delivery',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', posOrder.id, 'processing');
    await ctl('status', posOrder.id, 'out_for_delivery');

    const siteOrder = await ctl<SiteOrder>('order', orderNumber);
    expect(siteOrder.status).toBe('out_for_delivery');

    await app.open(`/orders/${orderId}`);
    const badge = screen.getByTestId('order-status-badge');
    await badge.waitFor();
    expect((await badge.textContent())?.trim()).toBe('خارج للتوصيل');
  });

  test('S3 completing a COD delivery order marks website completed and payment completed', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_delivery',
      payment_method: 'cod',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', posOrder.id, 'processing');
    await ctl('status', posOrder.id, 'out_for_delivery');
    await ctl('status', posOrder.id, 'completed');

    const siteOrder = await ctl<SiteOrder>('order', orderNumber);
    expect(siteOrder.status).toBe('completed');
    expect(siteOrder.payment_status).toBe('completed');
  });

  test('S4 takeaway order completes straight from processing without 409', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_takeaway',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', posOrder.id, 'processing');
    await ctl('status', posOrder.id, 'completed');

    const siteOrder = await ctl<SiteOrder>('order', orderNumber);
    expect(siteOrder.status).toBe('completed');
  });

  test('S5 reject/cancel on POS moves website order to cancelled', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', posOrder.id, 'cancelled');

    const siteOrder = await ctl<SiteOrder>('order', orderNumber);
    expect(siteOrder.status).toBe('cancelled');
  });

  test('S6 editing order lines on POS after accept (OPEN: website sync behavior)', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', posOrder.id, 'processing');

    const beforeSite = await ctl<SiteOrder>('order', orderNumber);
    const updatedPos = await ctl<PosOrder>('pos-edit-items', posOrder.id, 'E2E-LATTE', 1);
    const afterSite = await ctl<SiteOrder>('order', orderNumber);

    expect(updatedPos.lines).toHaveLength(2);
    // OPEN QUESTION: whether OrderService::updateOrderItems pushes edited lines/totals back to website.
    console.log(
      `[S6 OPEN] beforeSiteTotal=${beforeSite.total} afterSiteTotal=${afterSite.total} posUpdatedSubTotal=${updatedPos.sub_total} posUpdatedTotal=${updatedPos.total}`,
    );
  });

  test('S7 wrong integration token on POS is rejected by website and rolls back POS status', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const { token: origToken } = await ctl<{ token: string }>('pos-integration-token');
    try {
      await ctl('pos-integration-token', 'wrong-integration-token');

      let failedErr = '';
      try {
        await ctl('status', posOrder.id, 'processing');
      } catch (err) {
        failedErr = err instanceof Error ? err.message : String(err);
      }
      expect(failedErr).not.toBe('');

      const posAfter = await ctl<PosOrder>('web-order', orderNumber);
      const siteAfter = await ctl<SiteOrder>('order', orderNumber);
      expect(posAfter.status).toBe('pending');
      expect(siteAfter.status).toBe('pending');
    } finally {
      await ctl('pos-integration-token', origToken || 'restore');
    }
  });

  test('S8 website down rolls back POS status update without queuing; recovers on retry after site-up', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    try {
      await ctl('site-down');

      let failedErr = '';
      try {
        await ctl('status', posOrder.id, 'processing');
      } catch (err) {
        failedErr = err instanceof Error ? err.message : String(err);
      }
      expect(failedErr).not.toBe('');

      const posWhileDown = await ctl<PosOrder>('web-order', orderNumber);
      expect(posWhileDown.status).toBe('pending');
    } finally {
      await ctl('site-up');
    }

    // Warm up the newly started PHP container before POS's 5s callback timeout hits it.
    await app.open('/');
    await siteFetch(browser, '/api/tenant/auth/user');

    // Because POS rolled back the update rather than queuing it, website remains pending after site-up
    // until cashier retries the action.
    const siteAfterUp = await ctl<SiteOrder>('order', orderNumber);
    expect(siteAfterUp.status).toBe('pending');

    await ctl('status', posOrder.id, 'processing');
    const siteAfterRetry = await ctl<SiteOrder>('order', orderNumber);
    expect(siteAfterRetry.status).toBe('processing');
  });

  // Bug: OrderReturnService::processReturn (larament/app/Services/Orders/OrderReturnService.php:132)
  // dispatches internal OrderReturned without calling WebApiService::notifyWebOrderWithStatus()
  // (WebApiService.php:544), and OrderStatusController.php:39 / OrderStatus enum have no returned status.
  test.fail(
    'S9 [expected-fail: POS return does not notify website] completed order return updates website payment/status',
    async ({ app, browser }) => {
      const s = seed();
      const { orderNumber } = await placeOrder(app, browser, {
        type: 'web_delivery',
        payment_method: 'cod',
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });

      await waitForOrderSent(orderNumber);
      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      await ctl('status', posOrder.id, 'processing');
      await ctl('status', posOrder.id, 'out_for_delivery');
      await ctl('status', posOrder.id, 'completed');

      const retRes = await ctl<{ return_status: string; total_refund: number }>(
        'pos-return',
        posOrder.id,
      );
      expect(retRes.return_status).toBe('full_return');
      expect(retRes.total_refund).toBeGreaterThan(0);

      const siteAfter = await ctl<SiteOrder>('order', orderNumber);
      expect(siteAfter.payment_status).toBe('refunded');
    },
  );

  test('S10 resend after POS already advanced status catches website up step by step', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_delivery',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    await ctl('status', posOrder.id, 'processing');
    await ctl('status', posOrder.id, 'out_for_delivery');

    const resetSite = await ctl<SiteOrder>('reset-order-sync', orderNumber);
    expect(resetSite.status).toBe('pending');
    expect(resetSite.pos_status).toBe('failed');

    const resendRes = await ctl<{ pos_status: string }>('resend', orderNumber);
    expect(resendRes.pos_status).toBe('sent');

    const caughtUp = await ctl<SiteOrder>('order', orderNumber);
    expect(caughtUp.status).toBe('out_for_delivery');
    expect(caughtUp.status_events).toEqual([
      { from_status: 'pending', to_status: 'processing', source: 'integration' },
      { from_status: 'processing', to_status: 'out_for_delivery', source: 'integration' },
    ]);
  });
});
