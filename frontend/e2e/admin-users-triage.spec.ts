import { expect, Locator, Page, test } from '@playwright/test';
import {
  presetLocalStorage,
  STUB_PROFILE,
  stubAccountProfile,
  stubAuthToken,
} from './support/auth';

const SELF_ID = STUB_PROFILE.id;
const LONG_EMAIL = `${'a-very-long-local-part-'.repeat(2)}x@example.invalid`;

function account(id: number, email: string, overrides: Record<string, unknown> = {}) {
  return {
    id,
    email,
    status: 'active',
    roles: ['ROLE_USER'],
    createdAt: '2026-07-01T00:00:00+00:00',
    approvedAt: '2026-07-02T00:00:00+00:00',
    identities: [],
    feedsCount: 12,
    tagsCount: 3,
    lastLoginAt: '2026-11-01T08:00:00+00:00',
    trialEndsAt: null,
    maxSubscriptions: null,
    ...overrides,
  };
}

const USERS = [
  account(SELF_ID, 'admin@example.invalid', { roles: ['ROLE_ADMIN'] }),
  account(2, LONG_EMAIL, {
    status: 'pending_approval',
    approvedAt: null,
    identities: ['google'],
    feedsCount: 0,
    tagsCount: 0,
    lastLoginAt: null,
  }),
  account(3, 'ada@example.invalid'),
  account(4, 'grace@example.invalid', { feedsCount: 1, tagsCount: 1 }),
  account(5, 'linus@example.invalid'),
  account(6, 'margaret@example.invalid', { status: 'suspended' }),
  account(7, 'jamie.park@example.de', {
    status: 'pending_approval',
    approvedAt: null,
    lastLoginAt: null,
  }),
];

interface Layout {
  name: string;
  viewport: { width: number; height: number };
  lang: 'en' | 'de';
  labels: { suspend: string; approve: string; reject: string };
  phone: boolean;
}

const LAYOUTS: Layout[] = [
  {
    name: 'desktop',
    viewport: { width: 1280, height: 900 },
    lang: 'en',
    labels: { suspend: 'Suspend', approve: 'Approve', reject: 'Reject' },
    phone: false,
  },
  {
    name: 'phone, German',
    viewport: { width: 375, height: 812 },
    lang: 'de',
    labels: { suspend: 'Sperren', approve: 'Genehmigen', reject: 'Ablehnen' },
    phone: true,
  },
];

async function openUsers(page: Page, lang: string): Promise<void> {
  await stubAuthToken(page);
  await presetLocalStorage(page, { 'sfr.lang': lang });
  await page.route('https://www.gravatar.com/**', (route) => route.fulfill({ status: 404 }));
  await page.route('**/api/image-proxy**', (route) => route.fulfill({ status: 404 }));
  await stubAccountProfile(
    page,
    {},
    { profile: { email: 'admin@example.invalid', roles: ['ROLE_ADMIN'], locale: lang } },
  );
  await page.route('**/api/admin/users*', (route) => route.fulfill({ json: { users: USERS } }));
  await page.goto('/settings/admin/users');
  await expect(page.locator('li.row')).toHaveCount(USERS.length);
}

async function box(locator: Locator) {
  const found = await locator.boundingBox();
  if (!found) throw new Error('element has no box');
  return found;
}

async function rightEdge(locator: Locator): Promise<number> {
  const { x, width } = await box(locator);
  return x + width;
}

