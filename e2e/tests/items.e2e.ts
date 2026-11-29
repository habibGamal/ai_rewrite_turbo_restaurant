import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  assertPosTotalsMatch,
  ctl,
  parsePosNotes,
  seed,
  waitForOrderSent,
  type MetaContentsResult,
  type PosOrder,
  type PosPayloadResult,
} from './support/ctl.js';
import { placeOrder } from './support/site-api.js';

describe('items I1-I10', () => {
  test('I1 simple mapped product quantity 3', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [{ product_id: s.site.products.espresso.id, quantity: 3 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(posOrder.lines.length).toBe(1);
    expect(posOrder.lines[0]?.product_ref).toBe('E2E-ESPRESSO');
    expect(posOrder.lines[0]?.quantity).toBe(3);
    expect(posOrder.lines[0]?.price).toBe(166);
    expect(posOrder.lines[0]?.total).toBe(498);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('I2 variant with its own mapping (Juice Large)', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.large.id,
          quantity: 1,
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const line = posOrder.lines.find((l) => l.product_ref === 'E2E-JUICE-L');
    expect(line).toBeDefined();
    expect(line?.quantity).toBe(1);
    expect(line?.price).toBe(60);
    expect(parsePosNotes(line?.notes)['النوع']).toBe('كبير');
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('I3 variant without its own mapping (Juice Small)', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.small.id,
          quantity: 1,
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const line = posOrder.lines.find((l) => l.product_ref === 'E2E-JUICE');
    expect(line).toBeDefined();
    expect(line?.quantity).toBe(1);
    expect(line?.price).toBe(40);
    expect(parsePosNotes(line?.notes)['النوع']).toBe('صغير');
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('I4 weighted product at 125 g, 250 g, and 1 kg', async ({ app, browser }) => {
    const s = seed();
    const midVariant = s.site.products.simple_coffee.variants.Mid;
    const weights: Array<{ key: '0.125' | '0.250' | '1.000'; expectedQty: number }> = [
      { key: '0.125', expectedQty: 0.125 },
      { key: '0.250', expectedQty: 0.25 },
      { key: '1.000', expectedQty: 1 },
    ];

    for (const w of weights) {
      const option = s.site.products.simple_coffee.weight_options[w.key];
      expect(option).toBeDefined();

      const { orderNumber } = await placeOrder(app, browser, {
        items: [
          {
            product_id: s.site.products.simple_coffee.id,
            variant_id: midVariant.id,
            weight_option_value_id: option.id,
            weight_multiplier: 1,
            quantity: option.value,
          },
        ],
      });

      const siteOrder = await waitForOrderSent(orderNumber);
      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      const meta = await ctl<MetaContentsResult>('meta-contents', orderNumber);

      const line = posOrder.lines.find((l) => l.product_ref === 'E2E-SIMPLE-COFFEE');
      expect(line).toBeDefined();
      expect(line?.quantity).toBeCloseTo(w.expectedQty, 3);
      expect(meta.num_items).toBe(1);
      expect(meta.contents[0]?.quantity).toBe(1);
      assertPosTotalsMatch(siteOrder, posOrder);
    }
  });

  test('I5 mapped extras expand to own POS line with multiplied quantity', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.large.id,
          quantity: 2,
          extras: [{ id: s.site.extras.extra_milk.id, quantity: 2 }],
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const extraLine = posOrder.lines.find((l) => l.product_ref === 'E2E-EXTRA-MILK');
    expect(extraLine).toBeDefined();
    expect(extraLine?.quantity).toBe(4);
    expect(extraLine?.notes).toBe('إضافة على: عصير اختبار');
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('I6 unmapped extras stay in main POS line notes', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.small.id,
          quantity: 1,
          extras: [{ id: s.site.extras.gensing.id, quantity: 1 }],
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(posOrder.lines.length).toBe(1);
    const mainLine = posOrder.lines[0];
    expect(mainLine?.product_ref).toBe('E2E-JUICE');
    expect(parsePosNotes(mainLine?.notes)['اضافات']).toContain('Gensing 1 g');
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('I7 Arabic customer note on the order reaches POS', async ({ app, browser }) => {
    const s = seed();
    const orderNote = 'يرجى الاتصال عند الوصول للباب';

    const { orderNumber } = await placeOrder(app, browser, {
      note: orderNote,
      items: [{ product_id: s.site.products.espresso.id, quantity: 1 }],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    expect(siteOrder.note).toBe(orderNote);
    expect(posOrder.order_notes ?? '').toContain(orderNote);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  // Bug: StoreCartItemRequest.php:28 accepts `notes`, and CartService::buildCartLine
  // (CartService.php:348) / OrderRepository.php:157 / POSProductResolver.php:263 forward
  // item notes, but CartEngineApiController.php:55-63 and CartService::addItem
  // (CartService.php:73-94) never pass `notes` for regular `'product'` lines. The storefront
  // does not send item notes for regular products today, so this is an API gap rather than
  // a visible storefront bug.
  test.fail('I7b [expected-fail: cart API drops notes on regular products]', async ({ app, browser }) => {
    const s = seed();
    const itemNote = 'سكر خفيف بدون رغوة';

    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: s.site.products.espresso.id,
          quantity: 1,
          notes: itemNote,
        },
      ],
    });

    await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    expect(posOrder.lines[0]?.notes ?? '').toContain(itemNote);
  });

  test('I8 combo package sends chosen mapped item (OPEN: package price split)', async ({ app, browser }) => {
    const s = seed();
    const comboEspressoItem = s.site.package.groups[0]?.items.find(
      (i) => i.pos_ref === 'E2E-ESPRESSO',
    );
    expect(comboEspressoItem).toBeDefined();

    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          type: 'package',
          package_id: s.site.package.id,
          quantity: 1,
          selections: [{ package_item_id: comboEspressoItem!.id, quantity: 1 }],
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const chosenLine = posOrder.lines.find((l) => l.product_ref === 'E2E-ESPRESSO');
    expect(chosenLine).toBeDefined();
    expect(chosenLine?.quantity).toBe(1);

    // OPEN QUESTION: how the package price (200 EGP vs component POS price 166 EGP) is split
    // across POS lines when POSProductResolver explodes unmapped package components.
    console.log(
      `[I8 OPEN] packagePrice=${s.site.package.price} siteSubTotal=${siteOrder.sub_total} posLines=${JSON.stringify(
        posOrder.lines.map((l) => ({ ref: l.product_ref, qty: l.quantity, price: l.price, total: l.total })),
      )} posSubTotal=${posOrder.sub_total} web_pos_diff=${String(posOrder.web_pos_diff)}`,
    );

    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('I9 mixed cart holds variant, weighted, mapped/unmapped extras, combo, and order note', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const midVariant = s.site.products.simple_coffee.variants.Mid;
    const weight250 = s.site.products.simple_coffee.weight_options['0.250'];
    const comboLatteItem = s.site.package.groups[0]?.items.find((i) => i.pos_ref === 'E2E-LATTE');
    expect(comboLatteItem).toBeDefined();

    const orderNote = 'طلب مجمع كامل';

    const { orderNumber } = await placeOrder(app, browser, {
      note: orderNote,
      items: [
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.small.id,
          quantity: 1,
        },
        {
          product_id: s.site.products.simple_coffee.id,
          variant_id: midVariant.id,
          weight_option_value_id: weight250.id,
          weight_multiplier: 1,
          quantity: weight250.value,
          extras: [
            { id: s.site.extras.extra_milk.id, quantity: 1 },
            { id: s.site.extras.gensing.id, quantity: 1 },
          ],
        },
        {
          type: 'package',
          package_id: s.site.package.id,
          quantity: 1,
          selections: [{ package_item_id: comboLatteItem!.id, quantity: 1 }],
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const juiceLine = posOrder.lines.find((l) => l.product_ref === 'E2E-JUICE');
    expect(juiceLine).toBeDefined();
    expect(parsePosNotes(juiceLine?.notes)['النوع']).toBe('صغير');

    const coffeeLine = posOrder.lines.find((l) => l.product_ref === 'E2E-SIMPLE-COFFEE');
    expect(coffeeLine).toBeDefined();
    expect(coffeeLine?.quantity).toBeCloseTo(0.25, 3);
    expect(parsePosNotes(coffeeLine?.notes)['اضافات']).toContain('Gensing 1 g');

    const extraLine = posOrder.lines.find((l) => l.product_ref === 'E2E-EXTRA-MILK');
    expect(extraLine).toBeDefined();
    expect(extraLine?.quantity).toBe(1);

    const latteLine = posOrder.lines.find((l) => l.product_ref === 'E2E-LATTE');
    expect(latteLine).toBeDefined();

    expect(posOrder.order_notes ?? '').toContain(orderNote);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('I10 bilingual product sends Arabic name first in POS notes and keeps POS product name', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.large.id,
          quantity: 1,
          extras: [{ id: s.site.extras.extra_milk.id, quantity: 1 }],
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posPayload = await ctl<PosPayloadResult>('pos-payload', orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);

    const payloadOrder = posPayload.payload.order as
      | { items?: Array<{ notes?: string; posRefObj?: Array<{ productRef?: string }> }> }
      | undefined;
    const payloadItems = payloadOrder?.items ?? [];
    const extraPayloadLine = payloadItems.find((i) =>
      i.posRefObj?.some((ref) => ref.productRef === 'E2E-EXTRA-MILK'),
    );
    expect(extraPayloadLine?.notes).toBe('إضافة على: عصير اختبار');

    const mainPayloadLine = payloadItems.find((i) =>
      i.posRefObj?.some((ref) => ref.productRef === 'E2E-JUICE-L'),
    );
    expect(parsePosNotes(mainPayloadLine?.notes)['النوع']).toBe('كبير');

    const posJuiceLine = posOrder.lines.find((l) => l.product_ref === 'E2E-JUICE-L');
    expect(posJuiceLine?.product_name).toBe('عصير اختبار كبير');
    assertPosTotalsMatch(siteOrder, posOrder);
  });
});
