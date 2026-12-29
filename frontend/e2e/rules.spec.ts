import { test, expect, Locator, Page } from '@playwright/test';
import type { LabelTally } from '../src/app/reader/labels/labels.models';
import type { RuleDraft, RuleDto } from '../src/app/settings/rules/rules-api';
import { aLabelTally, labelTallies } from '../src/testing/label-testing';
import { aRule } from '../src/testing/rule-testing';
import { aSubscription } from '../src/testing/subscription-testing';
import {
  countsJson,
  entryWire,
  stubEntryStates,
  stubOneFeedReader,
  subscriptionsJson,
} from './support/reader';

const LAYOUTS = [
  { name: 'desktop', use: { viewport: { width: 1280, height: 800 } } },
  {
    name: 'phone',
    use: { viewport: { width: 375, height: 667 }, isMobile: true, hasTouch: true },
  },
];

const FEEDS = subscriptionsJson([
  aSubscription({ id: 5, title: 'Golem', siteUrl: 'https://golem.invalid' }),
  aSubscription({ id: 6, title: 'Heise', siteUrl: 'https://heise.invalid' }),
]);

const LISTED_ENTRY = entryWire({ id: 1, title: 'Fixture entry' });
const MUTED_ENTRY = {
  ...entryWire({ id: 3, title: 'Fixture muted entry' }),
  mutedBy: { kind: 'words', term: '(g+)' },
};

const LONG_TERM = 'Donaudampfschifffahrtsgesellschaft'.padEnd(80, 'n');
const LONG_LABEL = 'Straßenbahnhaltestellenverzeichnis'.padEnd(60, 's');
const LONG_FEED_TITLE = 'Rindfleischetikettierungsanzeiger'.padEnd(60, 'r');

const ENERGY = aLabelTally({ id: 1, name: 'Energy' });
const CREATED_LABEL_ID = 8;
const CREATED_RULE_ID = 7;

const aMuteRule = (over: Partial<RuleDto> = {}): RuleDto =>
  aRule({ id: 5, term: '(g+)', matchCount: 1, ...over });

const aLabelRule = (labelId: number, over: Partial<RuleDto>): RuleDto =>
  aRule({ action: { type: 'label', labelId }, ...over });

interface Account {
  rules: RuleDto[];
  labels: LabelTally[];
  /** Every write the page sent, in order. */
  readonly writes: { method: string; path: string; body: unknown }[];
  /** The rule each request for muted posts narrowed to. */
  readonly mutedFor: (string | null)[];
}

/** One signed-in account held in the spec: each write is answered, and listed from then on, as it was sent. */
async function stubAccount(
  page: Page,
  held: Partial<Pick<Account, 'rules' | 'labels'>> = {},
): Promise<Account> {
  const account: Account = { rules: [], labels: [ENERGY], ...held, writes: [], mutedFor: [] };
  await stubOneFeedReader(page, 'Golem');
  await stubEntryStates(page, [LISTED_ENTRY, MUTED_ENTRY]);
  await stubFeeds(page);
  await stubLabels(page, account);
  await stubRules(page, account);
  await stubEntries(page, account);
  return account;
}

async function stubFeeds(page: Page): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/subscriptions',
    (route) => route.fulfill({ json: FEEDS }),
  );
  await page.route(
    (url) => url.pathname === '/api/subscriptions/counts',
    (route) => route.fulfill({ json: countsJson(FEEDS) }),
  );
}

async function stubLabels(page: Page, account: Account): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/labels',
    async (route) => {
      if (route.request().method() === 'POST') {
        const body = route.request().postDataJSON() as { name: string };
        account.writes.push({ method: 'POST', path: '/api/labels', body });
        const label = aLabelTally({ id: CREATED_LABEL_ID, name: body.name });
        account.labels = [...account.labels, label];
        return route.fulfill({ status: 201, json: { label } });
      }
      await route.fulfill({ json: labelTallies({ labels: account.labels }) });
    },
  );
}

