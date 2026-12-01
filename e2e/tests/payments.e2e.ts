import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  assertPosTotalsMatch,
  ctl,
  seed,
  waitFor,
  waitForOrderSent,
  waitForQuickTriesEnd,
  type CallbackUrlResult,
  type DeliveryEligibilityResult,
  type PaymentEventsResult,
  type PosOrder,
  type SiteOrder,
  type WebhookReplayResult,
} from './support/ctl.js';
import {
  addCartItem,
  ensureLoggedIn,
  openPublicPage,
  placeOrder,
  runLostWebhookRecoveryProbe,
  siteFetch,
} from './support/site-api.js';
import {
  PAYMOB_CARD_SKIP_REASON,
  payWithPaymobTestCard,
  paymobCardTestsEnabled,
} from './support/paymob-card.js';

describe('payments Y1-Y11 (Paymob via ngrok + COD)', () => {
  test('Y1 COD order sends to POS immediately and marks payment completed when POS completes it', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_delivery',
      payment_method: 'cod',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const sent = await waitForOrderSent(orderNumber);
    expect(sent.payment_status).toBe('pending');
    expect(sent.order_pos_delivery?.attempts).toHaveLength(1);

    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    assertPosTotalsMatch(sent, posOrder);

    await ctl('status', posOrder.id, 'processing');
    await ctl('status', posOrder.id, 'out_for_delivery');
    await ctl('status', posOrder.id, 'completed');

    const completed = await ctl<SiteOrder>('order', orderNumber);
    expect(completed.status).toBe('completed');
    expect(completed.payment_status).toBe('completed');
  });

  test('Y2 Paymob test card succeeds, webhook marks order paid, POS receives once, and callback shows success', async ({
    app,
    browser,
    screen,
    agent,
  }) => {
    if (!paymobCardTestsEnabled()) {
      test.skip(true, PAYMOB_CARD_SKIP_REASON);
      return;
    }

    const s = seed();
    const placed = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      type: 'web_takeaway',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    expect(placed.requiresPayment).toBe(true);
    expect(placed.checkoutUrl).toBeTruthy();

    await payWithPaymobTestCard(browser, agent, placed.checkoutUrl!);

    await expect(browser).toHaveURL(new RegExp(`/orders/${placed.orderId}/payment/callback`));
    const paidOrder = await waitFor(async () => {
      const order = await ctl<SiteOrder>('order', placed.orderNumber);
      return order.payment_status === 'completed' ? order : null;
    }, 60_000);
    expect(paidOrder.payment_status).toBe('completed');

    await browser.reload();
    await expect(screen.getByRole('heading', /payment successful|تم الدفع بنجاح/i)).toBeVisible();

    const sent = await waitForOrderSent(placed.orderNumber);
    const count = await ctl<{ count: number }>('web-order-count', placed.orderNumber);
    expect(count.count).toBe(1);
    const posOrder = await ctl<PosOrder>('web-order', placed.orderNumber);
    assertPosTotalsMatch(sent, posOrder);
  });

  test('Y3 Paymob declined card leaves order unpaid and never sends to POS', async () => {
    // Checked both repos: D:\turbo_tenant\tests\e2e\plugins\order-management\19-paymob-sandbox.live.spec.ts
    // and docs/dev/integrations/paymob.md document only the success card env vars; no declined test card values exist.
    test.skip(
      true,
      'Paymob declined test card values are not documented in either repo (only success test card env vars exist in e2e/.env.e2e)',
    );
  });

  test('Y4 leaving Paymob checkout without paying keeps order pending and unsent without duplicate on retry', async ({
    app,
    browser,
    screen,
  }) => {
    const s = seed();
    const placed = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    expect(placed.requiresPayment).toBe(true);
    expect(placed.checkoutUrl).toBeTruthy();

    await browser.goto(placed.checkoutUrl!, { waitUntil: 'domcontentloaded' });
    await browser.waitForURL(/paymob\.com/, { timeout: 30_000 });

    // Customer closes/leaves Paymob checkout page and returns to the store without paying.
    await openPublicPage(browser, `/orders/${placed.orderId}`);
    await expect(screen.getByTestId('order-number-display')).toContainText(placed.orderNumber);

    const siteOrder = await ctl<SiteOrder>('order', placed.orderNumber);
    expect(siteOrder.payment_status).toBe('pending');
    expect(siteOrder.status).toBe('pending');
    expect(siteOrder.pos_status).toBe('not_ready');
    expect(siteOrder.paymob_order_id).toBeTruthy();
    expect(siteOrder.merchant_order_id).toBeTruthy();
    expect(siteOrder.order_pos_delivery).toBeNull();

    const posCount = await ctl<{ count: number }>('web-order-count', placed.orderNumber);
    expect(posCount.count).toBe(0);

    // Cart was cleared when the Paymob intention succeeded (PlaceOrderService.php:71),
    // so retrying /api/orders/place cannot accidentally create a duplicate order/intention.
    const cartRes = await siteFetch<{ data?: { items?: unknown[] } }>(browser, '/api/cart');
    expect(cartRes.ok).toBe(true);
    expect(cartRes.body.data?.items ?? []).toHaveLength(0);

    const retryPlace = await siteFetch(browser, '/api/orders/place', {
      method: 'POST',
      json: {
        branch_id: s.site.branches.main.id,
        type: 'web_takeaway',
        payment_method: 'card',
      },
    });
    expect(retryPlace.status).toBe(422);

    const lastOrder = await ctl<SiteOrder>('last-order');
    expect(lastOrder.order_number).toBe(placed.orderNumber);
  });

  test('Y5 redirect arriving before webhook shows pending then turns paid and sends once after webhook', async ({
    app,
    browser,
    screen,
  }) => {
    const s = seed();
    const placed = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const callback = await ctl<CallbackUrlResult>('callback-url', placed.orderNumber);
    await openPublicPage(browser, callback.url_path);
    await expect(browser).toHaveURL(new RegExp(`/orders/${placed.orderId}/payment/callback\\?status=pending`));
    await expect(
      screen.getByRole('heading', /جاري معالجة الدفع|Payment Processing|تأكيد الدفع/i),
    ).toBeVisible();

    const statusBefore = await siteFetch<{ data?: { is_paid?: boolean; order?: { payment_status?: string } } }>(
      browser,
      `/api/orders/${placed.orderId}/payment-status`,
    );
    expect(statusBefore.ok).toBe(true);
    expect(statusBefore.body.data?.is_paid).toBe(false);
    expect(statusBefore.body.data?.order?.payment_status).toBe('pending');

    const beforeWebhook = await ctl<SiteOrder>('order', placed.orderNumber);
    expect(beforeWebhook.payment_status).toBe('pending');
    expect(beforeWebhook.pos_status).toBe('not_ready');
    expect(beforeWebhook.order_pos_delivery).toBeNull();
    expect((await ctl<{ count: number }>('web-order-count', placed.orderNumber)).count).toBe(0);

    const replay = await ctl<WebhookReplayResult>('webhook-replay', placed.orderNumber);
    expect(replay.http_status).toBe(200);
    expect(replay.payment_status).toBe('completed');

    const sent = await waitForOrderSent(placed.orderNumber);
    expect(sent.payment_status).toBe('completed');
    expect((await ctl<{ count: number }>('web-order-count', placed.orderNumber)).count).toBe(1);

    const posOrder = await ctl<PosOrder>('web-order', placed.orderNumber);
    assertPosTotalsMatch(sent, posOrder);

    await openPublicPage(browser, `/orders/${placed.orderId}/payment/callback`);
    await expect(browser).toHaveURL(new RegExp(`/orders/${placed.orderId}/payment/callback\\?status=success`));
    await expect(screen.getByRole('heading', /تم الدفع بنجاح|Payment Successful/i)).toBeVisible();
  });

  test('Y6 duplicate webhook marks order paid once and sends to POS once without duplicate events', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const placed = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      items: [{ product_id: s.site.products.latte.id, quantity: 1 }],
    });

    const first = await ctl<WebhookReplayResult>('webhook-replay', placed.orderNumber);
    expect(first.http_status).toBe(200);
    expect(first.payment_status).toBe('completed');

    const second = await ctl<WebhookReplayResult>('webhook-replay', placed.orderNumber);
    expect(second.http_status).toBe(200);
    expect(second.payment_status).toBe('completed');

    const events = await ctl<PaymentEventsResult>('payment-events', placed.orderNumber);
    expect(events.count).toBe(1);
    expect(events.payment_status).toBe('completed');

    const sent = await waitForOrderSent(placed.orderNumber);
    expect(sent.order_pos_delivery?.attempts).toHaveLength(1);
    expect((await ctl<{ count: number }>('web-order-count', placed.orderNumber)).count).toBe(1);

    const posOrder = await ctl<PosOrder>('web-order', placed.orderNumber);
    assertPosTotalsMatch(sent, posOrder);
  });

  test('Y7 webhook with bad HMAC returns 400 and leaves order unpaid and unsent', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const placed = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const bad = await ctl<WebhookReplayResult>('webhook-replay', placed.orderNumber, '--bad-hmac');
    expect(bad.http_status).toBe(400);
    expect(bad.payment_status).toBe('pending');
    expect(typeof bad.body === 'object' && bad.body !== null ? bad.body.error : '').toBe(
      'Invalid webhook signature',
    );

    const siteOrder = await ctl<SiteOrder>('order', placed.orderNumber);
    expect(siteOrder.payment_status).toBe('pending');
    expect(siteOrder.pos_status).toBe('not_ready');
    expect(siteOrder.order_pos_delivery).toBeNull();

    const events = await ctl<PaymentEventsResult>('payment-events', placed.orderNumber);
    expect(events.count).toBe(0);
    expect((await ctl<{ count: number }>('web-order-count', placed.orderNumber)).count).toBe(0);
  });

  // turbo_tenant PR #20: the return page never trusts the redirect query string. A signed
  // success redirect for an order that was never paid leaves it pending (Paymob says "intended").
  test('Y8 signed success redirect without a real payment does not mark the order paid', async ({ app, browser }) => {
    const { after } = await runLostWebhookRecoveryProbe(app, browser, { viaPublicUrl: true });
    expect(after.payment_status).toBe('pending');
    expect(after.pos_status).toBe('not_ready');
    expect((await ctl<{ count: number }>('web-order-count', after.order_number)).count).toBe(0);
  });

  // turbo_tenant PR #20: the webhook is lost (here: rejected by a wrong HMAC secret), the
  // customer comes back, and the return page asks Paymob, which says paid.
  test('Y8b lost webhook: the return page asks Paymob and marks the card-paid order paid', async ({
    app,
    browser,
    agent,
  }) => {
    if (!paymobCardTestsEnabled()) {
      test.skip(true, PAYMOB_CARD_SKIP_REASON);
      return;
    }

    const s = seed();
    const placed = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      type: 'web_takeaway',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    try {
      await ctl('paymob-webhook', 'block');
      await payWithPaymobTestCard(browser, agent, placed.checkoutUrl!);
      await expect(browser).toHaveURL(new RegExp(`/orders/${placed.orderId}/payment/callback`));

      const paid = await waitFor(async () => {
        const order = await ctl<SiteOrder>('order', placed.orderNumber);
        return order.payment_status === 'completed' ? order : null;
      }, 60_000);
      expect(paid.payment_status).toBe('completed');
    } finally {
      await ctl('paymob-webhook', 'unblock');
    }

    const events = await ctl<PaymentEventsResult>('payment-events', placed.orderNumber);
    expect(events.events.some((e) => e.event_type === 'INQUIRY')).toBe(true);

    const sent = await waitForOrderSent(placed.orderNumber);
    expect((await ctl<{ count: number }>('web-order-count', placed.orderNumber)).count).toBe(1);
    assertPosTotalsMatch(sent, await ctl<PosOrder>('web-order', placed.orderNumber));
  });

  // turbo_tenant PR #20: the webhook is lost and the customer never comes back (the return page
  // is blocked here); the scheduled payments:reconcile asks Paymob and marks the order paid.
  test('Y8c lost webhook and no return: payments:reconcile marks the card-paid order paid', async ({
    app,
    browser,
    agent,
  }) => {
    if (!paymobCardTestsEnabled()) {
      test.skip(true, PAYMOB_CARD_SKIP_REASON);
      return;
    }

    const s = seed();
    const placed = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      type: 'web_takeaway',
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const callbackPattern = new RegExp(`/orders/${placed.orderId}/payment/callback`);
    await browser.route(callbackPattern, async (route) => {
      await route.fulfill({ status: 200, contentType: 'text/html', body: '<p>return page blocked by the test</p>' });
    });

    try {
      await ctl('paymob-webhook', 'block');
      await payWithPaymobTestCard(browser, agent, placed.checkoutUrl!);
      // Give a lost webhook time to arrive (it must be rejected) before checking.
      await new Promise((r) => setTimeout(r, 5_000));
      expect((await ctl<SiteOrder>('order', placed.orderNumber)).payment_status).toBe('pending');
    } finally {
      await ctl('paymob-webhook', 'unblock');
      await browser.unroute(callbackPattern);
    }

    await ctl('backdate-order', placed.orderNumber, '15');
    await ctl('reconcile-payments');

    const paid = await ctl<SiteOrder>('order', placed.orderNumber);
    expect(paid.payment_status).toBe('completed');
    const sent = await waitForOrderSent(placed.orderNumber);
    expect((await ctl<{ count: number }>('web-order-count', placed.orderNumber)).count).toBe(1);
    assertPosTotalsMatch(sent, await ctl<PosOrder>('web-order', placed.orderNumber));
  });

  test('Y9 paid order while POS is down keeps completed payment and follows retry schedule until POS recovers', async ({
    app,
    browser,
  }) => {
    const s = seed();
    let orderNumber = '';

    try {
      await ctl('pos-down');

      const placed = await placeOrder(app, browser, {
        payment_method: 'paymob',
        viaPublicUrl: true,
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;

      const replay = await ctl<WebhookReplayResult>('webhook-replay', orderNumber);
      expect(replay.http_status).toBe(200);
      expect(replay.payment_status).toBe('completed');

      const retryState = await waitForQuickTriesEnd(orderNumber);
      expect(retryState.payment_status).toBe('completed');
      expect(retryState.pos_status).toBe('retry_wait');
      expect(retryState.order_pos_delivery?.long_retry_round).toBe(1);
      expect(retryState.order_pos_delivery?.attempts_count).toBe(5);

      await ctl('pos-up');
      expect((await ctl<{ count: number }>('web-order-count', orderNumber)).count).toBe(0);
      await ctl('retry-due', orderNumber);

      const sent = await waitForOrderSent(orderNumber);
      expect(sent.payment_status).toBe('completed');
      expect((await ctl<{ count: number }>('web-order-count', orderNumber)).count).toBe(1);

      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      assertPosTotalsMatch(sent, posOrder);
    } finally {
      await ctl('pos-up');
    }
  });

  test('Y10 refunded and cancelled orders are blocked by OrderDeliveryEligibility and never reach POS', async ({
    app,
    browser,
  }) => {
    const s = seed();

    // (a) Refunded before POS delivery: queued job hits OrderDeliveryEligibility::blockingReason and fails locally.
    let refundedOrderNumber = '';
    try {
      await ctl('queue-down');
      const placed = await placeOrder(app, browser, {
        payment_method: 'paymob',
        viaPublicUrl: true,
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      refundedOrderNumber = placed.orderNumber;

      const paidReplay = await ctl<WebhookReplayResult>('webhook-replay', refundedOrderNumber);
      expect(paidReplay.http_status).toBe(200);
      expect(paidReplay.payment_status).toBe('completed');

      const refunded = await ctl<{
        transitioned: boolean;
        eligible: boolean;
        blocking_reason: string | null;
        order: SiteOrder;
      }>('refund-order', refundedOrderNumber);
      expect(refunded.transitioned).toBe(true);
      expect(refunded.order.payment_status).toBe('refunded');
      expect(refunded.eligible).toBe(false);
      expect(refunded.blocking_reason).toBe('لا يمكن إرسال طلب مسترجع الدفع.');
    } finally {
      await ctl('queue-up');
    }

    await ctl('retry-due', refundedOrderNumber);
    const failedDelivery = await waitFor(async () => {
      const order = await ctl<SiteOrder>('order', refundedOrderNumber);
      return order.pos_status === 'failed' ? order : null;
    }, 60_000);
    expect(failedDelivery.order_pos_delivery?.last_error).toBe('لا يمكن إرسال طلب مسترجع الدفع.');
    expect((await ctl<{ count: number }>('web-order-count', refundedOrderNumber)).count).toBe(0);

    // Replaying payment webhook cannot resurrect a refunded order, and manual resend is refused.
    const replayAfterRefund = await ctl<WebhookReplayResult>('webhook-replay', refundedOrderNumber);
    expect(replayAfterRefund.payment_status).toBe('refunded');
    let resendError = '';
    try {
      await ctl('resend', refundedOrderNumber);
    } catch (err) {
      resendError = err instanceof Error ? err.message : String(err);
    }
    expect(resendError).toContain('لا يمكن إرسال طلب مسترجع الدفع.');

    // (b) Cancelled order is also blocked by OrderDeliveryEligibility and cannot be sent even if paid.
    const cancelPlaced = await placeOrder(app, browser, {
      payment_method: 'paymob',
      viaPublicUrl: true,
      items: [{ product_id: s.site.products.latte.id, quantity: 1 }],
    });
    const cancelled = await ctl<{
      eligible: boolean;
      blocking_reason: string | null;
      order: SiteOrder;
    }>('cancel-order', cancelPlaced.orderNumber);
    expect(cancelled.order.status).toBe('cancelled');
    expect(cancelled.eligible).toBe(false);
    expect(cancelled.blocking_reason).toBe('لا يمكن إرسال طلب ملغي أو مكتمل.');

    const eligibility = await ctl<DeliveryEligibilityResult>(
      'delivery-eligibility',
      cancelPlaced.orderNumber,
    );
    expect(eligibility.eligible).toBe(false);
    expect(eligibility.blocking_reason).toBe('لا يمكن إرسال طلب ملغي أو مكتمل.');

    await ctl('webhook-replay', cancelPlaced.orderNumber);
    await ctl('retry-due', cancelPlaced.orderNumber);
    expect((await ctl<{ count: number }>('web-order-count', cancelPlaced.orderNumber)).count).toBe(0);
  });

  test('Y11 online payment disabled hides card option at checkout', async ({
    app,
    browser,
    screen,
  }) => {
    const s = seed();

    try {
      await ctl('site-setting', 'online_payments_enabled', 'false');
      await ensureLoggedIn(app, browser);
      await addCartItem(browser, { product_id: s.site.products.espresso.id, quantity: 1 });

      await browser.goto('/checkout', { waitUntil: 'domcontentloaded' });
      await expect(screen.getByTestId('payment-method-selector')).toBeVisible();
      await expect(screen.getByTestId('payment-cod-radio')).toBeVisible();
      await expect(screen.getByTestId('payment-online-radio')).toHaveCount(0);
    } finally {
      await ctl('site-setting', 'online_payments_enabled', 'true');
    }
  });

  // Fixed in turbo_tenant PR #18: PlaceOrderRequest refuses online payment methods while
  // online payments are switched off.
  test(
    'Y11b backend rejects online payment when online payments are disabled',
    async ({ app, browser }) => {
      const s = seed();

      try {
        await ctl('site-setting', 'online_payments_enabled', 'false');
        await ensureLoggedIn(app, browser);
        await addCartItem(browser, { product_id: s.site.products.espresso.id, quantity: 1 });

        const placeRes = await siteFetch(browser, '/api/orders/place', {
          method: 'POST',
          json: {
            branch_id: s.site.branches.main.id,
            type: 'web_takeaway',
            payment_method: 'card',
          },
        });
        expect(placeRes.status).toBe(422);
      } finally {
        await ctl('site-setting', 'online_payments_enabled', 'true');
      }
    },
  );
});
