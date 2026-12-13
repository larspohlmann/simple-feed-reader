import { Injectable, computed, inject, signal } from '@angular/core';
import { SummaryAvailabilityService } from '../../../core/summary-availability.service';
import { injectOffline } from '../../../offline/connectivity.service';
import { countWords } from '../../../shared/count-words';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { EntryBodyService } from '../content/entry-body.service';
import { ReaderContentService } from '../content/reader-content.service';
import { SummaryStreams, summaryStreamKey } from './summary-streams';
import { SavedSummary, SummaryTarget } from './summary.models';

const MINIMUM_WORDS = 200;

/** What the page may do about its article's summary; the link and the card share one. */
@Injectable()
export class ArticleSummaryActions {
  private readonly source = inject(ARTICLE_PAGE_SOURCE);
  private readonly streams = inject(SummaryStreams);
  private readonly bodies = inject(EntryBodyService);
  private readonly readerContent = inject(ReaderContentService);
  private readonly offline = injectOffline();
  private readonly availability = inject(SummaryAvailabilityService).summaries;

  readonly canGenerate = computed(
    () =>
      this.availability().available &&
      !this.offline() &&
      this.source.summaryTarget() !== null &&
      countWords(this.source.summaryText(), MINIMUM_WORDS) >= MINIMUM_WORDS,
  );

  readonly linkShown = computed(() => {
    const target = this.source.summaryTarget();
    return (
      this.canGenerate() &&
      target !== null &&
      this.source.savedSummary() === null &&
      this.streams.state(summaryStreamKey(target)) === null
    );
  });

  private readonly started = signal<string | null>(null);
  readonly startedKey = this.started.asReadonly();
  private readonly focusWanted = signal<string | null>(null);
  readonly focusKey = this.focusWanted.asReadonly();

  watch(key: string): void {
    this.started.set(key);
  }

  forget(): void {
    this.started.set(null);
  }

  focusTaken(): void {
    this.focusWanted.set(null);
  }

  generate(): void {
    const target = this.source.summaryTarget();
    if (target === null) return;
    const key = summaryStreamKey(target);
    this.started.set(key);
    this.focusWanted.set(key);
    this.streams.generate(
      target,
      this.source.summaryText(),
      keeperFor(target, this.bodies, this.readerContent),
    );
  }
}

/** Where a finished summary is kept; it holds root services only, never the page that began it. */
function keeperFor(
  target: SummaryTarget,
  bodies: EntryBodyService,
  readerContent: ReaderContentService,
): (summary: SavedSummary) => void {
  if (target.kind === 'entry') {
    const entryId = target.entryId;
    return (summary) => bodies.keepSummary(entryId, summary);
  }
  const link = { url: target.url, token: target.token };
  return (summary) => void readerContent.keepSummary(link, summary);
}