async function stubRules(page: Page, account: Account): Promise<void> {
  await page.route(
    (url) => /^\/api\/me\/rules(\/\d+)?$/.test(url.pathname),
    async (route) => {
      const method = route.request().method();
      if (method === 'GET') return route.fulfill({ json: { rules: account.rules } });

      const path = new URL(route.request().url()).pathname;
      const body = route.request().postDataJSON() as RuleDraft | null;
      account.writes.push({ method, path, body });
      const id = method === 'POST' ? CREATED_RULE_ID : Number(path.split('/').at(-1));
      const others = account.rules.filter((rule) => rule.id !== id);
      if (body === null) {
        account.rules = others;
        return route.fulfill({ status: 204 });
      }
      const rule: RuleDto = {
        includeInDigest: false,
        ...body,
        id,
        matchCount: 1,
        matching: false,
        progress: null,
      };
      account.rules = [...others, rule];
      await route.fulfill({ status: method === 'POST' ? 201 : 200, json: { rule } });
    },
  );
}

async function stubEntries(page: Page, account: Account): Promise<void> {
  await page.route(
    (url) => url.pathname === '/api/entries',
    async (route) => {
      const params = new URL(route.request().url()).searchParams;
      if (params.get('muted') !== '1') {
        return route.fulfill({ json: { entries: [LISTED_ENTRY], nextCursor: null } });
      }
      const ruleId = params.get('rule');
      account.mutedFor.push(ruleId);
      const named = ruleId === null ? {} : { rule: MUTED_ENTRY.mutedBy };
      await route.fulfill({ json: { entries: [MUTED_ENTRY], nextCursor: null, ...named } });
    },
  );
}

const ruleRow = (page: Page): Locator => page.getByTestId('rule-row');

const ruleCard = (page: Page, title: string): Locator =>
  page.getByTestId('rule-card').filter({
    has: page.getByTestId('rule-card-title').getByText(title, { exact: true }),
  });

async function openCard(page: Page, title: string): Promise<void> {
  await ruleCard(page, title).locator('summary').first().click();
}

const labelGroup = (page: Page, label: string): Locator =>
  page.getByTestId('rule-group').filter({
    has: page.getByTestId('rule-group-label').getByText(label, { exact: true }),
  });

async function expectNoSidewaysScroll(page: Page): Promise<void> {
  const overflow = await page.evaluate(
    () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
  );
  expect(overflow).toBeLessThanOrEqual(0);
}

async function openNewRule(page: Page): Promise<Locator> {
  await page.goto('/settings/rules');
  await page.getByRole('button', { name: 'New rule', exact: true }).click();
  return page.getByRole('dialog', { name: 'New rule' });
}

async function openEditRule(page: Page): Promise<Locator> {
  await ruleRow(page).getByRole('button', { name: 'Edit rule “(g+)”' }).click();
  return page.getByRole('dialog', { name: 'Edit rule' });
}

async function pickAction(dialog: Locator, name: string): Promise<void> {
  await dialog.getByRole('combobox', { name: 'Action' }).click();
  await dialog.getByRole('option', { name }).click();
}

