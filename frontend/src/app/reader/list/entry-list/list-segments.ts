import { groupByRun, RunGroup } from '../for-you-runs';
import { ListItem, leadOf } from '../../state/list-item';
import {
  BEFORE_VISIT_BLOCK,
  DividerBlock,
  EARLIER_POSTS_BLOCK,
  isVisitBlock,
  listBlockKey,
  marksVisit,
  RunHeaderBlock,
  SINCE_VISIT_BLOCK,
} from './hidden-overlay';

/** A stretch of the list both layouts render under one divider, or under none. */
export interface ListSegment {
  /** Fixed when segmented, so a segment whose divider hiding takes keeps its rows mounted. */
  readonly key: string;
  readonly divider: DividerBlock | null;
  readonly items: ListItem[];
  /** Put above the loaded list since: none of it may be folded away. */
  readonly arrived: boolean;
}

export interface SegmentMarks {
  readonly showsRunHeader: (group: RunGroup) => boolean;
  readonly newSinceVisitIds: ReadonlySet<number>;
  readonly newestFirst: boolean;
  readonly arrivedBatches: readonly ReadonlySet<number>[];
}

/** Each batch put above the loaded list (#3300), then the loaded list's own segments; a divider parts the latest batch
 *  from the rest. */
export function segmentList(items: ListItem[], marks: SegmentMarks): ListSegment[] {
  const arrived = batchSegments(items, marks.arrivedBatches);
  const arrivedCount = arrived.reduce((count, segment) => count + segment.items.length, 0);
  const loaded = segmentLoadedList(items.slice(arrivedCount), marks);
  if (arrived.length === 0) return loaded;
  const [latest, next, ...rest] = [...arrived, ...loaded];
  if (next === undefined) return [latest];
  return [latest, { ...next, divider: next.divider ?? EARLIER_POSTS_BLOCK }, ...rest];
}

function batchSegments(items: ListItem[], batches: readonly ReadonlySet<number>[]): ListSegment[] {
  let start = 0;
  return batches.flatMap((batch) => {
    const length = items.slice(start).findIndex((item) => !batch.has(leadOf(item).id));
    const batchItems = items.slice(start, length === -1 ? undefined : start + length);
    if (batchItems.length === 0) return [];
    start += batchItems.length;
    const key = `arrived:${leadOf(batchItems[0]).id}`;
    return [{ key, divider: null, items: batchItems, arrived: true }];
  });
}

/** One segment per recommendation run (#348), the first split where the rows that joined since the
 *  last visit end (#2128). A plain list is one divider-less segment. */
function segmentLoadedList(items: ListItem[], marks: SegmentMarks): ListSegment[] {
  const [first, ...rest] = groupByRun(items).map((group) => runSegment(group, marks));
  if (first === undefined) return [];
  return [...splitAtVisitEnd(first, marks), ...rest].map((segment, index) => ({
    ...segment,
    key: segment.divider === null ? `head:${index}` : listBlockKey(segment.divider),
    arrived: false,
  }));
}

/** `segments` minus the hidden ids: an emptied segment goes, and the visit's markers once either side
 *  of them is empty. The input itself comes back when nothing is hidden. */
export function segmentsWithout(
  segments: ListSegment[],
  hidden: ReadonlySet<number>,
): ListSegment[] {
  if (hidden.size === 0) return segments;
  const kept = segments
    .map((segment) => segmentWithout(segment, hidden))
    .filter((segment) => segment.items.length > 0)
    .map((segment, index) =>
      index === 0 && segment.divider?.kind === 'earlier-posts'
        ? { ...segment, divider: null }
        : segment,
    );
  if (marksVisit(kept.map((segment) => segment.divider))) return kept;
  return kept.map((segment) =>
    isVisitBlock(segment.divider) ? { ...segment, divider: null } : segment,
  );
}

type UnkeyedSegment = Omit<ListSegment, 'key' | 'arrived'>;

function runSegment(group: RunGroup, marks: SegmentMarks): UnkeyedSegment {
  const divider: RunHeaderBlock | null = marks.showsRunHeader(group)
    ? { kind: 'run-header', generatedAt: group.generatedAt! }
    : null;
  return { divider, items: group.items };
}

/** Oldest first, the new rows trail the list, so it marks nothing. */
function splitAtVisitEnd(segment: UnkeyedSegment, marks: SegmentMarks): UnkeyedSegment[] {
  const newIds = marks.newSinceVisitIds;
  const { items } = segment;
  if (!marks.newestFirst || !newIds.has(leadOf(items[0]).id)) return [segment];
  const end = items.findIndex((item) => !newIds.has(leadOf(item).id));
  if (end === -1) return [segment];
  return [
    { divider: segment.divider ?? SINCE_VISIT_BLOCK, items: items.slice(0, end) },
    { divider: BEFORE_VISIT_BLOCK, items: items.slice(end) },
  ];
}

function segmentWithout(segment: ListSegment, hidden: ReadonlySet<number>): ListSegment {
  const items = segment.items.filter((item) => !hidden.has(leadOf(item).id));
  return items.length === segment.items.length ? segment : { ...segment, items };
}
