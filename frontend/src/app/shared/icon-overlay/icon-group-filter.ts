import { IconGroup } from '../icon-choices';

export function filterIconGroups(
  groups: readonly IconGroup[],
  query: string,
): readonly IconGroup[] {
  const words = query.toLowerCase().split(/\s+/).filter(Boolean);
  if (words.length === 0) return groups;
  return groups
    .map((group) => ({
      ...group,
      icons: group.icons.filter((name) => words.every((word) => name.includes(word))),
    }))
    .filter((group) => group.icons.length > 0);
}
