import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  ctl,
  seed,
  waitFor,
  waitForOrderSent,
  type PosOrder,
  type SiteOrder,
} from './support/ctl.js';
import { placeOrder, siteFetch } from './support/site-api.js';

type WebsiteSyncState = {
  available: boolean;
  paused: boolean;
  paused_reason: string | null;
  pending: number;
  failed: number;
  last_error: string | null;
};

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

  // ADR 0002: the cashier's change always commits on the POS. A wrong token pauses the
  // website sync queue (banner) instead of rolling back; fixing the token resumes it.
  test('S7 wrong integration token keeps the POS status, pauses the sync, and catches up after the fix', async ({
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

      const moved = await ctl<{ status: string; website_sync: WebsiteSyncState }>('status', posOrder.id, 'processing');
      expect(moved.status).toBe('processing');
      expect(moved.website_sync.paused).toBe(true);
      expect(moved.website_sync.pending).toBeGreaterThanOrEqual(1);

      expect((await ctl<PosOrder>('web-order', orderNumber)).status).toBe('processing');
      expect((await ctl<SiteOrder>('order', orderNumber)).status).toBe('pending');
    } finally {
      await ctl('pos-integration-token', origToken || 'restore');
    }

    // Saving the corrected settings resumes the queue and the website catches up.
    const resumed = await ctl<WebsiteSyncState>('website-sync-resume');
    expect(resumed.paused).toBe(false);
    expect((await ctl<SiteOrder>('order', orderNumber)).status).toBe('processing');
  });

  test('S8 website down keeps the POS status and the website catches up once it is back', async ({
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

      const moved = await ctl<{ status: string; website_sync: WebsiteSyncState }>('status', posOrder.id, 'processing');
      expect(moved.status).toBe('processing');
      expect(moved.website_sync.pending).toBeGreaterThanOrEqual(1);
      expect((await ctl<PosOrder>('web-order', orderNumber)).status).toBe('processing');
    } finally {
      await ctl('site-up');
    }

    // Warm up the newly started PHP container before the POS sends again.
    await app.open('/');
    await siteFetch(browser, '/api/tenant/auth/user');

    // Inside Docker a stopped site looks like an unknown host, so the queue may be paused;
    // --probe re-tests it now instead of waiting for the 15-minute re-test.
    const run = await waitFor(async () => {
      const state = await ctl<WebsiteSyncState & { sent: number }>('website-sync-run', '--probe');
      return state.pending === 0 ? state : null;
    }, 60_000, 3_000);
    expect(run.paused).toBe(false);
    expect((await ctl<SiteOrder>('order', orderNumber)).status).toBe('processing');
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
