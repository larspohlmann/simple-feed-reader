import { BEFORE_VISIT_BLOCK, EARLIER_POSTS_BLOCK, SINCE_VISIT_BLOCK } from './hidden-overlay';
import { ListSegment, SegmentMarks, segmentList, segmentsWithout } from './list-segments';
import { EntryDto } from '../../models';
import { leadOf } from '../../state/list-item';
import { aStory, aStoryArticle } from '../../../../testing/entry-testing';

const NEWEST = '2026-08-09T10:00:00+00:00';
const OLDER = '2026-08-07T09:05:00+00:00';

const entry = (id: number, over: Partial<EntryDto> = {}): EntryDto => ({ id, ...over }) as EntryDto;
const ids = (segments: ListSegment[]) =>
  segments.map((segment) => segment.items.map((item) => leadOf(item).id));
const dividers = (segments: ListSegment[]) => segments.map((segment) => segment.divider);

const marks = (over: Partial<SegmentMarks> = {}): SegmentMarks => ({
  showsRunHeader: () => false,
  newSinceVisitIds: new Set(),
  newestFirst: true,
  arrivedBatches: [],
  ...over,
});

describe('segmentList with posts put above the list (#3300)', () => {
  const items = [entry(6), entry(5), entry(4), entry(2), entry(1)];
  const batches = [new Set([6, 5]), new Set([4])];

  it('gives each batch a segment and parts the latest from the rest', () => {
    const segments = segmentList(items, marks({ arrivedBatches: batches }));

    expect(ids(segments)).toEqual([[6, 5], [4], [2, 1]]);
    expect(dividers(segments)).toEqual([null, EARLIER_POSTS_BLOCK, null]);
    expect(segments.map((segment) => segment.arrived)).toEqual([true, true, false]);
  });

  it('keeps the key of what stood there before, so its rows stay mounted', () => {
    const [loaded] = segmentList(items.slice(3), marks());
    const segments = segmentList(items, marks({ arrivedBatches: batches }));

    expect(segments[2].key).toBe(loaded.key);
    expect(new Set(segments.map((segment) => segment.key)).size).toBe(3);
  });

  it('draws no divider with nothing below the batch', () => {
    const segments = segmentList(items.slice(0, 2), marks({ arrivedBatches: [batches[0]] }));

    expect(dividers(segments)).toEqual([null]);
  });

  it('leaves a new post between older ones where it is, below the divider (#3330)', () => {
    const segments = segmentList(items, marks({ arrivedBatches: [new Set([6, 4])] }));

    expect(ids(segments)).toEqual([[6], [5, 4, 2, 1]]);
    expect(dividers(segments)).toEqual([null, EARLIER_POSTS_BLOCK]);
  });

  it('draws no divider when no new post leads the list (#3330)', () => {
    const segments = segmentList(items, marks({ arrivedBatches: [new Set([4])] }));

    expect(ids(segments)).toEqual([[6, 5, 4, 2, 1]]);
    expect(dividers(segments)).toEqual([null]);
  });
});

describe('segmentList', () => {
  it('gives each shown run its header', () => {
    const entries = [
      entry(1, { runId: 9, runGeneratedAt: NEWEST }),
      entry(2, { runId: 9, runGeneratedAt: NEWEST }),
      entry(3, { runId: 7, runGeneratedAt: OLDER }),
    ];

    const segments = segmentList(entries, marks({ showsRunHeader: (group) => group.runId !== 9 }));

    expect(ids(segments)).toEqual([[1, 2], [3]]);
    expect(dividers(segments)).toEqual([null, { kind: 'run-header', generatedAt: OLDER }]);
  });

  it('splits a followed story at its first row that is not new', () => {
    const segments = segmentList(
      [entry(1), entry(2), entry(3)],
      marks({ newSinceVisitIds: new Set([1, 2]) }),
    );

    expect(ids(segments)).toEqual([[1, 2], [3]]);
    expect(dividers(segments)).toEqual([SINCE_VISIT_BLOCK, BEFORE_VISIT_BLOCK]);
  });

  it('draws no visit divider oldest first or when the list does not open with a new row', () => {
    const entries = [entry(1), entry(2), entry(3)];

    expect(
      segmentList(entries, marks({ newSinceVisitIds: new Set([1]), newestFirst: false })),
    ).toHaveLength(1);
    expect(segmentList(entries, marks({ newSinceVisitIds: new Set([2, 3]) }))).toHaveLength(1);
    expect(segmentList(entries, marks({ newSinceVisitIds: new Set([1, 2, 3]) }))).toHaveLength(1);
  });

  it("segments story items by their lead's run (#2328)", () => {
    const storyLedBy = (id: number, runId: number, generatedAt: string) =>
      aStory({ id, articles: [aStoryArticle({ id, runId, runGeneratedAt: generatedAt })] });

    const segments = segmentList(
      [storyLedBy(1, 9, NEWEST), storyLedBy(2, 9, NEWEST), storyLedBy(3, 7, OLDER)],
      marks({ showsRunHeader: (group) => group.runId !== 9 }),
    );

    expect(ids(segments)).toEqual([[1, 2], [3]]);
    expect(dividers(segments)).toEqual([null, { kind: 'run-header', generatedAt: OLDER }]);
  });

  it('splits at the first story whose lead is not new (#2328)', () => {
    const storyLedBy = (id: number) => aStory({ id: 100 + id, articles: [aStoryArticle({ id })] });

    const segments = segmentList(
      [storyLedBy(1), storyLedBy(2), storyLedBy(3)],
      marks({ newSinceVisitIds: new Set([1, 2]) }),
    );

    expect(ids(segments)).toEqual([[1, 2], [3]]);
  });

  it('keeps one divider-less segment for a plain list', () => {
    const entries = [entry(1), entry(2)];

    expect(segmentList(entries, marks())).toEqual([
      { key: 'head:0', divider: null, items: entries, arrived: false },
    ]);
  });
});

