import { execFile } from 'node:child_process';
import { existsSync, readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

const execFileAsync = promisify(execFile);

const __dirname = path.dirname(fileURLToPath(import.meta.url));
export const E2E_DIR = path.resolve(__dirname, '../..');
export const POS_URL = process.env.POS_URL ?? 'http://localhost:8001';
export const SITE_URL = process.env.SITE_URL ?? 'http://e2e.localhost:8000';
export const SITE_PUBLIC_URL = (process.env.SITE_PUBLIC_URL ?? '').replace(/\/+$/, '');

export interface SeedData {
  pos: {
    products: string[];
    product_ids: Record<string, number>;
    cup_id: number;
    admin: string;
  };
  site: {
    tenant: string;
    domains: string[];
    products: {
      simple_coffee: {
        id: number;
        name: string;
        pos_ref: string;
        sell_by_weight: boolean;
        variants: Record<string, { id: number; name: string; price: number }>;
        weight_options: Record<string, { id: number; value: number; label: string }>;
      };
      espresso: { id: number; name: string; pos_ref: string; category_id: number };
      latte: { id: number; name: string; pos_ref: string; category_id: number };
      juice: {
        id: number;
        name: string;
        pos_ref: string;
        category_id: number;
        extra_option_id: number;
        variants: {
          small: { id: number; name: string; pos_ref: string | null; effective_pos_ref: string };
          large: { id: number; name: string; pos_ref: string };
        };
      };
      water: {
        id: number;
        name: string;
        name_ar: string | null;
        price: number;
        pos_ref: string;
        category_id: number;
      };
    };
    guest_checkout: boolean;
    extras: {
      extra_milk: { id: number; name: string; pos_ref: string };
      gensing: { id: number; name: string; pos_ref: string | null };
    };
    package: {
      id: number;
      name: string;
      price: number;
      groups: Array<{
        id: number;
        name: string;
        items: Array<{ id: number; product_id: number; pos_ref: string }>;
      }>;
    };
    coupons: Record<string, { id: number; code: string; type: string; value: number }>;
    branches: {
      main: { id: number; name: string };
      second: { id: number; name: string };
    };
    areas: {
      downtown: { id: number; name: string; branch_id: number; shipping_cost: number };
      nasr_city: { id: number; name: string; branch_id: number; shipping_cost: number };
    };
    addresses: {
      main: { id: number; area_id: number };
      second: { id: number; area_id: number };
    };
  };
}

export interface DeliveryAttempt {
  attempt_number: number;
  queue_attempt: number | null;
  trigger: string | null;
  outcome: string;
  error: string | null;
  started_at: string | null;
  submitted_at: string | null;
  finished_at: string | null;
  duration_ms: number | null;
}

export interface DeliveryState {
  id: number;
  status: string;
  attempts_count: number;
  failures_count: number;
  run_attempts_count: number;
  long_retry_round: number;
  next_retry_at: string | null;
  unreachable_since: string | null;
  sent_at: string | null;
  generation: string;
  last_error: string | null;
  attempts: DeliveryAttempt[];
}

export interface SiteProduct {
  id: number;
  base_price: number;
  price_after_discount: number;
  is_active: boolean;
}

export interface SitePosChange {
  kind: 'return' | 'update';
  amount: number;
  payload: { type?: 'full' | 'partial'; lines?: Array<Record<string, unknown>>; before?: Record<string, number> };
}

export interface SiteOrder {
  pos_changes?: SitePosChange[];
  id: number;
  order_number: string;
  type: string;
  status: string;
  payment_status: string;
  payment_method: string | null;
  pos_status: string | null;
  pos_failure_reason: string | null;
  branch_id: number;
  branch_name: string | null;
  branch_link: string | null;
  address_id: number | null;
  guest_user_id: number | null;
  customer_name: string | null;
  customer_phone: string | null;
  delivery_address: Record<string, unknown> | null;
  note: string | null;
  coupon_code: string | null;
  sub_total: number;
  tax: number;
  service: number;
  discount: number;
  delivery_fee: number;
  total: number;
  merchant_order_id: string | null;
  transaction_id: string | null;
  paymob_order_id: string | null;
  idempotency_key: string;
  status_events: Array<{
    from_status: string | null;
    to_status: string;
    source: string | null;
  }>;
  order_pos_delivery: DeliveryState | null;
}

export interface GuestOrder extends SiteOrder {
  is_guest: boolean;
  guest_user: {
    id: number;
    name: string;
    phone: string;
    phone_country_code: string;
    area_id: number | null;
  } | null;
}

export interface CatalogDiffItem {
  id: number;
  name: string;
  posRef: string;
  product_id: number;
  localPrice: number;
  localPriceAfterDiscount: number;
  masterPrice: number;
  masterPriceAfterDiscount: number;
}

export interface CatalogDiffResult {
  count: number;
  items: CatalogDiffItem[];
}

export interface PosOrderLine {
  id: number;
  product_id: number;
  product_ref: string | null;
  product_name: string | null;
  quantity: number;
  price: number;
  total: number;
  notes: string | null;
}

export interface PosOrder {
  id: number;
  order_number: string;
  type: string;
  status: string;
  payment_status: string;
  web_order_key: string | null;
  web_preferences: Record<string, unknown> | null;
  customer: {
    id: number;
    name: string;
    phone: string;
    region: string;
    address: string;
  } | null;
  order_notes: string | null;
  kitchen_notes: string | null;
  sub_total: number;
  tax: number;
  discount: number;
  service: number;
  total: number;
  web_pos_diff: number | null;
  shift_id: number;
  lines: PosOrderLine[];
}

export interface PosPayloadResult {
  order_number: string;
  url: string;
  headers: Record<string, string>;
  payload: Record<string, unknown>;
}

export interface MetaContentsResult {
  order_number: string;
  event_id: string;
  content_ids: string[];
  contents: Array<{ id: string; quantity: number; item_price: number }>;
  num_items: number;
}

export interface WebhookReplayResult {
  skipped?: string;
  order_number?: string;
  bad_hmac?: boolean;
  http_status?: number;
  body?: Record<string, unknown> | string;
  payment_status?: string;
}

export interface CallbackUrlResult {
  order_id: number;
  order_number: string;
  url_path: string;
  query: Record<string, string>;
}

export interface PaymentEventsResult {
  order_number: string;
  merchant_order_id: string | null;
  payment_status: string;
  transaction_id: string | null;
  count: number;
  events: Array<{
    id: number;
    gateway: string;
    transaction_id: string;
    merchant_order_id: string;
    event_type: string | null;
    amount_cents: number;
    result: string;
  }>;
}

export interface DeliveryEligibilityResult {
  order_number: string;
  status: string;
  payment_status: string;
  pos_status: string | null;
  eligible: boolean;
  blocking_reason: string | null;
}

export interface PaymentRecoveryCheckResult {
  order_number: string;
  payment_status: string;
  pos_status: string | null;
  schedule_run_exit: number;
  scheduled_tasks: string[];
  payment_artisan_commands: string[];
  paymob_service_methods: string[];
}

function resolveBash(): string {
  if (process.platform === 'win32') {
    const gitBash = 'C:\\Program Files\\Git\\bin\\bash.exe';
    if (existsSync(gitBash)) {
      return gitBash;
    }
  }
  return 'bash';
}

export async function ctl<T = Record<string, unknown>>(
  action: string,
  ...args: Array<string | number>
): Promise<T> {
  const bash = resolveBash();
  const cmdArgs = [path.join(E2E_DIR, 'stack.sh'), 'ctl', action, ...args.map(String)];
  for (let attempt = 0; attempt < 2; attempt++) {
    try {
      const { stdout } = await execFileAsync(bash, cmdArgs, {
        cwd: E2E_DIR,
        timeout: 120_000,
        maxBuffer: 10 * 1024 * 1024,
      });
      const line = stdout.trim().split(/\r?\n/).pop() ?? '';
      return JSON.parse(line) as T;
    } catch (err) {
      const e = err as { code?: number | string; stdout?: string; stderr?: string; message?: string };
      // Windows Git Bash (MSYS2) can rarely exit 0xC0000005 before running anything.
      if (attempt === 0 && e.code === 3221225477 && !e.stdout && !e.stderr) {
        await new Promise((resolve) => setTimeout(resolve, 250));
        continue;
      }
      throw new Error(
        `ctl ${action} ${args.join(' ')} failed (code=${String(e.code ?? '?')}): stdout=${e.stdout ?? ''} stderr=${e.stderr ?? ''} ${e.message ?? ''}`,
      );
    }
  }
  throw new Error(`ctl ${action} failed unexpectedly`);
}

export function seed(): SeedData {
  const raw = readFileSync(path.join(E2E_DIR, '.e2e', 'seed.json'), 'utf8');
  return JSON.parse(raw) as SeedData;
}

export async function waitFor<T>(
  fn: () => Promise<T | null | false | undefined>,
  timeoutMs = 60_000,
  intervalMs = 1_000,
): Promise<T> {
  const deadline = Date.now() + timeoutMs;
  let lastError: unknown;
  while (Date.now() < deadline) {
    try {
      const value = await fn();
      if (value) {
        return value;
      }
    } catch (err) {
      lastError = err;
    }
    await new Promise((resolve) => setTimeout(resolve, intervalMs));
  }
  if (lastError) {
    throw lastError;
  }
  throw new Error(`waitFor timed out after ${timeoutMs}ms`);
}

export function parsePosNotes(notes: string | null | undefined): Record<string, string> {
  if (!notes) {
    return {};
  }
  const trimmed = notes.trim();
  const rawJson = trimmed.startsWith('json::') ? trimmed.slice('json::'.length) : trimmed;
  if (!rawJson.startsWith('{')) {
    return {};
  }
  return JSON.parse(rawJson) as Record<string, string>;
}

export async function waitForOrderSent(orderNumber: string, timeoutMs = 60_000): Promise<SiteOrder> {
  return waitFor(async () => {
    const order = await ctl<SiteOrder>('order', orderNumber);
    if (order.pos_status === 'failed') {
      throw new Error(`Order ${orderNumber} failed POS delivery: ${order.pos_failure_reason ?? 'unknown'}`);
    }
    return order.pos_status === 'sent' ? order : null;
  }, timeoutMs);
}

export async function waitForQuickTriesEnd(orderNumber: string, timeoutMs = 90_000): Promise<SiteOrder> {
  return waitFor(async () => {
    const order = await ctl<SiteOrder>('order', orderNumber);
    const d = order.order_pos_delivery;
    return d && d.status === 'retry_wait' && d.long_retry_round === 1 ? order : null;
  }, timeoutMs);
}

export function formatOrderBreakdown(siteOrder: SiteOrder, posOrder: PosOrder): string {
  const lineSummary = posOrder.lines
    .map(
      (l) =>
        `  - [${l.product_ref ?? '?'}] ${l.product_name ?? ''}: qty=${l.quantity} price=${l.price} total=${l.total} notes=${JSON.stringify(l.notes)}`,
    )
    .join('\n');

  return [
    `Order ${siteOrder.order_number}: POS total (${posOrder.total}) !== website total (${siteOrder.total})`,
    `Website: sub_total=${siteOrder.sub_total} discount=${siteOrder.discount} tax=${siteOrder.tax} service=${siteOrder.service} delivery_fee=${siteOrder.delivery_fee} total=${siteOrder.total}`,
    `POS:     sub_total=${posOrder.sub_total} discount=${posOrder.discount} tax=${posOrder.tax} service=${posOrder.service} total=${posOrder.total} web_pos_diff=${String(posOrder.web_pos_diff)}`,
    `POS lines (${posOrder.lines.length}):`,
    lineSummary || '  (none)',
  ].join('\n');
}

export function assertPosTotalsMatch(siteOrder: SiteOrder, posOrder: PosOrder): void {
  const siteCents = Math.round(siteOrder.total * 100);
  const posCents = Math.round(posOrder.total * 100);
  if (siteCents !== posCents) {
    throw new Error(formatOrderBreakdown(siteOrder, posOrder));
  }
}
