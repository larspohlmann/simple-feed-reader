import { MutedTermDto } from './muted-terms-api';

export type MutedTermsSortKey = 'name' | 'hidden';

export interface MutedTermsOrder {
  readonly by: MutedTermsSortKey;
  readonly descending: boolean;
}

export const DEFAULT_ORDER: MutedTermsOrder = { by: 'name', descending: false };

export function nextOrder(current: MutedTermsOrder, by: MutedTermsSortKey): MutedTermsOrder {
  if (current.by === by) return { by, descending: !current.descending };
  return by === 'name' ? DEFAULT_ORDER : { by, descending: true };
}

export function sortTerms(
  terms: readonly MutedTermDto[],
  order: MutedTermsOrder,
  collator: Intl.Collator,
): MutedTermDto[] {
  const direction = order.descending ? -1 : 1;
  const byName = (left: MutedTermDto, right: MutedTermDto): number =>
    collator.compare(left.term, right.term);
  const hidden = (entry: MutedTermDto): number => (entry.backfilling ? 0 : entry.mutedCount);

  return [...terms].sort((left, right) =>
    order.by === 'name'
      ? direction * byName(left, right)
      : direction * (hidden(left) - hidden(right)) || byName(left, right),
  );
}