for (const layout of LAYOUTS) {
  test.describe(`rules on ${layout.name}`, () => {
    test.use(layout.use);

    test('a rule is made with a new label, turned into a mute, followed and removed', async ({
      page,
    }) => {
      const account = await stubAccount(page);
      const newRule = await openNewRule(page);
      await newRule.getByRole('textbox', { name: 'Words' }).fill('(g+)');
      await pickAction(newRule, 'Add label');
      const save = newRule.getByRole('button', { name: 'Add rule', exact: true });
      await expect(save).toBeDisabled();

      const labelMenu = newRule.getByRole('combobox', { name: 'Label', exact: true });
      await labelMenu.click();
      await newRule.getByRole('option', { name: 'New label' }).click();
      const nameField = newRule.getByRole('textbox', { name: 'Label name' });
      await expect(nameField).toBeFocused();
      await nameField.fill('Google');
      await newRule.getByRole('button', { name: 'Add', exact: true }).click();
      await expect(labelMenu).toHaveText(/Google/);
      await save.click();

      await expect(newRule).toHaveCount(0);
      await expect(ruleCard(page, 'Labelled automatically').getByTestId('rule-row')).toBeVisible();
      await expect(ruleRow(page)).toContainText('(g+)');
      await expect(labelGroup(page, 'Google').getByTestId('rule-row')).toBeVisible();
      await expect(
        ruleRow(page).getByRole('link', { name: '1 labelled', exact: true }),
      ).toHaveAttribute('href', `/?view=labeled&label=${CREATED_LABEL_ID}`);
      await expect(page.getByTestId('rules-show-all')).toHaveCount(0);

      const editRule = await openEditRule(page);
      await pickAction(editRule, 'Mute');
      await editRule.getByRole('button', { name: 'Save', exact: true }).click();
      await expect(editRule).toHaveCount(0);
      await expect(ruleCard(page, 'Muted words').getByTestId('rule-row')).toBeVisible();
      await expect(ruleCard(page, 'Labelled automatically')).toHaveCount(0);
      await expect(page.getByTestId('rule-group')).toHaveCount(0);

      await ruleRow(page).getByRole('link', { name: '1 hidden', exact: true }).click();
      await expect(page).toHaveURL(/\/settings\/rules\/muted\/7$/);
      await expect(page.getByText('Muted for “(g+)”')).toBeVisible();
      await expect(page.getByTestId('muted-post')).toContainText('Fixture muted entry');
      await expect(page.getByTestId('muted-post-reason')).toHaveCount(0);
      expect(account.mutedFor).toEqual(['7']);
      await page.getByTestId('muted-posts-back').click();
      await expect(page).toHaveURL(/\/settings\/rules$/);

      await openCard(page, 'Muted words');
      const removing = await openEditRule(page);
      await removing.getByRole('button', { name: 'Remove', exact: true }).click();
      const question = page.getByRole('dialog', { name: 'Remove rule' });
      await question.getByRole('button', { name: 'Remove', exact: true }).click();
      await expect(removing).toHaveCount(0);
      await expect(page.getByTestId('rules-start')).toBeVisible();

      const condition = { kind: 'words', term: '(g+)', allFeeds: true, subscriptionIds: [] };
      expect(account.writes).toEqual([
        { method: 'POST', path: '/api/labels', body: { name: 'Google' } },
        {
          method: 'POST',
          path: '/api/me/rules',
          body: {
            ...condition,
            action: { type: 'label', labelId: CREATED_LABEL_ID },
            includeInDigest: false,
          },
        },
        {
          method: 'PUT',
          path: '/api/me/rules/7',
          body: { ...condition, action: { type: 'mute' } },
        },
        { method: 'DELETE', path: '/api/me/rules/7', body: null },
      ]);
    });

    test('an open menu belongs to the dialog, shows whole and is all that Escape closes', async ({
      page,
    }) => {
      const labels = ['Energy', 'Climate', 'Football', 'Home', 'Politics', 'Travel', 'Work'].map(
        (name, index) => aLabelTally({ id: index + 1, name }),
      );
      await stubAccount(page, { labels });
      const dialog = await openNewRule(page);
      await pickAction(dialog, 'Add label');
      const trigger = dialog.getByRole('combobox', { name: 'Label', exact: true });
      await trigger.click();

      const list = page.locator('[aria-modal="true"]').getByRole('listbox', { name: 'Label' });
      await expect(list).toBeVisible();
      await expect(list.getByRole('option')).toHaveCount(labels.length + 1);
      await expect(list).toBeInViewport({ ratio: 1 });
      const createOption = list.getByRole('option', { name: 'New label' });
      await createOption.click({ trial: true });

      await page.keyboard.press('Escape');
      await expect(list).toHaveCount(0);
      await expect(dialog).toBeVisible();
      await expect(trigger).toBeFocused();

      await page.keyboard.press('Escape');
      await expect(dialog).toHaveCount(0);
    });
  });
}

