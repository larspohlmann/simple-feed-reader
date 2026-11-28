// The demo account has no labels, so the collections shots borrow some: three labels on a few of
// its favorites and one kept entry. Teardown deletes exactly the labels setup created, which
// detaches them; the favorites and kept entries themselves stay as they were.
//
//   node --env-file=.env.screenshots labels-setup.mjs            # create and attach
//   node --env-file=.env.screenshots labels-setup.mjs teardown   # delete them again
import { chromium } from '@playwright/test';
import { existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { LABELS_STATE, LABEL_NAMES, openApiSession, RAW } from './lib.mjs';

const FAVORITES_PER_LABEL = 2;
const MINIMUM_FAVORITES = LABEL_NAMES.length * FAVORITES_PER_LABEL;
const teardown = process.argv[2] === 'teardown';

if (teardown && !existsSync(LABELS_STATE)) {
  console.log('Nothing borrowed');
  process.exit(0);
}
if (!teardown && existsSync(LABELS_STATE)) {
  console.error('Labels already borrowed; run teardown first');
  process.exit(1);
}

const browser = await chromium.launch();
const api = await openApiSession(browser);

const entryIds = async (view) =>
  (await api('GET', `/api/entries?view=${view}`)).json.entries.map((entry) => entry.id);

if (teardown) {
  const { labelIds } = JSON.parse(readFileSync(LABELS_STATE, 'utf8'));
  for (const id of labelIds) {
    console.log(`label ${id} deleted: ${(await api('DELETE', `/api/labels/${id}`)).status}`);
  }
  rmSync(LABELS_STATE);
} else {
  const favorites = await entryIds('favorites');
  const kept = await entryIds('kept');
  if (favorites.length < MINIMUM_FAVORITES) {
    console.error(`The demo has ${favorites.length} favorites; labels need ${MINIMUM_FAVORITES}`);
    await browser.close();
    process.exit(1);
  }
  mkdirSync(RAW, { recursive: true });
  const labelIds = [];
  for (const [index, name] of LABEL_NAMES.entries()) {
    const created = await api('POST', '/api/labels', { name });
    if (created.status !== 201)
      throw new Error(`Creating label ${name} answered ${created.status}`);
    const labelId = created.json.label.id;
    labelIds.push(labelId);
    writeFileSync(LABELS_STATE, JSON.stringify({ labelIds }));
    const start = index * FAVORITES_PER_LABEL;
    const labelled = favorites.slice(start, start + FAVORITES_PER_LABEL);
    if (index === 0 && kept.length > 0) labelled.push(kept[0]);
    for (const entryId of labelled) {
      await api('PUT', `/api/entries/${entryId}/labels/${labelId}`);
    }
    console.log(`${name}: ${labelled.length} entries`);
  }
}
await browser.close();
