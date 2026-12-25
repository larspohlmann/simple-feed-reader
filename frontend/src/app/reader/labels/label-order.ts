import { LabelCollection, LabelPill, LabelTally } from './labels.models';

/** Labels with equal places stay as they came. */
export function sortByPosition(
  labels: readonly LabelTally[],
  collection: LabelCollection,
): LabelTally[] {
  return [...labels].sort(
    (left, right) => left.positions[collection] - right.positions[collection],
  );
}

export function byLabelOrder(
  order: ReadonlyMap<number, number>,
): (left: LabelPill, right: LabelPill) => number {
  const rank = (label: LabelPill) => order.get(label.id) ?? Number.MAX_SAFE_INTEGER;
  return (left, right) => rank(left) - rank(right) || left.id - right.id;
}

export interface LabelMove {
  previousIndex: number;
  currentIndex: number;
}

/** The full order after the visible list moved one label, the hidden labels keeping their places around it. */
export function placeLabel(
  fullOrder: readonly number[],
  visible: readonly number[],
  { previousIndex, currentIndex }: LabelMove,
): number[] {
  if (previousIndex === currentIndex) return [...fullOrder];
  const moved = visible[previousIndex];
  const rest = fullOrder.filter((id) => id !== moved);
  const displacedIndex = rest.indexOf(visible[currentIndex]);
  if (displacedIndex < 0) return [...fullOrder];
  const insertAt = currentIndex < previousIndex ? displacedIndex : displacedIndex + 1;
  return [...rest.slice(0, insertAt), moved, ...rest.slice(insertAt)];
}
