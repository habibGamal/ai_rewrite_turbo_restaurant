import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  assertPosTotalsMatch,
  ctl,
  seed,
  waitForOrderSent,
  type GuestOrder,
  type PosOrder,
  type PosPayloadResult,
  type SiteOrder,
} from './support/ctl.js';
import {
  addCartItem,
  ensureLoggedIn,
  placeOrder,
  registerCustomer,
  siteFetch,
} from './support/site-api.js';

type ConcurrentPlaceResponse = {
  status: number;
  orderNumber: string | null;
  message: string | null;
};

async function fireConcurrentPlaceOrders(
  app: Parameters<typeof ensureLoggedIn>[0],
  browser: Parameters<typeof ensureLoggedIn>[1],
): Promise<{ responses: ConcurrentPlaceResponse[]; createdNumbers: string[] }> {
  const s = seed();
  await ensureLoggedIn(app, browser);
  await addCartItem(browser, { product_id: s.site.products.espresso.id, quantity: 1 });

  const payload = {
    branch_id: s.site.branches.main.id,
    type: 'web_delivery',
    address_id: s.site.addresses.main.id,
    payment_method: 'cod',
  };

  const responses = await browser.evaluate<ConcurrentPlaceResponse[], { bodyText: string }>(
    async ({ bodyText }) => {
      const match = document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='));
      const xsrf = match ? decodeURIComponent(match.split('=').slice(1).join('=')) : '';
      const headers: Record<string, string> = {
        Accept: 'application/json',
        'Content-Type': 'application/json',
      };
      if (xsrf) {
        headers['X-XSRF-TOKEN'] = xsrf;
      }

      const fire = async () => {
        const res = await fetch('/api/orders/place', {
          method: 'POST',
          headers,
          credentials: 'same-origin',
          body: bodyText,
        });
        const data = (await res.json().catch(() => ({}))) as {
          data?: { order_number?: string };
          message?: string;
        };
        return {
          status: res.status,
          orderNumber: data?.data?.order_number ?? null,
          message: data?.message ?? null,
        };
      };

      return Promise.all([fire(), fire()]);
    },
    { bodyText: JSON.stringify(payload) },
  );

  const createdNumbers = responses
    .map((r) => r.orderNumber)
    .filter((num): num is string => typeof num === 'string' && num.length > 0);

  return { responses, createdNumbers };
}

