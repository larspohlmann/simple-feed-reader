import { aLabelTally } from '../../../testing/label-testing';
import { aRule } from '../../../testing/rule-testing';
import { buildNameCollator } from './name-collator';
import { RuleKind } from './rule';
import {
  cardKeyOf,
  countMatches,
  groupByLabel,
  groupIntoCards,
  labelIdsOf,
  openPartsOf,
  presetOf,
} from './rule-cards';
import { RuleDto } from './rules-api';

const mute = (id: number, kind: RuleKind) => aRule({ id, kind });
const label = (id: number, labelId: number, kind: RuleKind = 'words') =>
  aRule({ id, kind, action: { type: 'label', labelId } });

describe('rule cards', () => {
  it('puts a mute rule in the card of its kind and every label rule in the label card', () => {
    expect(cardKeyOf(mute(1, 'title'))).toBe('title');
    expect(cardKeyOf(label(2, 9, 'title'))).toBe('label');
  });

  it('lists the cards in their fixed order, keeps the given order inside one, and leaves empty ones out', () => {
    const cards = groupIntoCards([
      label(5, 9),
      mute(4, 'category'),
      mute(3, 'words'),
      mute(2, 'category'),
    ]);

    expect(cards.map((card) => card.key)).toEqual(['words', 'category', 'label']);
    expect(cards[1].rules.map((rule) => rule.id)).toEqual([4, 2]);
  });

  it('needs the card of a rule open to show it, and the group of its label', () => {
    expect(openPartsOf(mute(1, 'title'))).toEqual(['title']);
    expect(openPartsOf(label(2, 9, 'title'))).toEqual(['label', 9]);
  });

  it('presets a new rule from its card', () => {
    expect(presetOf('account')).toEqual({ kind: 'account', actionType: 'mute' });
    expect(presetOf('label')).toEqual({ kind: 'words', actionType: 'label' });
  });

  it('adds up the counts, a rule still matching as nothing', () => {
    const rules = [
      aRule({ matchCount: 3 }),
      aRule({ matchCount: 40, matching: true }),
      aRule({ matchCount: 2 }),
    ];

    expect(countMatches(rules)).toBe(5);
  });

  it('names each label once, in the order of its rules', () => {
    expect(labelIdsOf([label(1, 7), label(2, 9), label(3, 7), mute(4, 'words')])).toEqual([7, 9]);
  });

  describe('grouped by label', () => {
    const labels = [
      aLabelTally({ id: 7, name: 'zoo' }),
      aLabelTally({ id: 8, name: 'Äpfel' }),
      aLabelTally({ id: 9, name: 'Birnen' }),
    ];
    const group = (rules: readonly RuleDto[]) =>
      groupByLabel(
        rules,
        (id) => labels.find((held) => held.id === id) ?? null,
        buildNameCollator('de'),
      ).map((found) => [found.label?.name ?? null, found.rules.map((rule) => rule.id)]);

    it('orders the labels by name and keeps the given order of their rules', () => {
      expect(group([label(1, 7), label(6, 9), label(2, 8), label(5, 7), label(3, 9)])).toEqual([
        ['Äpfel', [2]],
        ['Birnen', [6, 3]],
        ['zoo', [1, 5]],
      ]);
    });

    it('puts the rules whose label is not known last, under none', () => {
      expect(group([label(4, 99), label(2, 7), label(3, 98)])).toEqual([
        ['zoo', [2]],
        [null, [4, 3]],
      ]);
    });

    it('keeps mute rules in one group under none', () => {
      expect(group([mute(2, 'words'), mute(1, 'words')])).toEqual([[null, [2, 1]]]);
    });
  });
});
