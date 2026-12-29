import { aRule } from '../../../testing/rule-testing';
import { RuleKind } from './rule';
import { cardKeyOf, countMatches, groupIntoCards, labelIdsOf, presetOf } from './rule-cards';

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
});
