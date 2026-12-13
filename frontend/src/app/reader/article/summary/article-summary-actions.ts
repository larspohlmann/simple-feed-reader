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

  readonly streamKey = computed(() => {
    const target = this.source.summaryTarget();
    return target === null ? null : summaryStreamKey(target);
  });

  private readonly longEnough = computed(
    () => countWords(this.source.summaryText(), MINIMUM_WORDS) >= MINIMUM_WORDS,
  );

  readonly canGenerate = computed(
    () =>
      this.availability().available &&
      !this.offline() &&
      this.source.summaryTarget() !== null &&
      this.longEnough(),
  );

  readonly linkShown = computed(() => {
    const key = this.streamKey();
    if (key === null || !this.canGenerate()) return false;
    return this.source.savedSummary() === null && this.streams.state(key) === null;
  });

  private readonly opened = signal<string | null>(null);
  readonly openKey = this.opened.asReadonly();
  private focusKey: string | null = null;
  private announcementKey: string | null = null;

  open(key: string): void {
    this.opened.set(key);
  }

  close(): void {
    this.opened.set(null);
  }

  takeFocusFor(key: string): boolean {
    const wanted = this.focusKey === key;
    if (wanted) this.focusKey = null;
    return wanted;
  }

  takeAnnouncementFor(key: string): boolean {
    const wanted = this.announcementKey === key;
    if (wanted) this.announcementKey = null;
    return wanted;
  }

  generate(): void {
    const target = this.source.summaryTarget();
    const key = this.streamKey();
    if (target === null || key === null) return;
    this.opened.set(key);
    this.focusKey = key;
    this.announcementKey = key;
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