const split = segmentList(
  [entry(1), entry(2), entry(3), entry(4)],
  marks({ newSinceVisitIds: new Set([1, 2]) }),
);

describe('segmentsWithout', () => {
  it('returns the input itself when nothing is hidden', () => {
    expect(segmentsWithout(split, new Set())).toBe(split);
  });

  it('keeps an untouched segment by identity', () => {
    const out = segmentsWithout(split, new Set([3]));

    expect(out[0]).toBe(split[0]);
  });

  it('keeps both visit dividers while new and earlier rows are still shown', () => {
    const out = segmentsWithout(split, new Set([1, 3]));

    expect(ids(out)).toEqual([[2], [4]]);
    expect(dividers(out)).toEqual([SINCE_VISIT_BLOCK, BEFORE_VISIT_BLOCK]);
  });

  it('drops both visit dividers once hiding leaves nothing new', () => {
    const out = segmentsWithout(split, new Set([1, 2, 3]));

    expect(ids(out)).toEqual([[4]]);
    expect(dividers(out)).toEqual([null]);
  });

  it('drops both visit dividers once hiding leaves nothing from before the visit', () => {
    const out = segmentsWithout(split, new Set([3, 4]));

    expect(ids(out)).toEqual([[1, 2]]);
    expect(dividers(out)).toEqual([null]);
  });
});

describe('segmentsWithout, with posts put above the list (#3300)', () => {
  const twoBatches = segmentList(
    [entry(6), entry(5), entry(4), entry(2), entry(1)],
    marks({ arrivedBatches: [new Set([6, 5]), new Set([4])] }),
  );

  it('keeps the divider under the latest batch when the batch right below it goes', () => {
    const out = segmentsWithout(twoBatches, new Set([4]));

    expect(ids(out)).toEqual([
      [6, 5],
      [2, 1],
    ]);
    expect(dividers(out)).toEqual([null, EARLIER_POSTS_BLOCK]);
  });

  it('drops the divider with the latest batch', () => {
    const out = segmentsWithout(twoBatches, new Set([6, 5]));

    expect(ids(out)).toEqual([[4], [2, 1]]);
    expect(dividers(out)).toEqual([null, null]);
  });

  it('drops the divider with everything below it', () => {
    const out = segmentsWithout(twoBatches, new Set([4, 2, 1]));

    expect(ids(out)).toEqual([[6, 5]]);
    expect(dividers(out)).toEqual([null]);
  });
});

describe('segment keys', () => {
  it('keys a segment by its divider, else by its place', () => {
    const [sinceVisit, beforeVisit] = segmentList(
      [entry(1), entry(2)],
      marks({ newSinceVisitIds: new Set([1]) }),
    );
    const [plain] = segmentList([entry(1)], marks());

    expect(sinceVisit.key).toBe('since-last-visit');
    expect(beforeVisit.key).toBe('before-last-visit');
    expect(plain.key).toBe('head:0');
  });

  it('keeps the key of a segment whose divider hiding takes', () => {
    const [beforeVisit] = segmentsWithout(split, new Set([1, 2]));

    expect(beforeVisit.divider).toBeNull();
    expect(beforeVisit.key).toBe('before-last-visit');
  });
});
