import { signal } from '@angular/core';
import { aLabelTally, heldLabels } from '../../../../testing/label-testing';
import { aRule, onlyFeeds } from '../../../../testing/rule-testing';
import { LabelTally } from '../../../reader/labels/labels.models';
import { SubscriptionDto } from '../../../reader/models';
import { makeSubscription } from '../../../reader/testing/subscription.factory';
import { buildNameCollator } from '../name-collator';
import { RulePreset } from '../rule';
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

describe('RuleForm', () => {
  const subscriptions = signal<readonly SubscriptionDto[]>([]);
  const labels = signal<readonly LabelTally[]>([]);

  const formFor = (rule: RuleDto | null, preset?: RulePreset): RuleForm =>
    new RuleForm(
      rule,
      { subscriptions, labels: heldLabels(labels), collator: signal(buildNameCollator('en')) },
      preset,
    );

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

  it('starts a new rule from its preset', () => {
    const form = formFor(null, { kind: 'account', actionType: 'mute' });

    expect(form.kind()).toBe('account');
    expect(form.actionType()).toBe('mute');
    expect(form.term()).toBe('');
  });

  it('ignores a preset when it edits a rule', () => {
    const form = formFor(aRule({ kind: 'title' }), { kind: 'account', actionType: 'label' });

    expect(form.kind()).toBe('title');
    expect(form.actionType()).toBe('mute');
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
    expect(form.draft()).toMatchObject(onlyFeeds(2));
  });

  it('leaves the chosen feeds out of a rule for all feeds, and keeps them for a way back', () => {
    const form = formFor(aRule(onlyFeeds(1, 2)));
    form.scope.set('all');
    expect(form.draft()).toMatchObject({ allFeeds: true, subscriptionIds: [] });

    form.scope.set('only');
    expect(form.draft()).toMatchObject(onlyFeeds(1, 2));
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
    const form = formFor(aRule(onlyFeeds()));

    expect(form.scope()).toBe('only');
    expect(form.draft()).toBeNull();
  });

  describe('the digest switch', () => {
    it('is off on a new label rule, until it is set', () => {
      const form = formFor(null);
      form.term.set('crypto');
      form.actionType.set('label');
      form.labelId.set(7);
      expect(form.draft()?.includeInDigest).toBe(false);

      form.includeInDigest.set(true);
      expect(form.draft()?.includeInDigest).toBe(true);
    });

    it('is no part of a mute rule', () => {
      const form = formFor(aRule({ includeInDigest: true }));

      expect(form.draft()).not.toHaveProperty('includeInDigest');
    });

    it('keeps its value on the way through Mute and back', () => {
      const form = formFor(aRule({ action: { type: 'label', labelId: 7 }, includeInDigest: true }));
      form.actionType.set('mute');
      form.actionType.set('label');

      expect(form.draft()?.includeInDigest).toBe(true);
    });
  });

  describe('another kind', () => {
    it('keeps the term, the feeds and the action', () => {
      const form = formFor(aRule({ ...onlyFeeds(1), action: { type: 'label', labelId: 7 } }));
      form.kind.set('title');

      expect(form.draft()).toEqual({
        kind: 'title',
        term: 'crypto',
        ...onlyFeeds(1),
        action: { type: 'label', labelId: 7 },
        includeInDigest: false,
      });
    });

    it('offers and keeps social feeds only for Account, and has the others back for Words', () => {
      const form = formFor(aRule(onlyFeeds(1, 3)));
      form.kind.set('account');

      expect(form.offeredFeeds().map((feed) => feed.name)).toEqual(['Home']);
      expect(form.feeds.chips().map((feed) => feed.name)).toEqual(['Home']);
      expect(form.draft()).toMatchObject(onlyFeeds(3));

      form.kind.set('words');
      expect(form.draft()).toMatchObject(onlyFeeds(1, 3));
    });

    it('has no draft for Account when none of the chosen feeds is social', () => {
      const form = formFor(aRule(onlyFeeds(1)));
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
      ['an included label rule', { action: { type: 'label', labelId: 7 }, includeInDigest: true }],
      ['an included mute rule', { includeInDigest: true }],
      ['chosen feeds', onlyFeeds(2, 1)],
      ['a chosen feed that is no longer followed', onlyFeeds(1, 99)],
    ])('is not so for %s left as it was', (_case, over) => {
      expect(formFor(aRule(over)).hasChanged()).toBe(false);
    });

    it('is not so once a feed taken off is chosen again', () => {
      const form = formFor(aRule(onlyFeeds(1, 2)));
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
      ['the digest switch', (form) => form.includeInDigest.set(true)],
    ])('is so once %s differs', (_part, change) => {
      labels.set([ENERGY, aLabelTally({ id: 8 })]);
      const form = formFor(aRule({ ...onlyFeeds(1), action: { type: 'label', labelId: 7 } }));
      change(form);

      expect(form.hasChanged()).toBe(true);
    });
  });
});
