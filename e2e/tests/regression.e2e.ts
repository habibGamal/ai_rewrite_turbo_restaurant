import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  ctl,
  parsePosNotes,
  POS_URL,
  seed,
  waitFor,
  type MetaContentsResult,
  type PosOrder,
  type PosPayloadResult,
  type SiteOrder,
} from './support/ctl.js';
import { placeOrder, runLostWebhookRecoveryProbe, siteFetch } from './support/site-api.js';

const EXHAUSTED_REASON =
  'تعذر الوصول إلى الفرع لمدة 24 ساعة. تأكد من تشغيل نقطة البيع ثم أعد الإرسال يدوياً.';

async function waitForOrderSent(orderNumber: string, timeoutMs = 60_000): Promise<SiteOrder> {
  return waitFor(async () => {
    const order = await ctl<SiteOrder>('order', orderNumber);
    if (order.pos_status === 'failed') {
      throw new Error(`Order ${orderNumber} failed POS delivery: ${order.pos_failure_reason ?? 'unknown'}`);
    }
    return order.pos_status === 'sent' ? order : null;
  }, timeoutMs);
}

async function waitForQuickTriesEnd(orderNumber: string, timeoutMs = 90_000): Promise<SiteOrder> {
  return waitFor(async () => {
    const order = await ctl<SiteOrder>('order', orderNumber);
    const d = order.order_pos_delivery;
    return d && d.status === 'retry_wait' && d.long_retry_round === 1 ? order : null;
  }, timeoutMs);
}

function assertSpacingSeconds(finishedAt: string | null, nextRetryAt: string | null, expectedSeconds: number): void {
  expect(finishedAt).not.toBeNull();
  expect(nextRetryAt).not.toBeNull();
  const diffSec = (new Date(nextRetryAt!).getTime() - new Date(finishedAt!).getTime()) / 1000;
  expect(Math.abs(diffSec - expectedSeconds)).toBeLessThanOrEqual(5);
}