describe('orders O1-O8', () => {
  test('O1 signed-in customer delivery with saved address', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_delivery',
      address_id: s.site.addresses.main.id,
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(siteOrder.type).toBe('web_delivery');
    expect(siteOrder.delivery_fee).toBe(s.site.areas.downtown.shipping_cost);
    expect(posOrder.type).toBe('web_delivery');
    expect(posOrder.service).toBe(siteOrder.delivery_fee + siteOrder.service);
    expect(posOrder.customer?.address ?? '').toContain('عمارة');
    expect(posOrder.customer?.address ?? '').toContain('الدور');
    expect(posOrder.customer?.address ?? '').toContain('شقة');
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('O2 signed-in customer takeaway has no delivery fee or address', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_takeaway',
      address_id: null,
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    const posPayload = await ctl<PosPayloadResult>('pos-payload', orderNumber);
    const payloadCustomer = posPayload.payload.customer as { address?: string } | undefined;

    expect(siteOrder.type).toBe('web_takeaway');
    expect(siteOrder.address_id).toBeNull();
    expect(siteOrder.delivery_address).toBeNull();
    expect(siteOrder.delivery_fee).toBe(0);
    expect(posOrder.type).toBe('web_takeaway');
    expect(posOrder.service).toBe(0);
    expect([null, '', 'N/A']).toContain(payloadCustomer?.address ?? null);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('O3 guest delivery sends guest name, phone, and formatted address', async ({ app, browser }) => {
    const s = seed();
    const guestPhone = '01012345003';
    const { orderNumber } = await placeOrder(app, browser, {
      auth: 'guest',
      type: 'web_delivery',
      guest_data: {
        name: 'Guest Delivery User',
        phone: guestPhone,
        phone_country_code: '+20',
        area_id: s.site.areas.downtown.id,
        street: 'شارع التحرير',
        building: '10',
        floor: '2',
        apartment: '4',
      },
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const guestOrder = await ctl<GuestOrder>('guest-order', orderNumber, guestPhone);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(guestOrder.is_guest).toBe(true);
    expect(guestOrder.guest_user?.phone).toBe(guestPhone);
    expect(posOrder.type).toBe('web_delivery');
    expect(posOrder.customer?.name).toBe('Guest Delivery User');
    expect(posOrder.customer?.phone).toBe(guestPhone);
    expect(posOrder.customer?.address ?? '').toContain('عمارة 10');
    expect(posOrder.customer?.address ?? '').toContain('الدور 2');
    expect(posOrder.customer?.address ?? '').toContain('شقة 4');
    expect(posOrder.service).toBe(s.site.areas.downtown.shipping_cost);

    const trackRes = await siteFetch<{ success: boolean; data?: { order_number: string } }>(
      browser,
      '/api/guest-checkout/track',
      {
        method: 'POST',
        json: { order_number: orderNumber, phone: guestPhone },
      },
    );
    expect(trackRes.status).toBe(200);
    expect(trackRes.body.data?.order_number).toBe(orderNumber);

    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('O4 guest takeaway has no delivery fee and sends guest phone', async ({ app, browser }) => {
    const s = seed();
    const guestPhone = '01012345004';
    const { orderNumber } = await placeOrder(app, browser, {
      auth: 'guest',
      type: 'web_takeaway',
      guest_data: {
        name: 'Guest Takeaway User',
        phone: guestPhone,
        phone_country_code: '+20',
      },
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const guestOrder = await ctl<GuestOrder>('guest-order', orderNumber, guestPhone);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(guestOrder.is_guest).toBe(true);
    expect(siteOrder.delivery_fee).toBe(0);
    expect(posOrder.type).toBe('web_takeaway');
    expect(posOrder.service).toBe(0);
    expect(posOrder.customer?.phone).toBe(guestPhone);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('O5 first order with a new address saves address on website and sends to POS', async ({ app, browser }) => {
    const s = seed();
    const email = `o5-${Date.now()}@example.com`;
    const password = 'Password123!';
    await registerCustomer(app, browser, {
      name: 'O5 First Customer',
      email,
      password,
    });

    const beforeAddresses = await siteFetch<{ data: Array<{ id: number }> }>(
      browser,
      '/api/locations-delivery/addresses',
    );
    expect(beforeAddresses.status).toBe(200);
    expect(beforeAddresses.body.data.length).toBe(0);

    const { orderNumber, addressId } = await placeOrder(app, browser, {
      auth: { email, password },
      type: 'web_delivery',
      new_address: {
        area_id: s.site.areas.downtown.id,
        phone_number: '+201055550005',
        street: 'شارع النيل الجديد',
        building: '22',
        floor: '5',
        apartment: '11',
      },
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    if (addressId === null) {
      throw new Error('Expected addressId to be created');
    }

    const afterAddresses = await siteFetch<{
      data: Array<{ id: number; street: string; building: string; floor: string; apartment: string }>;
    }>(browser, '/api/locations-delivery/addresses');
    expect(afterAddresses.status).toBe(200);
    expect(afterAddresses.body.data.length).toBe(1);
    expect(afterAddresses.body.data[0]?.id).toBe(addressId);
    expect(afterAddresses.body.data[0]?.street).toBe('شارع النيل الجديد');

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(siteOrder.address_id).toBe(addressId);
    expect(posOrder.customer?.address ?? '').toContain('شارع النيل الجديد');
    expect(posOrder.customer?.address ?? '').toContain('عمارة 22');
    expect(posOrder.customer?.address ?? '').toContain('الدور 5');
    expect(posOrder.customer?.address ?? '').toContain('شقة 11');
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('O6 area served by second branch routes order to second branch', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      type: 'web_delivery',
      branch_id: s.site.branches.second.id,
      address_id: s.site.addresses.second.id,
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posPayload = await ctl<PosPayloadResult>('pos-payload', orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(siteOrder.branch_id).toBe(s.site.branches.second.id);
    expect(siteOrder.branch_name).toBe(s.site.branches.second.name);
    expect(siteOrder.branch_link).not.toBeNull();
    expect(siteOrder.delivery_fee).toBe(s.site.areas.nasr_city.shipping_cost);
    expect(posPayload.url.startsWith(siteOrder.branch_link!.replace(/\/$/, ''))).toBe(true);
    expect(siteOrder.order_pos_delivery?.attempts.at(-1)?.outcome).toBe('sent');
    expect(posOrder.service).toBe(s.site.areas.nasr_city.shipping_cost);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('O7 order outside working hours is blocked when off and accepted when on', async ({ app, browser }) => {
    const s = seed();

    try {
      await ctl('site-setting', 'work_times', 'all-closed');
      await ctl('site-setting', 'accept_orders_after_work_times', 'false');

      await ensureLoggedIn(app, browser);
      await addCartItem(browser, { product_id: s.site.products.espresso.id, quantity: 1 });

      const blockedRes = await siteFetch<{ success: boolean; message?: string }>(
        browser,
        '/api/orders/place',
        {
          method: 'POST',
          json: {
            branch_id: s.site.branches.main.id,
            type: 'web_takeaway',
            payment_method: 'cod',
          },
        },
      );
      expect(blockedRes.status).toBe(422);
      expect(blockedRes.body.message ?? '').toContain('closed');

      await ctl('site-setting', 'accept_orders_after_work_times', 'true');

      const { orderNumber } = await placeOrder(app, browser, {
        type: 'web_takeaway',
        items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
      });

      const siteOrder = await waitForOrderSent(orderNumber);
      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      assertPosTotalsMatch(siteOrder, posOrder);
    } finally {
      await ctl('site-setting', 'work_times', 'clear');
      await ctl('site-setting', 'accept_orders_after_work_times', 'true');
    }
  });

  test('O8 concurrent submits never duplicate a POS order per website order', async ({
    app,
    browser,
  }) => {
    const { responses, createdNumbers } = await fireConcurrentPlaceOrders(app, browser);
    console.log(
      `[O8] concurrent responses=${JSON.stringify(responses)} website_orders_created=${createdNumbers.length}`,
    );

    expect(createdNumbers.length).toBeGreaterThanOrEqual(1);

    for (const orderNumber of createdNumbers) {
      const siteOrder = await waitForOrderSent(orderNumber);
      const countRes = await ctl<{ key: string; count: number }>('web-order-count', orderNumber);
      expect(countRes.count).toBe(1);

      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      assertPosTotalsMatch(siteOrder, posOrder);
    }
  });

  // Bug: PlaceOrderService.php:36 reads the cart via CartService::getLines() outside any DB
  // transaction or lock, runs validation and pricing pipelines (lines 39-48), and calls
  // OrderRepository::createOrderWithItems (line 50; transaction starts only at OrderRepository.php:73
  // and clears the cart at line 110). Two concurrent /api/orders/place calls both read the same
  // non-empty cart lines at PlaceOrderService.php:36 and both create separate website orders.
  test.fail(
    'O8b [expected-fail: double submit of one cart creates two website orders]',
    async ({ app, browser }) => {
      const { responses, createdNumbers } = await fireConcurrentPlaceOrders(app, browser);
      console.log(
        `[O8b] concurrent responses=${JSON.stringify(responses)} website_orders_created=${createdNumbers.length}`,
      );

      for (const orderNumber of createdNumbers) {
        await waitForOrderSent(orderNumber);
      }

      expect(createdNumbers.length).toBe(1);
    },
  );
});