test.describe('rules on a narrow screen', () => {
  test.use(LAYOUTS[1].use);

  test('an open card stays inside the screen with a long term and feed name', async ({ page }) => {
    const rule = aMuteRule({ term: LONG_TERM, allFeeds: false, subscriptionIds: [5] });
    await stubAccount(page, { rules: [rule] });
    const feeds = subscriptionsJson([aSubscription({ id: 5, title: LONG_FEED_TITLE })]);
    await page.route(
      (url) => url.pathname === '/api/subscriptions',
      (route) => route.fulfill({ json: feeds }),
    );

    await page.goto('/settings/rules');
    await openCard(page, 'Muted words');
    await expect(ruleRow(page)).toContainText(LONG_TERM);
    await expect(ruleRow(page).getByTestId('rule-feeds')).toBeVisible();
    await expectNoSidewaysScroll(page);
  });

  test('a label group sums its rules up, opens on its own and cuts a long label', async ({
    page,
  }) => {
    const labels = [
      aLabelTally({ id: 1, name: LONG_LABEL, articleCount: 3 }),
      aLabelTally({ id: 2, name: 'Energy' }),
    ];
    const rules = [
      aLabelRule(1, { id: 5, term: 'nightjet', matchCount: 3 }),
      aLabelRule(1, { id: 6, term: 'sleeper', matchCount: 2 }),
      aLabelRule(2, { id: 7, term: 'solar', matchCount: 0 }),
    ];
    await stubAccount(page, { labels, rules });

    await page.goto('/settings/rules');
    await openCard(page, 'Labelled automatically');
    const group = labelGroup(page, LONG_LABEL);
    await expect(group.getByTestId('rule-group-count')).toHaveText('2 rules');
    await expect(group.getByTestId('rule-group-total')).toHaveText('3 labelled');
    await expect(group.getByTestId('rule-group-terms')).toContainText('sleeper, nightjet');
    await expect(ruleRow(page).filter({ visible: true })).toHaveCount(0);

    await group.locator('summary').click();
    await expect(ruleRow(page).filter({ visible: true })).toHaveCount(2);
    await expect(group.getByTestId('rule-group-terms')).toHaveCount(0);
    await expectNoSidewaysScroll(page);
  });
});

for (const [old, current] of [
  ['/settings/muted-terms', '/settings/rules'],
  ['/settings/muted-terms/hidden', '/settings/rules/muted'],
  ['/settings/muted-terms/hidden/5', '/settings/rules/muted/5'],
]) {
  test(`the old address ${old} leads to ${current}`, async ({ page }) => {
    await stubAccount(page, { rules: [aMuteRule()] });

    await page.goto(old);

    await expect(page).toHaveURL((url) => url.pathname === current);
    if (current === '/settings/rules') await openCard(page, 'Muted words');
    await expect(
      page.getByTestId(current === '/settings/rules' ? 'rule-row' : 'muted-post'),
    ).toBeVisible();
  });
}

test('a rule still at work says so, then shows its count without a reload', async ({ page }) => {
  const account = await stubAccount(page, {
    rules: [aMuteRule({ matching: true, matchCount: 0 })],
  });

  await page.goto('/settings/rules');
  const card = ruleCard(page, 'Muted words');
  await expect(card.getByTestId('rule-card-matching')).toBeVisible();
  await expect(card.getByRole('progressbar', { name: 'Matching' })).toBeVisible();
  await expect(card.getByTestId('rule-card-total')).toHaveText('Nothing hidden yet');
  await openCard(page, 'Muted words');
  await expect(ruleRow(page)).toContainText('Matching');
  await expect(ruleRow(page).getByRole('progressbar', { name: 'Matching' })).toBeVisible();
  await expect(ruleRow(page).getByTestId('rule-count')).toHaveCount(0);

  account.rules = [aMuteRule({ matchCount: 4 })];
  // The page asks every five seconds.
  await expect(ruleRow(page).getByRole('link', { name: '4 hidden', exact: true })).toBeVisible({
    timeout: 15_000,
  });
  await expect(ruleRow(page)).not.toContainText('Matching');
  await expect(card.getByTestId('rule-card-total')).toHaveText('4 hidden');
});

