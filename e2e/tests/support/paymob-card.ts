import type { Browser } from '@e2e-dev/web';
import { waitFor } from './ctl.js';

/**
 * Card tests run when the Paymob test card is in e2e/.env.e2e (all four
 * E2E_PAYMOB_TEST_CARD* values). Set E2E_PAYMOB_CARD_TESTS=0 to skip them.
 * Only Paymob's published test cards in test mode belong there.
 */
export function paymobCardTestsEnabled(): boolean {
  if (process.env.E2E_PAYMOB_CARD_TESTS === '0') return false;
  return Boolean(
    process.env.E2E_PAYMOB_TEST_CARD_NUMBER &&
      process.env.E2E_PAYMOB_TEST_CARD_EXPIRY &&
      process.env.E2E_PAYMOB_TEST_CARD_CVV &&
      process.env.E2E_PAYMOB_TEST_CARDHOLDER,
  );
}

export const PAYMOB_CARD_SKIP_REASON =
  'card tests need the Paymob test card in e2e/.env.e2e (E2E_PAYMOB_TEST_CARD_*), and E2E_PAYMOB_CARD_TESTS is not 0';

type Agent = { act(instruction: string): Promise<unknown> };

/**
 * Pays on Paymob's hosted test checkout with the test card from .env.e2e and
 * waits until Paymob sends the browser back to the shop (SITE_PUBLIC_URL).
 * The card values are typed into Paymob's page only and never logged.
 */
export async function payWithPaymobTestCard(browser: Browser, agent: Agent, checkoutUrl: string): Promise<void> {
  const cardNumber = process.env.E2E_PAYMOB_TEST_CARD_NUMBER ?? '';
  const cardExpiry = process.env.E2E_PAYMOB_TEST_CARD_EXPIRY ?? '';
  const cardCvv = process.env.E2E_PAYMOB_TEST_CARD_CVV ?? '';
  const cardHolder = process.env.E2E_PAYMOB_TEST_CARDHOLDER ?? '';
  if (!(cardNumber && cardExpiry && cardCvv && cardHolder)) {
    throw new Error(PAYMOB_CARD_SKIP_REASON);
  }

  await browser.goto(checkoutUrl, { waitUntil: 'domcontentloaded' });
  await browser.waitForURL(/paymob\.com/, { timeout: 30_000 });

  // Hosted checkout selectors documented in turbo_tenant tests/e2e/plugins/order-management/19-paymob-sandbox.live.spec.ts.
  const setCardField = async (selector: string, val: string): Promise<boolean> =>
    browser.evaluate<boolean, { selector: string; val: string }>(
      ({ selector: sel, val: value }) => {
        const el = document.querySelector<HTMLInputElement>(sel);
        if (!el) return false;
        const proto = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');
        if (proto?.set) {
          proto.set.call(el, value);
        } else {
          el.value = value;
        }
        el.dispatchEvent(new Event('input', { bubbles: true }));
        el.dispatchEvent(new Event('change', { bubbles: true }));
        return true;
      },
      { selector, val },
    );

  await waitFor(() => setCardField('#number', cardNumber), 20_000, 500);
  await setCardField('#expiry', cardExpiry);
  await setCardField('input[placeholder="CVV"]', cardCvv);
  await setCardField('input[placeholder="ex. Abdullah Adel"]', cardHolder);
  const clickedPay = await waitFor(
    () =>
      browser.evaluate<boolean>(() => {
        const btn = document.querySelector<HTMLButtonElement>('#pay-button');
        if (!btn || btn.disabled) return false;
        btn.click();
        return true;
      }),
    10_000,
    250,
  );
  if (!clickedPay) throw new Error('Paymob pay button never became clickable');

  // If Paymob's sandbox shows a 3-D Secure screen, the agent continues it without entering card details.
  const publicHost = new URL(process.env.SITE_PUBLIC_URL!).hostname;
  const backToShop = new RegExp(publicHost.replace(/\./g, '\\.'));
  try {
    await browser.waitForURL(backToShop, { timeout: 30_000 });
  } catch {
    await agent.act(
      'If a 3-D Secure sandbox verification screen is open, submit or continue the verification without entering card details, until redirected back to the shop.',
    );
    await browser.waitForURL(backToShop, { timeout: 60_000 });
  }
}
