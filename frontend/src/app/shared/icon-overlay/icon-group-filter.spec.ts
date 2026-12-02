import { IconGroup } from '../icon-choices';
import { filterIconGroups } from './icon-group-filter';

describe('filterIconGroups', () => {
  const groups: readonly IconGroup[] = [
    { key: 'sport', icons: ['sports_soccer', 'trophy'] },
    { key: 'food', icons: ['coffee', 'cake'] },
  ] as unknown as readonly IconGroup[];

  it('returns every group unchanged for an empty or blank query', () => {
    expect(filterIconGroups(groups, '')).toEqual(groups);
    expect(filterIconGroups(groups, '   ')).toEqual(groups);
  });

  it('matches case-insensitively and ignores outer spaces', () => {
    expect(filterIconGroups(groups, ' Sport ')).toEqual([
      { key: 'sport', icons: ['sports_soccer'] },
    ]);
  });

  it('needs every word of the query in the name', () => {
    expect(filterIconGroups(groups, 'sports cake')).toEqual([]);
    expect(filterIconGroups(groups, 'spo soc')).toEqual([
      { key: 'sport', icons: ['sports_soccer'] },
    ]);
  });

  it('drops groups left without icons', () => {
    expect(filterIconGroups(groups, 'coffee')).toEqual([{ key: 'food', icons: ['coffee'] }]);
  });
});
