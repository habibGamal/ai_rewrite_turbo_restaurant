import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  assertPosTotalsMatch,
  ctl,
  POS_URL,
  seed,
  waitFor,
  waitForOrderSent,
  waitForQuickTriesEnd,
  type PosOrder,
  type PosPayloadResult,
  type SiteOrder,
} from './support/ctl.js';
import { placeOrder } from './support/site-api.js';

describe('availability and recovery A1-A12', () => {
  test('A1 POS up and shift open delivers immediately in one attempt', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    expect(siteOrder.pos_status).toBe('sent');
    expect(siteOrder.order_pos_delivery?.attempts).toHaveLength(1);
    expect(siteOrder.order_pos_delivery?.attempts[0]?.outcome).toBe('sent');

    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('A2 POS down runs 5 quick tries then schedules long retry round 1 (~1h)', async ({
    app,
    browser,
  }) => {
    const s = seed();
    let orderNumber = '';
    try {
      await ctl('pos-down');
      const placed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;

      const retryState = await waitForQuickTriesEnd(orderNumber);
      const delivery = retryState.order_pos_delivery!;
      expect(delivery.status).toBe('retry_wait');
      expect(delivery.long_retry_round).toBe(1);
      expect(delivery.failures_count).toBe(5);
      expect(delivery.attempts).toHaveLength(5);
      expect(delivery.next_retry_at).not.toBeNull();
      const round1DiffSec =
        (new Date(delivery.next_retry_at!).getTime() -
          new Date(delivery.attempts[4]!.finished_at!).getTime()) /
        1000;
      expect(Math.abs(round1DiffSec - 3600)).toBeLessThanOrEqual(15);
    } finally {
      await ctl('pos-up');
      if (orderNumber) {
        await ctl('retry-due', orderNumber);
      }
    }
  });

  test('A3 POS returns during retry round and retry-due delivers once', async ({ app, browser }) => {
    const s = seed();
    let orderNumber = '';
    try {
      await ctl('pos-down');
      const placed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.latte.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;
      await waitForQuickTriesEnd(orderNumber);
    } finally {
      await ctl('pos-up');
    }

    await ctl('retry-due', orderNumber);
    const siteOrder = await waitForOrderSent(orderNumber);
    const countRes = await ctl<{ count: number }>('web-order-count', orderNumber);
    expect(countRes.count).toBe(1);

    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('A4 POS 503 maintenance mode retries with same idempotency key and delivers once after recovery', async ({
    app,
    browser,
    request,
  }) => {
    const s = seed();
    let orderNumber = '';
    try {
      await ctl('pos-maintenance-on');

      const directRes = await request.get(`${POS_URL}/api/can-accept-order`);
      expect(directRes.status).toBe(503);

      const placed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;

      const failedFirst = await waitForQuickTriesEnd(orderNumber);
      expect(failedFirst.order_pos_delivery?.status).toBe('retry_wait');
      const keyBefore = failedFirst.idempotency_key;

      await ctl('pos-maintenance-off');
      await ctl('retry-due', orderNumber);

      const siteOrder = await waitForOrderSent(orderNumber);
      expect(siteOrder.idempotency_key).toBe(keyBefore);

      const countRes = await ctl<{ count: number }>('web-order-count', orderNumber);
      expect(countRes.count).toBe(1);

      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      expect(posOrder.web_order_key).toBe(keyBefore);
      assertPosTotalsMatch(siteOrder, posOrder);
    } finally {
      await ctl('pos-maintenance-off');
    }
  });

  test('A5 POS times out after storing order', async () => {
    // Checked POSApiClient.php:21 (TIMEOUT_SECONDS = 30) and SendOrderToPosJob.php:45 (timeout = 60).
    // `tc` is not installed in the `turbo-e2e-php:2` POS image (`command -v tc` -> empty), and
    // pausing the single-process `artisan serve` container mid-response after DB commit without
    // modifying read-only POS code is a non-deterministic race; already_received handling is verified in R5 and S10.
    test.skip(
      true,
      'No tc/netem in pos container and no deterministic hook to delay response after POS DB commit without editing POS code',
    );
  });

  test('A6 closed shift and closed day set can-accept-order false and defer delivery until reopened', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const deferredOrders: string[] = [];
    try {
      // (a) Shift closed while day remains open
      await ctl('shift-close', '--settle');
      const shiftClosedState = await ctl<{
        can_accept: boolean;
        shift_open: boolean;
        day_open: boolean;
      }>('can-accept-order');
      expect(shiftClosedState.shift_open).toBe(false);
      expect(shiftClosedState.day_open).toBe(true);
      expect(shiftClosedState.can_accept).toBe(false);

      const orderShiftClosed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      deferredOrders.push(orderShiftClosed.orderNumber);

      const deferred1 = await waitFor(async () => {
        const o = await ctl<SiteOrder>('order', orderShiftClosed.orderNumber);
        const attempts = o.order_pos_delivery?.attempts ?? [];
        return attempts.length >= 1 && o.order_pos_delivery?.status === 'retry_wait' ? o : null;
      });
      expect(deferred1.order_pos_delivery?.attempts[0]?.outcome).toBe('deferred');

      // (b) Both shift and day closed
      await ctl('day-close');
      const dayClosedState = await ctl<{
        can_accept: boolean;
        shift_open: boolean;
        day_open: boolean;
      }>('can-accept-order');
      expect(dayClosedState.shift_open).toBe(false);
      expect(dayClosedState.day_open).toBe(false);
      expect(dayClosedState.can_accept).toBe(false);

      const orderDayClosed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.latte.id, quantity: 1 }],
      });
      deferredOrders.push(orderDayClosed.orderNumber);

      const deferred2 = await waitFor(async () => {
        const o = await ctl<SiteOrder>('order', orderDayClosed.orderNumber);
        const attempts = o.order_pos_delivery?.attempts ?? [];
        return attempts.length >= 1 && o.order_pos_delivery?.status === 'retry_wait' ? o : null;
      });
      expect(deferred2.order_pos_delivery?.attempts[0]?.outcome).toBe('deferred');

      await ctl('day-open');
      await ctl('shift-open');

      for (const orderNumber of deferredOrders) {
        await ctl('retry-due', orderNumber);
        const sent = await waitForOrderSent(orderNumber);
        const posOrder = await ctl<PosOrder>('web-order', orderNumber);
        assertPosTotalsMatch(sent, posOrder);
      }
    } finally {
      await ctl('day-open');
      await ctl('shift-open');
    }
  });

  // Check current 401 behavior: POSApiClient::canAcceptOrder (POSApiClient.php:74-75) throws
  // PosBranchUnreachable on HTTP 401 (instead of failing permanently as a config error), triggering
  // a 5-try retry storm and round-1 wait rather than stopping at attempt 1.
  test('A7 wrong branch API key prevents delivery to POS and recovers after key restore', async ({
    app,
    browser,
  }) => {
    const s = seed();
    let orderNumber = '';
    try {
      await ctl('branch-key', s.site.branches.main.id, 'invalid-e2e-api-key');

      const placed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;

      const settled = await waitFor(async () => {
        const o = await ctl<SiteOrder>('order', orderNumber);
        const st = o.order_pos_delivery?.status;
        return st === 'failed' || (st === 'retry_wait' && (o.order_pos_delivery?.long_retry_round ?? 0) >= 1)
          ? o
          : null;
      }, 90_000);

      console.log(
        `[A7] wrong-key state status=${settled.pos_status} attempts=${settled.order_pos_delivery?.attempts.length} error=${settled.pos_failure_reason}`,
      );

      const posCountBeforeRestore = await ctl<{ count: number }>('web-order-count', orderNumber);
      expect(posCountBeforeRestore.count).toBe(0);
    } finally {
      await ctl('branch-key', s.site.branches.main.id, 'restore');
    }

    if (orderNumber) {
      await ctl('retry-due', orderNumber);
      const sent = await waitForOrderSent(orderNumber);
      expect(sent.pos_status).toBe('sent');
    }
  });

  // Bug: POSApiClient.php:74-75 treats 401 from /api/can-accept-order as PosBranchUnreachable,
  // and SendOrderToPosJob.php:82,115-124 runs all 5 quick tries + schedules 24h retries.
  test.fail(
    'A7b [expected-fail: 401 wrong branch API key causes retry storm instead of immediate failure]',
    async ({ app, browser }) => {
      const s = seed();
      let orderNumber = '';
      try {
        await ctl('branch-key', s.site.branches.main.id, 'invalid-e2e-api-key');
        const placed = await placeOrder(app, browser, {
          items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
        });
        orderNumber = placed.orderNumber;

        const settled = await waitFor(async () => {
          const o = await ctl<SiteOrder>('order', orderNumber);
          const st = o.order_pos_delivery?.status;
          return st === 'failed' || (st === 'retry_wait' && (o.order_pos_delivery?.long_retry_round ?? 0) >= 1)
            ? o
            : null;
        }, 90_000);

        expect(settled.pos_status).toBe('failed');
        expect(settled.order_pos_delivery?.attempts).toHaveLength(1);
      } finally {
        await ctl('branch-key', s.site.branches.main.id, 'restore');
        if (orderNumber) {
          await ctl('retry-due', orderNumber).catch(() => null);
        }
      }
    },
  );

  test('A8 POS 409 conflict marks website delivery failed with no retries', async ({
    app,
    browser,
    request,
  }) => {
    const s = seed();
    let orderNumber = '';
    try {
      await ctl('queue-down');
      const placed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;

      const built = await ctl<PosPayloadResult>('pos-payload', orderNumber);
      const conflictPayload = structuredClone(built.payload) as {
        user: Record<string, unknown>;
        order: Record<string, unknown> & { total: number };
      };
      conflictPayload.order.total = Number(conflictPayload.order.total) + 50;

      // Seed POS with the conflicting total under the same order_number + idempotencyKey.
      const seedConflict = await request.post(`${POS_URL}/api/web-orders/place-order`, {
        headers: built.headers,
        json: conflictPayload,
      });
      expect(seedConflict.status).toBe(200);

      // Direct re-POST with different content must receive HTTP 409 from POS.
      const direct409 = await request.post(`${POS_URL}/api/web-orders/place-order`, {
        headers: built.headers,
        json: built.payload,
      });
      expect(direct409.status).toBe(409);
      const directBody = (await direct409.json()) as { conflict?: boolean; mismatches?: string[] };
      expect(directBody.conflict).toBe(true);
      expect((directBody.mismatches ?? []).length).toBeGreaterThan(0);

      await ctl('queue-up');

      const failedSite = await waitFor(async () => {
        const o = await ctl<SiteOrder>('order', orderNumber);
        return o.pos_status === 'failed' ? o : null;
      }, 60_000);

      expect(failedSite.order_pos_delivery?.status).toBe('failed');
      expect(failedSite.order_pos_delivery?.attempts).toHaveLength(1);
      expect(failedSite.pos_failure_reason ?? '').toContain('رقم الطلب مستخدم في الفرع لطلب مختلف');
    } finally {
      await ctl('queue-up');
    }
  });

  test('A9 admin manual resend sends immediately with same key and records manual attempt', async ({
    app,
    browser,
  }) => {
    const s = seed();
    let orderNumber = '';
    let keyBefore = '';
    try {
      await ctl('pos-down');
      const placed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;
      const waited = await waitForQuickTriesEnd(orderNumber);
      keyBefore = waited.idempotency_key;
    } finally {
      await ctl('pos-up');
    }

    const resendRes = await ctl<{ pos_status: string; delivery: SiteOrder['order_pos_delivery'] }>(
      'resend',
      orderNumber,
    );
    expect(resendRes.pos_status).toBe('sent');
    expect(resendRes.delivery?.attempts).toHaveLength(6);
    expect(resendRes.delivery?.attempts[5]?.trigger).toBe('manual');
    expect(resendRes.delivery?.attempts[5]?.outcome).toBe('sent');

    const siteOrder = await ctl<SiteOrder>('order', orderNumber);
    expect(siteOrder.idempotency_key).toBe(keyBefore);

    const countRes = await ctl<{ count: number }>('web-order-count', orderNumber);
    expect(countRes.count).toBe(1);
  });

  test('A10 POS Reverb unreachable does not block delivery or status', async ({ app, browser }) => {
    const s = seed();
    try {
      const state = await ctl<{ broadcast_connection: string }>('pos-reverb-unreachable');
      expect(state.broadcast_connection).toBe('reverb');

      const { orderNumber } = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });

      const siteOrder = await waitForOrderSent(orderNumber);
      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      assertPosTotalsMatch(siteOrder, posOrder);
    } finally {
      await ctl('pos-reverb-restore');
    }
  });

  test('A11 orders queued while worker stopped are sent when queue-up runs', async ({
    app,
    browser,
  }) => {
    const s = seed();
    let orderNumber = '';
    try {
      await ctl('queue-down');
      const placed = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });
      orderNumber = placed.orderNumber;

      await new Promise((r) => setTimeout(r, 2000));
      const queuedOrder = await ctl<SiteOrder>('order', orderNumber);
      expect(queuedOrder.pos_status).toBe('queued');
      expect(queuedOrder.order_pos_delivery?.attempts ?? []).toHaveLength(0);
    } finally {
      await ctl('queue-up');
    }

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    expect(siteOrder.order_pos_delivery?.attempts).toHaveLength(1);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test(
    'A12 batch of 5 orders queued while POS down all arrive once POS recovers',
    { timeout: 360_000 },
    async ({ app, browser }) => {
      const s = seed();
      const orderNumbers: string[] = [];
      try {
        await ctl('pos-down');
        for (let i = 0; i < 5; i++) {
          const placed = await placeOrder(app, browser, {
            items: [{ product_id: i % 2 === 0 ? s.site.products.espresso.id : s.site.products.latte.id, quantity: 1 }],
          });
          orderNumbers.push(placed.orderNumber);
        }

        for (const orderNumber of orderNumbers) {
          await waitForQuickTriesEnd(orderNumber, 150_000);
        }
      } finally {
        await ctl('pos-up');
      }

    await ctl('retry-due');

    const posIds: number[] = [];
    for (const orderNumber of orderNumbers) {
      const siteOrder = await waitForOrderSent(orderNumber);
      const countRes = await ctl<{ count: number }>('web-order-count', orderNumber);
      expect(countRes.count).toBe(1);

      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      posIds.push(posOrder.id);
      assertPosTotalsMatch(siteOrder, posOrder);
    }

    console.log(`[A12] website order sequence=${JSON.stringify(orderNumbers)} pos_ids=${JSON.stringify(posIds)}`);
  });
});
