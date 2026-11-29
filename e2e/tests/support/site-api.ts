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

export interface ProductCartItemSpec {
  type?: 'product';
  product_id: number;
  variant_id?: number | null;
  weight_option_value_id?: number | null;
  weight_multiplier?: number;
  quantity: number;
  extras?: Array<{ id: number; quantity: number }>;
  notes?: string | null;
}

export interface PackageSelectionSpec {
  package_item_id: number;
  quantity: number;
  variant_id?: number | null;
  extras?: Array<{ id: number; quantity: number }>;
  notes?: string | null;
}

export interface PackageCartItemSpec {
  type: 'package';
  package_id: number;
  quantity: number;
  selections: PackageSelectionSpec[];
  notes?: string | null;
}

export type CartItemSpec = ProductCartItemSpec | PackageCartItemSpec;

export interface GuestDataSpec {
  name: string;
  phone: string;
  phone_country_code?: string;
  email?: string | null;
  street?: string | null;
  building?: string | null;
  floor?: string | null;
  apartment?: string | null;
  city?: string | null;
  area_id?: number | null;
}

export interface NewAddressSpec {
  area_id: number;
  phone_number: string;
  street: string;
  building: string;
  floor: string;
  apartment: string;
  notes?: string | null;
  is_default?: boolean;
}

