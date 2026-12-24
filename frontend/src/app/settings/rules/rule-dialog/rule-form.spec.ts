import { signal } from '@angular/core';
import { aLabelTally } from '../../../../testing/label-testing';
import { LabelPill } from '../../../reader/labels/labels.models';
import { SubscriptionDto } from '../../../reader/models';
import { makeSubscription } from '../../../reader/testing/subscription.factory';
import { buildNameCollator } from '../rule-feeds';
import { RuleDto } from '../rules-api';
import { RuleForm } from './rule-form';

const HEISE = makeSubscription({ id: 1, title: 'Heise' });
const GOLEM = makeSubscription({ id: 2, title: 'Golem' });
const HOME = makeSubscription({
  id: 3,
  title: 'Home',
  social: { network: 'mastodon', accountId: 1, kind: 'home' },
});
const ENERGY = aLabelTally({ id: 7, name: 'Energy' });

const aRule = (over: Partial<RuleDto> = {}): RuleDto => ({
  id: 5,
  kind: 'words',
  term: 'crypto',
  allFeeds: true,
  subscriptionIds: [],
  action: { type: 'mute' },
  matchCount: 3,
  matching: false,
  ...over,
});

const chosen = (...subscriptionIds: number[]): Partial<RuleDto> => ({
  allFeeds: false,
  subscriptionIds,
});

describe('RuleForm', () => {
  const subscriptions = signal<readonly SubscriptionDto[]>([]);
  const labels = signal<readonly LabelPill[]>([]);

  const formFor = (rule: RuleDto | null): RuleForm =>
    new RuleForm(rule, { subscriptions, labels, collator: signal(buildNameCollator('en')) });

  beforeEach(() => {
    subscriptions.set([HEISE, GOLEM, HOME]);
    labels.set([ENERGY]);
  });

  it('starts a new rule as Words, All feeds, Mute', () => {
    const form = formFor(null);
    expect(form.draft()).toBeNull();

    form.term.set(' crypto ');

    expect(form.draft()).toEqual({
      kind: 'words',
      term: 'crypto',
      allFeeds: true,
      subscriptionIds: [],
      action: { type: 'mute' },
    });
  });

  it('has no draft for a blank term', () => {
    const form = formFor(aRule());
    form.term.set('  ');

    expect(form.draft()).toBeNull();
  });

  it('has no draft under Only these feeds until a feed is chosen', () => {
    const form = formFor(aRule());
    form.scope.set('only');
    expect(form.draft()).toBeNull();

    form.feeds.toggle(2);
    expect(form.draft()).toMatchObject(chosen(2));
  });

  it('leaves the chosen feeds out of a rule for all feeds, and keeps them for a way back', () => {
    const form = formFor(aRule(chosen(1, 2)));
    form.scope.set('all');
    expect(form.draft()).toMatchObject({ allFeeds: true, subscriptionIds: [] });

    form.scope.set('only');
    expect(form.draft()).toMatchObject(chosen(1, 2));
  });

  it('has no draft under Add label until a label is chosen', () => {
    const form = formFor(aRule());
    form.actionType.set('label');
    expect(form.draft()).toBeNull();

    form.labelId.set(7);
    expect(form.draft()?.action).toEqual({ type: 'label', labelId: 7 });
  });

  it('waits for a label it does not know yet, and never takes another', () => {
    labels.set([]);
    const form = formFor(aRule({ action: { type: 'label', labelId: 7 } }));
    expect(form.draft()).toBeNull();

    labels.set([aLabelTally({ id: 8 })]);
    expect(form.draft()).toBeNull();

    labels.set([aLabelTally({ id: 8 }), ENERGY]);
    expect(form.draft()?.action).toEqual({ type: 'label', labelId: 7 });
  });

  it('opens a rule whose feeds are all gone on Only these feeds, with none chosen', () => {
    const form = formFor(aRule(chosen()));

    expect(form.scope()).toBe('only');
    expect(form.draft()).toBeNull();
  });

  describe('another kind', () => {
    it('keeps the term, the feeds and the action', () => {
      const form = formFor(aRule({ ...chosen(1), action: { type: 'label', labelId: 7 } }));
      form.kind.set('title');

      expect(form.draft()).toEqual({
        kind: 'title',
        term: 'crypto',
        ...chosen(1),
        action: { type: 'label', labelId: 7 },
      });
    });

    it('offers and keeps social feeds only for Account, and has the others back for Words', () => {
      const form = formFor(aRule(chosen(1, 3)));
      form.kind.set('account');

      expect(form.offeredFeeds().map((feed) => feed.name)).toEqual(['Home']);
      expect(form.feeds.chips().map((feed) => feed.name)).toEqual(['Home']);
      expect(form.draft()).toMatchObject(chosen(3));

      form.kind.set('words');
      expect(form.draft()).toMatchObject(chosen(1, 3));
    });

    it('has no draft for Account when none of the chosen feeds is social', () => {
      const form = formFor(aRule(chosen(1)));
      form.kind.set('account');

      expect(form.draft()).toBeNull();
    });
  });

  describe('hasChanged', () => {
    it('is always so for a new rule', () => {
      expect(formFor(null).hasChanged()).toBe(true);
    });

    it.each<[string, Partial<RuleDto>]>([
      ['a mute rule for all feeds', {}],
      ['a label rule', { action: { type: 'label', labelId: 7 } }],
      ['chosen feeds', chosen(2, 1)],
      ['a chosen feed that is no longer followed', chosen(1, 99)],
    ])('is not so for %s left as it was', (_case, over) => {
      expect(formFor(aRule(over)).hasChanged()).toBe(false);
    });

    it('is not so once a feed taken off is chosen again', () => {
      const form = formFor(aRule(chosen(1, 2)));
      form.feeds.toggle(1);
      expect(form.hasChanged()).toBe(true);

      form.feeds.toggle(1);
      expect(form.hasChanged()).toBe(false);
    });

    it.each<[string, (form: RuleForm) => void]>([
      ['the kind', (form) => form.kind.set('title')],
      ['the term', (form) => form.term.set('bitcoin')],
      ['the feeds', (form) => form.feeds.toggle(2)],
      ['the scope', (form) => form.scope.set('all')],
      ['the action', (form) => form.actionType.set('mute')],
      ['the label', (form) => form.labelId.set(8)],
    ])('is so once %s differs', (_part, change) => {
      labels.set([ENERGY, aLabelTally({ id: 8 })]);
      const form = formFor(aRule({ ...chosen(1), action: { type: 'label', labelId: 7 } }));
      change(form);

      expect(form.hasChanged()).toBe(true);
    });
  });
});
