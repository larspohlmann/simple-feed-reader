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
  /** New posts that lead the list: none of them may be folded away. */
  readonly arrived: boolean;
}

export interface SegmentMarks {
  readonly showsRunHeader: (group: RunGroup) => boolean;
  readonly newSinceVisitIds: ReadonlySet<number>;
  readonly newestFirst: boolean;
  readonly arrivedBatches: readonly ReadonlySet<number>[];
}

/** The rows of each batch of new posts that lead the list (#3300), then the segments of the rest. */
export function segmentList(items: ListItem[], marks: SegmentMarks): ListSegment[] {
  const arrived: ListSegment[] = [];
  let rest = items;
  for (const batch of marks.arrivedBatches) {
    const [batchItems, below] = cutAfterLeading(rest, batch);
    rest = below;
    if (batchItems.length === 0) continue;
    const key = `arrived:${leadOf(batchItems[0]).id}`;
    arrived.push({ key, divider: null, items: batchItems, arrived: true });
  }
  const loaded = segmentLoadedList(rest, marks);
  return arrived.length === 0 ? loaded : partLatestBatch([...arrived, ...loaded], arrived[0]);
}

/** `items` cut where the rows led by one of `ids` end. */
function cutAfterLeading(items: ListItem[], ids: ReadonlySet<number>): [ListItem[], ListItem[]] {
  const end = items.findIndex((item) => !ids.has(leadOf(item).id));
  return end === -1 ? [items, []] : [items.slice(0, end), items.slice(end)];
}

/** Only the lists For you and the stories have other dividers, and nothing is put above those. */
function partLatestBatch(segments: ListSegment[], latestBatch: ListSegment): ListSegment[] {
  const showsLatest = segments[0]?.key === latestBatch.key;
  return segments.map((segment, index) => ({
    ...segment,
    divider: showsLatest && index === 1 ? EARLIER_POSTS_BLOCK : null,
  }));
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

/** `segments` minus the hidden ids: an emptied segment goes, the visit's markers once either side of them is empty, and
 *  the earlier posts' divider with the latest batch. The input itself comes back when nothing is hidden. */
export function segmentsWithout(
  segments: ListSegment[],
  hidden: ReadonlySet<number>,
): ListSegment[] {
  if (hidden.size === 0) return segments;
  const kept = segments
    .map((segment) => segmentWithout(segment, hidden))
    .filter((segment) => segment.items.length > 0);
  if (segments[0]?.arrived) return partLatestBatch(kept, segments[0]);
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
  if (!marks.newestFirst) return [segment];
  const [joined, earlier] = cutAfterLeading(segment.items, marks.newSinceVisitIds);
  if (joined.length === 0 || earlier.length === 0) return [segment];
  return [
    { divider: segment.divider ?? SINCE_VISIT_BLOCK, items: joined },
    { divider: BEFORE_VISIT_BLOCK, items: earlier },
  ];
}

function segmentWithout(segment: ListSegment, hidden: ReadonlySet<number>): ListSegment {
  const items = segment.items.filter((item) => !hidden.has(leadOf(item).id));
  return items.length === segment.items.length ? segment : { ...segment, items };
}