export interface PlaceOrderSpec {
  items: CartItemSpec[];
  branch_id?: number;
  address_id?: number | null;
  new_address?: NewAddressSpec;
  type?: 'web_delivery' | 'web_takeaway';
  payment_method?: 'cod' | 'paymob' | 'kashier';
  coupon_id?: number | null;
  coupon_code?: string | null;
  note?: string | null;
  auth?: 'default' | 'guest' | { email: string; password: string };
  guest_data?: GuestDataSpec;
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

export async function ensureGuestSession(app: WebApp, browser: Browser): Promise<void> {
  await app.open('/');

  const userRes = await siteFetch<{ user: { id: number; email: string } | null }>(
    browser,
    '/api/tenant/auth/user',
  );

  if (userRes.ok && userRes.body.user) {
    const logoutRes = await siteFetch(browser, '/api/tenant/auth/logout', { method: 'POST' });
    if (!logoutRes.ok) {
      throw new Error(`Logout failed (${logoutRes.status}): ${JSON.stringify(logoutRes.body)}`);
    }
  }

  const clearRes = await siteFetch(browser, '/api/cart', { method: 'DELETE' });
  if (!clearRes.ok) {
    throw new Error(`Guest cart clear failed (${clearRes.status}): ${JSON.stringify(clearRes.body)}`);
  }
}

export async function registerCustomer(
  app: WebApp,
  browser: Browser,
  customer: { name: string; email: string; password?: string },
): Promise<{ id: number; name: string; email: string }> {
  await ensureGuestSession(app, browser);
  const password = customer.password ?? 'Password123!';
  const res = await siteFetch<{ user: { id: number; name: string; email: string } }>(
    browser,
    '/api/tenant/auth/register',
    {
      method: 'POST',
      json: {
        name: customer.name,
        email: customer.email,
        password,
        password_confirmation: password,
      },
    },
  );
  if (!res.ok || !res.body.user) {
    throw new Error(`Register failed (${res.status}): ${JSON.stringify(res.body)}`);
  }
  return res.body.user;
}

export async function createAddress(
  browser: Browser,
  address: NewAddressSpec,
): Promise<{ id: number; area_id: number; street: string }> {
  const res = await siteFetch<{
    success: boolean;
    data?: { id: number; area_id: number; street: string };
  }>(browser, '/api/locations-delivery/addresses', {
    method: 'POST',
    json: address,
  });
  if (!res.ok || !res.body.data?.id) {
    throw new Error(`Create address failed (${res.status}): ${JSON.stringify(res.body)}`);
  }
  return res.body.data;
}

export async function addCartItem(browser: Browser, item: CartItemSpec): Promise<void> {
  const payload =
    item.type === 'package'
      ? {
          type: 'package',
          package_id: item.package_id,
          quantity: item.quantity,
          selections: item.selections,
          ...(item.notes !== undefined && item.notes !== null ? { notes: item.notes } : {}),
        }
      : {
          product_id: item.product_id,
          ...(item.variant_id !== undefined ? { variant_id: item.variant_id } : {}),
          ...(item.weight_option_value_id !== undefined
            ? { weight_option_value_id: item.weight_option_value_id }
            : {}),
          ...(item.weight_multiplier !== undefined ? { weight_multiplier: item.weight_multiplier } : {}),
          quantity: item.quantity,
          ...(item.extras !== undefined ? { extras: item.extras } : {}),
          ...(item.notes !== undefined && item.notes !== null ? { notes: item.notes } : {}),
        };

  const addRes = await siteFetch(browser, '/api/cart/items', {
    method: 'POST',
    json: payload,
  });
  if (!addRes.ok) {
    throw new Error(`Add to cart failed (${addRes.status}): ${JSON.stringify(addRes.body)}`);
  }
}

export async function validateCoupon(
  browser: Browser,
  payload: { code: string; address_id?: number | null; guest_phone?: string | null },
): Promise<
  BrowserFetchResult<{
    success: boolean;
    message?: string;
    errors?: Record<string, string[]>;
    data?: { coupon: { id: number; code: string; discount: number; type: string; value: number } };
  }>
> {
  return siteFetch(browser, '/api/coupons/validate', {
    method: 'POST',
    json: {
      code: payload.code,
      ...(payload.address_id !== undefined && payload.address_id !== null
        ? { address_id: payload.address_id }
        : {}),
      ...(payload.guest_phone ? { guest_phone: payload.guest_phone } : {}),
    },
  });
}

export async function placeOrder(
  app: WebApp,
  browser: Browser,
  spec: PlaceOrderSpec,
): Promise<{ orderId: number; orderNumber: string; addressId: number | null }> {
  const s = seed();
  const authMode = spec.auth ?? 'default';

  if (authMode === 'guest') {
    await ensureGuestSession(app, browser);
  } else if (authMode === 'default') {
    await ensureLoggedIn(app, browser);
  } else {
    await ensureLoggedIn(app, browser, authMode.email, authMode.password);
  }

  for (const item of spec.items) {
    await addCartItem(browser, item);
  }

  const orderType = spec.type ?? 'web_delivery';
  const branchId = spec.branch_id ?? s.site.branches.main.id;

  let addressId: number | null = null;
  if (authMode !== 'guest') {
    if (spec.new_address) {
      const created = await createAddress(browser, spec.new_address);
      addressId = created.id;
    } else if (spec.address_id !== undefined) {
      addressId = spec.address_id;
    } else if (orderType === 'web_delivery') {
      addressId = s.site.addresses.main.id;
    }
  }

  let couponId = spec.coupon_id ?? null;
  if (couponId === null && spec.coupon_code) {
    const valRes = await validateCoupon(browser, {
      code: spec.coupon_code,
      address_id: addressId,
      guest_phone: spec.guest_data?.phone ?? null,
    });
    if (!valRes.ok || !valRes.body.data?.coupon?.id) {
      throw new Error(
        `Validate coupon ${spec.coupon_code} failed (${valRes.status}): ${JSON.stringify(valRes.body)}`,
      );
    }
    couponId = valRes.body.data.coupon.id;
  }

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
      ...(spec.guest_data ? { guest_data: spec.guest_data } : {}),
      ...(couponId !== null ? { coupon_id: couponId } : {}),
      ...(spec.note ? { note: spec.note } : {}),
    },
  });

  if (!placeRes.ok || !placeRes.body.data?.order_number) {
    throw new Error(`Place order failed (${placeRes.status}): ${JSON.stringify(placeRes.body)}`);
  }

  return {
    orderId: placeRes.body.data.order_id,
    orderNumber: placeRes.body.data.order_number,
    addressId,
  };
}
