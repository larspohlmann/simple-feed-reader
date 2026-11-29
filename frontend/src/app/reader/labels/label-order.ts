import { moveItemInArray } from '@angular/cdk/drag-drop';
import { LabelPill } from './labels.models';

export function byLabelOrder(
  order: ReadonlyMap<number, number>,
): (left: LabelPill, right: LabelPill) => number {
  const rank = (label: LabelPill) => order.get(label.id) ?? Number.MAX_SAFE_INTEGER;
  return (left, right) => rank(left) - rank(right) || left.id - right.id;
}

/** The full order after the visible list moved one label, the hidden labels keeping their places around it. */
// eslint-disable-next-line @typescript-eslint/max-params -- the cdk drop event's own four values
export function placeLabel(
  fullOrder: readonly number[],
  visible: readonly number[],
  previousIndex: number,
  currentIndex: number,
): number[] {
  if (previousIndex === currentIndex) return [...fullOrder];
  const moved = visible[previousIndex];
  const reordered = [...visible];
  moveItemInArray(reordered, previousIndex, currentIndex);
  const rest = fullOrder.filter((id) => id !== moved);
  const movingUp = currentIndex < previousIndex;
  const neighbour = movingUp ? reordered[currentIndex + 1] : reordered[currentIndex - 1];
  const neighbourIndex = rest.indexOf(neighbour);
  if (neighbourIndex < 0) return [...fullOrder];
  const insertAt = movingUp ? neighbourIndex : neighbourIndex + 1;
  return [...rest.slice(0, insertAt), moved, ...rest.slice(insertAt)];
}
