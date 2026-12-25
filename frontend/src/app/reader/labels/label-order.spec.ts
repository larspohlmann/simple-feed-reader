import { aLabelTally } from '../../../testing/label-testing';
import { byLabelOrder, placeLabel, sortByPosition } from './label-order';

describe('placeLabel (#2640)', () => {
  const [first, second, hidden, third] = [1, 2, 3, 4];
  const full = [first, second, hidden, third];
  const visible = [first, second, third];

  it.each([
    [2, 0, [third, first, second, hidden]],
    [2, 1, [first, third, second, hidden]],
    [0, 2, [second, hidden, third, first]],
    [0, 1, [second, first, hidden, third]],
    [1, 1, [first, second, hidden, third]],
  ])(
    'moving visible %i to %i gives %j, the hidden label keeping its place',
    (from, to, expected) => {
      expect(placeLabel(full, visible, { previousIndex: from, currentIndex: to })).toEqual(
        expected,
      );
    },
  );

  it('leaves the order alone when the neighbour is not in the full order', () => {
    expect(
      placeLabel([first, second], [first, 99, second], { previousIndex: 2, currentIndex: 1 }),
    ).toEqual([first, second]);
  });

  it('drops no id and doubles none when the moved label has a known neighbour', () => {
    expect(
      placeLabel([first, second], [first, 99, second], { previousIndex: 2, currentIndex: 0 }),
    ).toEqual([second, first]);
  });
});

describe('byLabelOrder (#2640)', () => {
  const pill = (id: number) => ({ id, name: `L${id}`, color: null, icon: null });

  it('sorts by the order map, unknown ids last and by id among themselves', () => {
    const order = new Map([
      [5, 0],
      [2, 1],
    ]);

    const sorted = [pill(9), pill(2), pill(7), pill(5)].sort(byLabelOrder(order));

    expect(sorted.map((label) => label.id)).toEqual([5, 2, 7, 9]);
  });
});

describe('sortByPosition (#3230)', () => {
  const tally = (id: number, favorites: number, kept: number) =>
    aLabelTally({ id, positions: { labeled: 0, favorites, kept } });
  const labels = [tally(1, 2, 0), tally(2, 0, 2), tally(3, 1, 1)];
  const ids = (sorted: { id: number }[]) => sorted.map((label) => label.id);

  it('sorts by the named collection and leaves its input as it was', () => {
    expect(ids(sortByPosition(labels, 'favorites'))).toEqual([2, 3, 1]);
    expect(ids(sortByPosition(labels, 'kept'))).toEqual([1, 3, 2]);
    expect(ids(labels)).toEqual([1, 2, 3]);
  });

  it('keeps the given order among equal positions', () => {
    expect(ids(sortByPosition([tally(9, 0, 0), tally(4, 0, 0)], 'labeled'))).toEqual([9, 4]);
  });
});
