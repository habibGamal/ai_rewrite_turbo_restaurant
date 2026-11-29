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
    };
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

export interface SiteOrder {
  id: number;
  order_number: string;
  type: string;
  status: string;
  payment_status: string;
  payment_method: string | null;
  pos_status: string | null;
  pos_failure_reason: string | null;
  branch_id: number;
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
  order_pos_delivery: DeliveryState | null;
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
    throw new Error(
      `ctl ${action} ${args.join(' ')} failed (code=${String(e.code ?? '?')}): stdout=${e.stdout ?? ''} stderr=${e.stderr ?? ''} ${e.message ?? ''}`,
    );
  }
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
