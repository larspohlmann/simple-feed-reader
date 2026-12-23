import { ChecklistOption } from '../../../shared/checklist/checklist';
import { FeedDirectoryNames } from '../feed-directory-names';
import { FeedDirectoryIndex } from '../feed-directory.models';

export interface ScopeOption extends ChecklistOption<string> {
  readonly sites: number;
}

/** A saved pick the index no longer lists stays a chip, under its code. */
export function unlistedOption(key: string): ScopeOption {
  return { key, name: key, sites: 0 };
}

export function countryOptions(
  index: FeedDirectoryIndex,
  names: FeedDirectoryNames,
): ScopeOption[] {
  const options = index.countries.map((country) => ({
    key: country.code,
    name: names.country(country.code),
    sites: country.sites,
  }));

  return byName(options, names.lang());
}

export function languageOptions(
  index: FeedDirectoryIndex,
  names: FeedDirectoryNames,
): ScopeOption[] {
  const options = Object.entries(index.languages).map(([code, sites]) => ({
    key: code,
    name: names.language(code),
    sites,
  }));

  return byName(options, names.lang());
}

function byName(options: ScopeOption[], lang: string): ScopeOption[] {
  return options.sort((left, right) => left.name.localeCompare(right.name, lang));
}