test('a rule is limited to one feed and opened up again', async ({ page }) => {
  const account = await stubAccount(page);
  const newRule = await openNewRule(page);
  await newRule.getByRole('textbox', { name: 'Words' }).fill('(g+)');
  await newRule.getByRole('button', { name: 'Only these feeds', exact: true }).click();
  await newRule.getByRole('checkbox', { name: /^Golem/ }).check();
  await newRule.getByRole('button', { name: 'Add rule', exact: true }).click();

  const feeds = ruleRow(page).getByTestId('rule-feeds');
  await expect(feeds).toBeVisible();
  const shownFeeds = feeds.locator('> [aria-hidden="true"]');
  // A feed without a favicon draws an icon ligature, which is text, before its name.
  const onlyInGolem = /Only in\s+(rss_feed)?Golem/;
  await expect(shownFeeds).toContainText(onlyInGolem);

  const abandoned = await openEditRule(page);
  await expect(abandoned.getByRole('checkbox', { name: /^Golem/ })).toBeChecked();
  await expect(abandoned.getByRole('checkbox', { name: /^Heise/ })).not.toBeChecked();
  await abandoned.getByRole('button', { name: 'All feeds', exact: true }).click();
  await page.keyboard.press('Escape');
  await expect(abandoned).toHaveCount(0);
  await expect(shownFeeds).toContainText(onlyInGolem);

  const editRule = await openEditRule(page);
  await editRule.getByRole('button', { name: 'All feeds', exact: true }).click();
  await editRule.getByRole('button', { name: 'Save', exact: true }).click();
  await expect(editRule).toHaveCount(0);
  await expect(ruleRow(page)).toBeVisible();
  await expect(feeds).toHaveCount(0);

  expect(account.writes.map(({ method, body }) => ({ method, body }))).toEqual([
    {
      method: 'POST',
      body: {
        kind: 'words',
        term: '(g+)',
        allFeeds: false,
        subscriptionIds: [5],
        action: { type: 'mute' },
      },
    },
    {
      method: 'PUT',
      body: {
        kind: 'words',
        term: '(g+)',
        allFeeds: true,
        subscriptionIds: [],
        action: { type: 'mute' },
      },
    },
  ]);
});

test('"Show all muted posts" lists what every rule hides, each post with its reason', async ({
  page,
}) => {
  const account = await stubAccount(page, { rules: [aMuteRule()] });

  await page.goto('/settings/rules');
  await page.getByRole('link', { name: 'Show all muted posts', exact: true }).click();

  await expect(page).toHaveURL(/\/settings\/rules\/muted$/);
  await expect(page.getByText('Muted posts', { exact: true })).toBeVisible();
  await expect(page.getByRole('navigation', { name: 'Settings' })).toBeVisible();
  await expect(page.locator('app-sidebar')).toHaveCount(0);
  await expect(page.getByTestId('muted-post')).toHaveCount(1);
  await expect(page.getByTestId('muted-post-reason')).toHaveText('Muted for “(g+)”');
  await expect(page.getByTestId('muted-post-source')).toContainText('Fixture feed');
  expect(account.mutedFor).toEqual([null]);
});

test('the reader offers no way to muted posts', async ({ page }) => {
  await stubAccount(page, { rules: [aMuteRule()] });

  await page.goto('/?view=all');
  await expect(page.getByText('Fixture entry')).toBeVisible();
  await expect(page.getByRole('link', { name: /muted/i })).toHaveCount(0);
});
