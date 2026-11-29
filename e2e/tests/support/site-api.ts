/**
 * Website API helpers executed inside Chromium via `browser.evaluate`.
 *
 * Why browser.evaluate instead of the `request` fixture:
 * Node on Windows does not resolve `*.localhost` hostnames (`e2e.localhost` fails
 * DNS lookup), and `e2e`'s `request` fixture forbids setting a manual `Host` header.
 * Running `fetch` inside the open `e2e.localhost` browser page resolves the domain
 * natively through Chromium and automatically shares the session + XSRF-TOKEN cookies.
 */
import type { Browser, WebApp } from '@e2e-dev/web';
import type { JsonValue } from '@e2e-dev/core';
import { seed } from './ctl.js';

export interface CartItemSpec {
  product_id: number;
  variant_id?: number | null;
  weight_option_value_id?: number | null;
  weight_multiplier?: number;
  quantity: number;
  extras?: Array<{ id: number; quantity: number }>;
}

export interface PlaceOrderSpec {
  items: CartItemSpec[];
  branch_id?: number;
  address_id?: number | null;
  type?: 'web_delivery' | 'web_takeaway';
  payment_method?: 'cod' | 'paymob' | 'kashier';
  coupon_id?: number | null;
  note?: string | null;
}

export interface BrowserFetchResult<T = unknown> {
  status: number;
  ok: boolean;
  body: T;
}

type BrowserFetchArg = {
  urlPath: string;
  method: string;
  jsonText: string | null;
  headers: Record<string, string>;
  credentials: 'include' | 'omit' | 'same-origin';
  sendXsrf: boolean;
};

export async function siteFetch<T = unknown>(
  browser: Browser,
  urlPath: string,
  options: {
    method?: string;
    json?: unknown;
    headers?: Record<string, string>;
    credentials?: 'include' | 'omit' | 'same-origin';
    sendXsrf?: boolean;
  } = {},
): Promise<BrowserFetchResult<T>> {
  const result = await browser.evaluate<
    { status: number; ok: boolean; body: JsonValue },
    BrowserFetchArg
  >(
    async ({ urlPath: pathArg, method, jsonText, headers, credentials, sendXsrf }) => {
      const readXsrf = (): string | null => {
        const match = document.cookie.split('; ').find((row) => row.startsWith('XSRF-TOKEN='));
        return match ? decodeURIComponent(match.split('=').slice(1).join('=')) : null;
      };

      const reqHeaders: Record<string, string> = {
        Accept: 'application/json',
        ...(headers ?? {}),
      };

      if (jsonText !== null && !('Content-Type' in reqHeaders)) {
        reqHeaders['Content-Type'] = 'application/json';
      }

      if (sendXsrf !== false) {
        const xsrf = readXsrf();
        if (xsrf) {
          reqHeaders['X-XSRF-TOKEN'] = xsrf;
        }
      }

      const res = await fetch(pathArg, {
        method,
        headers: reqHeaders,
        credentials,
        body: jsonText !== null ? jsonText : undefined,
      });

      const text = await res.text();
      let parsed: JsonValue = text;
      try {
        parsed = JSON.parse(text) as JsonValue;
      } catch {
        // leave as raw text when response is not JSON
      }

      return {
        status: res.status,
        ok: res.ok,
        body: parsed,
      };
    },
    {
      urlPath,
      method: options.method ?? 'GET',
      jsonText: options.json !== undefined ? JSON.stringify(options.json) : null,
      headers: options.headers ?? {},
      credentials: options.credentials ?? 'same-origin',
      sendXsrf: options.sendXsrf ?? true,
    },
  );

  return result as unknown as BrowserFetchResult<T>;
}

export async function ensureLoggedIn(
  app: WebApp,
  browser: Browser,
  email = 'admin@example.com',
  password = 'password',
): Promise<void> {
  await app.open('/');

  const userRes = await siteFetch<{ user: { id: number; email: string } | null }>(
    browser,
    '/api/tenant/auth/user',
  );

  if (!userRes.ok || !userRes.body.user || userRes.body.user.email !== email) {
    const loginRes = await siteFetch(browser, '/api/tenant/auth/login', {
      method: 'POST',
      json: { email, password },
    });
    if (!loginRes.ok) {
      throw new Error(`Login failed (${loginRes.status}): ${JSON.stringify(loginRes.body)}`);
    }
  }

  const clearRes = await siteFetch(browser, '/api/cart', { method: 'DELETE' });
  if (!clearRes.ok) {
    throw new Error(`Cart clear failed (${clearRes.status}): ${JSON.stringify(clearRes.body)}`);
  }
}

export async function placeOrder(
  app: WebApp,
  browser: Browser,
  spec: PlaceOrderSpec,
): Promise<{ orderId: number; orderNumber: string }> {
  const s = seed();
  await ensureLoggedIn(app, browser);

  for (const item of spec.items) {
    const addRes = await siteFetch(browser, '/api/cart/items', {
      method: 'POST',
      json: {
        product_id: item.product_id,
        ...(item.variant_id !== undefined ? { variant_id: item.variant_id } : {}),
        ...(item.weight_option_value_id !== undefined
          ? { weight_option_value_id: item.weight_option_value_id }
          : {}),
        ...(item.weight_multiplier !== undefined ? { weight_multiplier: item.weight_multiplier } : {}),
        quantity: item.quantity,
        ...(item.extras !== undefined ? { extras: item.extras } : {}),
      },
    });
    if (!addRes.ok) {
      throw new Error(`Add to cart failed (${addRes.status}): ${JSON.stringify(addRes.body)}`);
    }
  }

  const orderType = spec.type ?? 'web_delivery';
  const branchId = spec.branch_id ?? s.site.branches.main.id;
  const addressId =
    spec.address_id !== undefined
      ? spec.address_id
      : orderType === 'web_delivery'
        ? s.site.addresses.main.id
        : null;

  const placeRes = await siteFetch<{
    success: boolean;
    data?: { order_id: number; order_number: string };
    message?: string;
  }>(browser, '/api/orders/place', {
    method: 'POST',
    json: {
      branch_id: branchId,
      type: orderType,
      payment_method: spec.payment_method ?? 'cod',
      ...(addressId !== null ? { address_id: addressId } : {}),
      ...(spec.coupon_id ? { coupon_id: spec.coupon_id } : {}),
      ...(spec.note ? { note: spec.note } : {}),
    },
  });

  if (!placeRes.ok || !placeRes.body.data?.order_number) {
    throw new Error(`Place order failed (${placeRes.status}): ${JSON.stringify(placeRes.body)}`);
  }

  return {
    orderId: placeRes.body.data.order_id,
    orderNumber: placeRes.body.data.order_number,
  };
}
