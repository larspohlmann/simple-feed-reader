import { RuleDto } from './rules-api';

export interface RuleSearchNames {
  readonly feedTitles: readonly string[];
  readonly labelName: string | null;
}

export function matchesSearch(
  rule: Pick<RuleDto, 'term'>,
  text: string,
  names: RuleSearchNames,
): boolean {
  const needle = text.trim().toLocaleLowerCase();
  const haystacks = [rule.term, ...names.feedTitles, names.labelName ?? ''];

  return haystacks.some((haystack) => haystack.toLocaleLowerCase().includes(needle));
}