describe('regression R1-R12', () => {
  test('R1 website sends X-Api-Key and POS rejects missing or wrong key', async ({ app, browser, request }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    expect(siteOrder.pos_status).toBe('sent');

    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    expect(posOrder.order_number).toBe(orderNumber);
    expect(posOrder.lines[0]?.product_ref).toBe('E2E-ESPRESSO');

    const noKey = await request.post(`${POS_URL}/api/web-orders/place-order`, { json: {} });
    expect(noKey.status).toBe(401);

    const wrongKey = await request.post(`${POS_URL}/api/web-orders/place-order`, {
      headers: { 'X-Api-Key': 'wrong-key-wrong-key' },
      json: {},
    });
    expect(wrongKey.status).toBe(401);
  });

  test('R2 status callback requires bearer integration token', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);

    const unauthRes = await siteFetch(browser, '/api/order-status', {
      method: 'POST',
      credentials: 'omit',
      sendXsrf: false,
      json: { orderNumber, status: 'processing' },
    });
    expect(unauthRes.status).toBe(401);

    const badAuthRes = await siteFetch(browser, '/api/order-status', {
      method: 'POST',
      credentials: 'omit',
      sendXsrf: false,
      headers: { Authorization: 'Bearer invalid-token' },
      json: { orderNumber, status: 'processing' },
    });
    expect(badAuthRes.status).toBe(401);

    const { token } = await ctl<{ token: string }>('token');
    const authRes = await siteFetch(browser, '/api/order-status', {
      method: 'POST',
      credentials: 'omit',
      sendXsrf: false,
      headers: { Authorization: `Bearer ${token}` },
      json: { orderNumber, status: 'processing' },
    });
    expect(authRes.status).toBe(200);

    const updated = await ctl<SiteOrder>('order', orderNumber);
    expect(updated.status).toBe('processing');
  });

  test('R3 mapped and unmapped variants keep variant name in POS line notes', async ({ app, browser }) => {
    const s = seed();
    const juice = s.site.products.juice;
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        { product_id: juice.id, variant_id: juice.variants.large.id, quantity: 1 },
        { product_id: juice.id, variant_id: juice.variants.small.id, quantity: 1 },
      ],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const largeLine = posOrder.lines.find((line) => line.product_ref === 'E2E-JUICE-L');
    const smallLine = posOrder.lines.find((line) => line.product_ref === 'E2E-JUICE');
    expect(largeLine).toBeDefined();
    expect(smallLine).toBeDefined();

    expect(parsePosNotes(largeLine?.notes)['النوع']).toBe('كبير');
    expect(parsePosNotes(smallLine?.notes)['النوع']).toBe('صغير');
  });

  test('R4 takeaway order completes from processing without 409', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_takeaway',
      address_id: null,
      items: [{ product_id: s.site.products.latte.id, quantity: 1 }],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const proc = await ctl<{ status: string }>('status', posOrder.id, 'processing');
    expect(proc.status).toBe('processing');

    const comp = await ctl<{ status: string }>('status', posOrder.id, 'completed');
    expect(comp.status).toBe('completed');

    const posAfter = await ctl<PosOrder>('web-order', orderNumber);
    expect(posAfter.status).toBe('completed');

    const siteAfter = await ctl<SiteOrder>('order', orderNumber);
    expect(siteAfter.status).toBe('completed');
  });

  test('R5 retries and manual resend do not create duplicate POS orders', async ({ app, browser, request }) => {
    const s = seed();

    // (a) Re-POST exact payload built by OrderPOSPayloadBuilder with same idempotencyKey
    const orderA = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });
    await waitForOrderSent(orderA.orderNumber);

    const built = await ctl<PosPayloadResult>('pos-payload', orderA.orderNumber);
    const replayRes = await request.post(`${POS_URL}/api/web-orders/place-order`, {
      headers: built.headers,
      json: built.payload,
    });
    expect(replayRes.status).toBe(200);
    const replayBody = (await replayRes.json()) as { already_received?: boolean };
    expect(replayBody.already_received).toBe(true);

    const countA = await ctl<{ count: number }>('web-order-count', orderA.orderNumber);
    expect(countA.count).toBe(1);

    // (b) Manual admin resend («إعادة الإرسال الآن») when POS already saved the order
    let orderNumberB = '';
    try {
      await ctl('pos-down');
      const orderB = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.latte.id, quantity: 1 }],
      });
      orderNumberB = orderB.orderNumber;

      await waitForQuickTriesEnd(orderNumberB);
    } finally {
      await ctl('pos-up');
    }

    const builtB = await ctl<PosPayloadResult>('pos-payload', orderNumberB);
    const seedPosRes = await request.post(`${POS_URL}/api/web-orders/place-order`, {
      headers: builtB.headers,
      json: builtB.payload,
    });
    expect(seedPosRes.status).toBe(200);

    const resendRes = await ctl<{ pos_status: string }>('resend', orderNumberB);
    expect(resendRes.pos_status).toBe('sent');

    const countB = await ctl<{ count: number }>('web-order-count', orderNumberB);
    expect(countB.count).toBe(1);
  });

  test('R6 unreachable Reverb server does not block POS web order storage', async ({ app, browser }) => {
    const s = seed();
    try {
      const reverbDown = await ctl<{ broadcast_connection: string }>('pos-reverb-unreachable');
      expect(reverbDown.broadcast_connection).toBe('reverb');

      const { orderNumber } = await placeOrder(app, browser, {
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });

      const siteOrder = await waitForOrderSent(orderNumber);
      expect(siteOrder.pos_status).toBe('sent');

      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      expect(posOrder.lines[0]?.product_ref).toBe('E2E-ESPRESSO');
    } finally {
      await ctl('pos-reverb-restore');
    }
  });

  test('R7 weighted item extras map quantity and notes accurately', async ({ app, browser }) => {
    const s = seed();
    const coffee = s.site.products.simple_coffee;
    const midVariant = coffee.variants['Mid'];
    const weight250 = coffee.weight_options['0.250'];
    expect(midVariant).toBeDefined();
    expect(weight250).toBeDefined();

    // Weighted cart semantics: `quantity` (0.5) is total kg = `weight_multiplier` (2) * 0.250 kg pack
    // (CartPriceCalculator.php:42-43), while extras multiply by `weight_multiplier` (CartPriceCalculator.php:60, POSProductResolver.php:365-366).
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: coffee.id,
          variant_id: midVariant.id,
          weight_option_value_id: weight250.id,
          weight_multiplier: 2,
          quantity: 0.5,
          extras: [
            { id: s.site.extras.extra_milk.id, quantity: 1 },
            { id: s.site.extras.gensing.id, quantity: 1 },
          ],
        },
      ],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const mainLine = posOrder.lines.find((line) => line.product_ref === 'E2E-SIMPLE-COFFEE');
    const milkLine = posOrder.lines.find((line) => line.product_ref === 'E2E-EXTRA-MILK');
    expect(mainLine).toBeDefined();
    expect(milkLine).toBeDefined();

    expect(mainLine!.quantity).toBe(0.5);
    const mainNotes = parsePosNotes(mainLine!.notes);
    expect(mainNotes['اضافات']).toContain('Gensing 1 g (x1)');
    expect(mainNotes['اضافات']).not.toContain('Extra milk');

    expect(milkLine!.quantity).toBe(2);
    expect(milkLine!.notes).toBe('إضافة على: E2E Simple Coffee');
  });

  test('R7b add-on quantity on a normal item', async ({ app, browser }) => {
    const s = seed();
    const juice = s.site.products.juice;

    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: juice.id,
          variant_id: juice.variants.large.id,
          quantity: 2,
          extras: [{ id: s.site.extras.extra_milk.id, quantity: 1 }],
        },
      ],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const juiceLine = posOrder.lines.find((line) => line.product_ref === 'E2E-JUICE-L');
    const milkLine = posOrder.lines.find((line) => line.product_ref === 'E2E-EXTRA-MILK');
    expect(juiceLine).toBeDefined();
    expect(milkLine).toBeDefined();

    expect(juiceLine!.quantity).toBe(2);
    expect(parsePosNotes(juiceLine!.notes)['النوع']).toBe('كبير');

    // Normal branch of resolveExtraLines: extra_qty (1) * item_qty (2) = 2; productName() uses Arabic name_ar first.
    expect(milkLine!.quantity).toBe(2);
    expect(milkLine!.notes).toBe('إضافة على: عصير اختبار');
  });

  test('R8 COD delivery order marks payment completed on completion', async ({ app, browser }) => {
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

    const outForDelivery = await ctl<SiteOrder>('order', orderNumber);
    expect(outForDelivery.status).toBe('out_for_delivery');

    await ctl('status', posOrder.id, 'completed');

    const siteAfter = await ctl<SiteOrder>('order', orderNumber);
    expect(siteAfter.status).toBe('completed');
    expect(siteAfter.payment_status).toBe('completed');
  });

  test('R9 weighted item counts as 1 unit in Meta Purchase contents', async ({ app, browser }) => {
    const s = seed();
    const coffee = s.site.products.simple_coffee;
    const midVariant = coffee.variants['Mid'];
    const weight250 = coffee.weight_options['0.250'];

    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: coffee.id,
          variant_id: midVariant.id,
          weight_option_value_id: weight250.id,
          weight_multiplier: 2,
          quantity: 0.5,
        },
      ],
    });

    const meta = await ctl<MetaContentsResult>('meta-contents', orderNumber);
    expect(meta.contents).toHaveLength(1);
    expect(meta.contents[0]?.quantity).toBe(1);
    expect(meta.num_items).toBe(1);
  });

  test('R10 tenant branches table has pos_api_key column and orders send', async ({ app, browser }) => {
    const s = seed();
    const { columns } = await ctl<{ columns: string[] }>('branch-columns');
    expect(columns).toContain('pos_api_key');

    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });
    const siteOrder = await waitForOrderSent(orderNumber);
    expect(siteOrder.pos_status).toBe('sent');
  });

  // Order 168 case, fixed in turbo_tenant PR #20: the website can ask Paymob (inquire), runs
  // payments:reconcile on a schedule, and never trusts the redirect alone. A real card payment
  // with a lost webhook is covered by Y8b/Y8c (they need the Paymob test card).
  test('R11 a lost Paymob webhook has a recovery path, and a bare redirect is not trusted', async ({ app, browser }) => {
    const { after, recovery } = await runLostWebhookRecoveryProbe(app, browser);
    expect(recovery.paymob_service_methods).toContain('inquire');
    expect(recovery.payment_artisan_commands).toContain('payments:reconcile');
    expect(recovery.scheduled_tasks.some((t) => t.includes('payments:reconcile'))).toBe(true);
    expect(after.payment_status).toBe('pending');
  });

  test(
    'R12 unreachable branch retries through 24h schedule and recovers or exhausts',
    { timeout: 420_000 },
    async ({ app, browser }) => {
      const s = seed();
      const delays = [3600, 7200, 14400, 28800, 32400];

      try {
        await ctl('pos-down');

        // (a) Exhaust all 5 long retry rounds (1h, 2h, 4h, 8h, 9h)
        const orderExhaust = await placeOrder(app, browser, {
          items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
        });

        let state = await waitForQuickTriesEnd(orderExhaust.orderNumber);
        let delivery = state.order_pos_delivery!;
        expect(delivery.long_retry_round).toBe(1);
        expect(delivery.attempts_count).toBe(5);
        assertSpacingSeconds(delivery.attempts.at(-1)?.finished_at ?? null, delivery.next_retry_at, delays[0]);

        for (let round = 2; round <= 5; round++) {
          const res = await ctl<{ pos_status: string; delivery: NonNullable<SiteOrder['order_pos_delivery']> }>(
            'retry-due',
            orderExhaust.orderNumber,
          );
          delivery = res.delivery;
          expect(res.pos_status).toBe('retry_wait');
          expect(delivery.status).toBe('retry_wait');
          expect(delivery.long_retry_round).toBe(round);
          expect(delivery.attempts_count).toBe(round * 5);
          assertSpacingSeconds(
            delivery.attempts.at(-1)?.finished_at ?? null,
            delivery.next_retry_at,
            delays[round - 1],
          );
        }

        const exhausted = await ctl<{ pos_status: string; delivery: NonNullable<SiteOrder['order_pos_delivery']> }>(
          'retry-due',
          orderExhaust.orderNumber,
        );
        expect(exhausted.pos_status).toBe('failed');
        expect(exhausted.delivery.status).toBe('failed');
        expect(exhausted.delivery.next_retry_at).toBeNull();
        expect(exhausted.delivery.attempts_count).toBe(30);
        expect(exhausted.delivery.last_error).toBe(EXHAUSTED_REASON);

        // (b) POS comes back up mid-schedule -> order sends once
        const orderRecover = await placeOrder(app, browser, {
          items: [{ product_id: s.site.products.latte.id, quantity: 1 }],
        });
        await waitForQuickTriesEnd(orderRecover.orderNumber);

        const round2 = await ctl<{ delivery: NonNullable<SiteOrder['order_pos_delivery']> }>(
          'retry-due',
          orderRecover.orderNumber,
        );
        expect(round2.delivery.long_retry_round).toBe(2);

        await ctl('pos-up');

        const recovered = await ctl<{ pos_status: string; delivery: NonNullable<SiteOrder['order_pos_delivery']> }>(
          'retry-due',
          orderRecover.orderNumber,
        );
        expect(recovered.pos_status).toBe('sent');
        expect(recovered.delivery.status).toBe('sent');

        const count = await ctl<{ count: number }>('web-order-count', orderRecover.orderNumber);
        expect(count.count).toBe(1);
      } finally {
        await ctl('pos-up');
      }
    },
  );
});
