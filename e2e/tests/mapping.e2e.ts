import { expect } from 'e2e';
import { describe, test } from '@e2e-dev/web';
import {
  assertPosTotalsMatch,
  ctl,
  seed,
  waitFor,
  waitForOrderSent,
  type PosOrder,
  type PosPayloadResult,
  type SiteOrder,
} from './support/ctl.js';
import { placeOrder } from './support/site-api.js';

describe('mapping M1-M7', () => {
  test('M1 all mapped lines arrive with matching POS refs and totals', async ({ app, browser }) => {
    const s = seed();
    const { orderNumber } = await placeOrder(app, browser, {
      items: [
        { product_id: s.site.products.espresso.id, quantity: 1 },
        {
          product_id: s.site.products.juice.id,
          variant_id: s.site.products.juice.variants.large.id,
          quantity: 1,
        },
      ],
    });

    const siteOrder = await waitForOrderSent(orderNumber);
    const posOrder = await ctl<PosOrder>('web-order', orderNumber);
    const refs = posOrder.lines.map((l) => l.product_ref).sort();
    expect(refs).toEqual(['E2E-ESPRESSO', 'E2E-JUICE-L']);
    assertPosTotalsMatch(siteOrder, posOrder);
  });

  test('M2 unmapped product behavior on solo and mixed carts (OPEN)', async ({ app, browser }) => {
    const s = seed();
    const water = s.site.products.water;
    try {
      await ctl('clear-mapping', water.id);

      // (a) Cart with ONLY unmapped product
      const solo = await placeOrder(app, browser, {
        items: [{ product_id: water.id, quantity: 1 }],
      });
      const soloPayload = await ctl<PosPayloadResult>('pos-payload', solo.orderNumber);
      const soloItems = (soloPayload.payload.order as { items: unknown[] }).items;
      expect(soloItems).toHaveLength(0);

      const soloSettled = await waitFor(async () => {
        const o = await ctl<SiteOrder>('order', solo.orderNumber);
        return o.pos_status === 'failed' || o.pos_status === 'sent' ? o : null;
      }, 60_000);

      // (b) Mixed cart with one mapped (Espresso) + one unmapped (Water) product
      const mixed = await placeOrder(app, browser, {
        items: [
          { product_id: s.site.products.espresso.id, quantity: 1 },
          { product_id: water.id, quantity: 1 },
        ],
      });
      const mixedSite = await waitForOrderSent(mixed.orderNumber);
      const mixedPos = await ctl<PosOrder>('web-order', mixed.orderNumber);

      // Unmapped item is omitted by OrderPOSPayloadBuilder (POSProductResolver.php:334); POS never
      // substitutes E2E-WATER or another product for it.
      const refs = mixedPos.lines.map((l) => l.product_ref);
      expect(refs).toEqual(['E2E-ESPRESSO']);
      expect(refs).not.toContain('E2E-WATER');
      assertPosTotalsMatch(mixedSite, mixedPos);

      // OPEN QUESTION: checkout allows unmapped products; POSProductResolver::resolveOrderItem
      // returns null (omitting them), so solo unmapped orders fail POS 422 validation while mixed
      // orders omit the unmapped line and absorb its amount in web_pos_diff.
      console.log(
        `[M2 OPEN] solo_pos_status=${soloSettled.pos_status} solo_reason=${soloSettled.pos_failure_reason} mixed_pos_lines=${JSON.stringify(refs)} mixed_web_pos_diff=${String(mixedPos.web_pos_diff)}`,
      );
    } finally {
      await ctl('set-mapping', water.id, water.pos_ref);
    }
  });

  test('M3 mapping pointing to nonexistent POS ref fails cleanly with POS message', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const water = s.site.products.water;
    try {
      await ctl('set-mapping', water.id, 'E2E-MISSING-REF-999');

      const { orderNumber } = await placeOrder(app, browser, {
        items: [{ product_id: water.id, quantity: 1 }],
      });

      const failedOrder = await waitFor(async () => {
        const o = await ctl<SiteOrder>('order', orderNumber);
        return o.pos_status === 'failed' ? o : null;
      }, 60_000);

      expect(failedOrder.order_pos_delivery?.status).toBe('failed');
      expect(failedOrder.order_pos_delivery?.attempts).toHaveLength(1);
      expect(failedOrder.pos_failure_reason ?? '').toContain('غير موجودة');

      const countRes = await ctl<{ count: number }>('web-order-count', orderNumber);
      expect(countRes.count).toBe(0);
    } finally {
      await ctl('set-mapping', water.id, water.pos_ref);
    }
  });

  test('M4 inactive POS product behavior on mapped web order', async ({ app, browser }) => {
    const s = seed();
    const water = s.site.products.water;
    try {
      await ctl('product-deactivate', water.pos_ref);

      const { orderNumber } = await placeOrder(app, browser, {
        items: [{ product_id: water.id, quantity: 1 }],
      });

      const settled = await waitFor(async () => {
        const o = await ctl<SiteOrder>('order', orderNumber);
        return o.pos_status === 'sent' || o.pos_status === 'failed' ? o : null;
      }, 60_000);

      console.log(`[M4] inactive POS product pos_status=${settled.pos_status} reason=${settled.pos_failure_reason}`);
      // Today WebApiService::fillOrderItems looks up Product by product_ref without filtering is_active.
      expect(settled.pos_status).toBe('sent');
      const posOrder = await ctl<PosOrder>('web-order', orderNumber);
      expect(posOrder.lines[0]?.product_ref).toBe(water.pos_ref);
      assertPosTotalsMatch(settled, posOrder);
    } finally {
      await ctl('product-activate', water.pos_ref);
    }
  });

  test('M5 branch-specific mapping overrides general mapping for that branch', async ({
    app,
    browser,
  }) => {
    const s = seed();
    const water = s.site.products.water;
    try {
      await ctl('set-mapping', water.id, 'E2E-ESPRESSO', s.site.branches.second.id);

      const secondBranchOrder = await placeOrder(app, browser, {
        branch_id: s.site.branches.second.id,
        address_id: s.site.addresses.second.id,
        items: [{ product_id: water.id, quantity: 1 }],
      });
      await waitForOrderSent(secondBranchOrder.orderNumber);
      const secondPos = await ctl<PosOrder>('web-order', secondBranchOrder.orderNumber);
      expect(secondPos.lines[0]?.product_ref).toBe('E2E-ESPRESSO');

      const mainBranchOrder = await placeOrder(app, browser, {
        branch_id: s.site.branches.main.id,
        address_id: s.site.addresses.main.id,
        items: [{ product_id: water.id, quantity: 1 }],
      });
      await waitForOrderSent(mainBranchOrder.orderNumber);
      const mainPos = await ctl<PosOrder>('web-order', mainBranchOrder.orderNumber);
      expect(mainPos.lines[0]?.product_ref).toBe(water.pos_ref);
    } finally {
      await ctl('clear-mapping', water.id, s.site.branches.second.id);
    }
  });

  test('M6 PosProductImporter imports new master POS product and creates mapping', async () => {
    const ref = 'E2E-IMP-NEW';
    try {
      const createdPos = await ctl<{ id: number; product_ref: string; price: number }>(
        'pos-product-create',
        ref,
        'E2E Imported Tea',
        45,
        'manufactured',
      );

      const beforeDiff = await ctl<{
        count: number;
        items: Array<{ id: number; posRef: string; type: string }>;
      }>('find-new-products');
      const found = beforeDiff.items.find((i) => i.posRef === ref);
      expect(found).toBeDefined();

      const importRes = await ctl<{ imported: number; failed: number; errors: string[] }>(
        'import-products',
        String(createdPos.id),
      );
      expect(importRes.imported).toBe(1);
      expect(importRes.failed).toBe(0);

      const afterDiff = await ctl<{
        count: number;
        items: Array<{ id: number; posRef: string }>;
      }>('find-new-products');
      expect(afterDiff.items.some((i) => i.posRef === ref)).toBe(false);
    } finally {
      await ctl('delete-imported-product', ref).catch(() => null);
      await ctl('pos-product-delete', ref).catch(() => null);
    }
  });

  test('M7 raw_material POS product outside manufactured/consumable is not offered for import', async () => {
    const ref = 'E2E-RAW-SKIP';
    try {
      await ctl('pos-product-create', ref, 'Raw Coffee Beans', 300, 'raw_material');

      const diff = await ctl<{
        count: number;
        items: Array<{ id: number; posRef: string; type: string }>;
      }>('find-new-products');
      expect(diff.items.some((i) => i.posRef === ref)).toBe(false);
    } finally {
      await ctl('pos-product-delete', ref).catch(() => null);
    }
  });
});