for (const layout of LAYOUTS) {
  test.describe(`admin users triage, ${layout.name}`, () => {
    test.use({ viewport: layout.viewport });

    test.beforeEach(async ({ page }) => {
      await openUsers(page, layout.lang);
    });

    test('every chevron sits at the same x', async ({ page }) => {
      const chevrons = page.locator('li.row app-icon.chev');
      await expect(chevrons).toHaveCount(USERS.length);
      const xs = await Promise.all((await chevrons.all()).map(async (chev) => (await box(chev)).x));
      for (const x of xs) expect(Math.abs(x - xs[0])).toBeLessThanOrEqual(1);
    });

    test('pending rows offer Approve and Reject, and nothing offers Suspend', async ({ page }) => {
      const pending = page.locator('li.row', { hasText: LONG_EMAIL });
      await expect(pending.getByRole('button', { name: layout.labels.approve })).toBeVisible();
      await expect(pending.getByRole('button', { name: layout.labels.reject })).toBeVisible();
      await expect(
        page.locator('li.row').getByRole('button', { name: layout.labels.suspend }),
      ).toHaveCount(0);
    });

    test('the filters stay on one line without vertical overflow', async ({ page }) => {
      const filters = page.locator('.filters');
      const ys = await Promise.all(
        (await filters.getByRole('button').all()).map(async (button) => (await box(button)).y),
      );
      expect(ys.length).toBeGreaterThan(1);
      for (const y of ys) expect(Math.abs(y - ys[0])).toBeLessThanOrEqual(1);
      const overflow = await filters.evaluate(
        (element) => element.scrollHeight - element.clientHeight,
      );
      expect(overflow).toBeLessThanOrEqual(0);
    });

    test('each chevron and badge stays inside its row', async ({ page }) => {
      for (const row of await page.locator('li.row').all()) {
        const edge = await rightEdge(row);
        expect(await rightEdge(row.locator('app-icon.chev'))).toBeLessThanOrEqual(edge + 1);
        for (const badge of await row.locator('.badge').all()) {
          expect(await rightEdge(badge)).toBeLessThanOrEqual(edge + 1);
        }
      }
    });

    test('every status badge shows its whole label', async ({ page }) => {
      const badges = await page.locator('li.row .badge').all();
      expect(badges.length).toBeGreaterThan(1);
      for (const badge of badges) {
        const clipped = await badge.evaluate(
          (element) => element.scrollWidth - element.clientWidth,
        );
        expect(clipped).toBeLessThanOrEqual(0);
      }
    });

    if (layout.phone) {
      test('the page never scrolls sideways', async ({ page }) => {
        const overflow = await page.evaluate(
          () => document.documentElement.scrollWidth - window.innerWidth,
        );
        expect(overflow).toBeLessThanOrEqual(0);
      });

      test('a long email ellipsises while the pending badge stays visible', async ({ page }) => {
        const pending = page.locator('li.row', { hasText: LONG_EMAIL });
        const email = pending.locator('a.email');
        const clipped = await email.evaluate(
          (element) => element.scrollWidth - element.clientWidth,
        );
        expect(clipped).toBeGreaterThan(0);
        await expect(pending.locator('.badge').first()).toBeVisible();
      });

      test('an email that fits its line keeps it whole and pushes the badge under it', async ({
        page,
      }) => {
        const pending = page.locator('li.row', { hasText: 'jamie.park@example.de' });
        const email = pending.locator('a.email');
        const clipped = await email.evaluate(
          (element) => element.scrollWidth - element.clientWidth,
        );
        expect(clipped).toBeLessThanOrEqual(0);
        const emailBox = await box(email);
        const badge = await box(pending.locator('.badge').first());
        expect(badge.y).toBeGreaterThanOrEqual(emailBox.y + emailBox.height);
      });

      test("a pending row's buttons take their own line in the text column", async ({ page }) => {
        const pending = page.locator('li.row', { hasText: LONG_EMAIL });
        const email = await box(pending.locator('a.email'));
        const approve = await box(pending.getByRole('button', { name: layout.labels.approve }));
        const meta = await box(pending.locator('.meta'));
        expect(approve.y).toBeGreaterThanOrEqual(email.y + email.height);
        expect(approve.y).toBeGreaterThanOrEqual(meta.y + meta.height);
        expect(approve.x).toBeGreaterThan(await rightEdge(pending.locator('app-avatar')));
        expect(Math.abs(approve.x - email.x)).toBeLessThanOrEqual(1);
        expect(await rightEdge(pending.locator('.acts'))).toBeLessThanOrEqual(
          (await box(pending.locator('app-icon.chev'))).x,
        );
      });
    } else {
      test("a pending row's buttons stay on the row", async ({ page }) => {
        const pending = page.locator('li.row', { hasText: LONG_EMAIL });
        const email = await box(pending.locator('a.email'));
        const approve = await box(pending.getByRole('button', { name: layout.labels.approve }));
        expect(approve.y).toBeLessThan(email.y + email.height);
      });
    }

    test('clicking a row meta line opens that account', async ({ page }) => {
      const meta = page.locator('li.row', { hasText: 'ada@example.invalid' }).locator('.meta');
      const { x, y, width, height } = await box(meta);
      await page.mouse.click(x + width / 2, y + height / 2);
      await expect(page).toHaveURL(/\/settings\/admin\/users\/3$/);
    });
  });
}
