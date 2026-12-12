import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  computed,
  effect,
  inject,
  signal,
  untracked,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { LiveAnnouncer } from '@angular/cdk/a11y';
import { Clipboard } from '@angular/cdk/clipboard';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Problem } from '../../../core/problem';
import { SummaryAvailabilityService } from '../../../core/summary-availability.service';
import { injectOffline } from '../../../offline/connectivity.service';
import { countWords } from '../../../shared/count-words';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../../shared/toast/toast.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { EntryBodyService } from '../content/entry-body.service';
import { ReaderContentService } from '../content/reader-content.service';
import { SummaryStreams, summaryStreamKey } from './summary-streams';
import { SavedSummary, SummaryTarget } from './summary.models';

const MINIMUM_WORDS = 200;

/** The problems `reader.summary.problem.<type>` words for the reader; any other reads as `reader.summary.failed`. */
export const WORDED_SUMMARY_PROBLEMS: ReadonlySet<string> = new Set([
  'summaries_unavailable',
  'summary_connection_rejected',
  'summary_in_progress',
  'summary_source_too_short',
  'summary_empty',
  'summary_link_not_found',
  'rate_limited',
  'ai_provider_busy',
  'ai_provider_rejected',
  'ai_provider_runaway',
  'ai_key_unreadable',
]);

type SummaryView =
  | { kind: 'hidden' }
  | { kind: 'idle' }
  | { kind: 'writing'; text: string }
  | { kind: 'done'; summary: SavedSummary; expanded: boolean }
  | { kind: 'failed'; messageKey: string; summary: SavedSummary | null; expanded: boolean };

/** The article's AI summary: a strip that writes one, the card it streams into, or the saved one. */
@Component({
  selector: 'app-article-summary',
  imports: [NgTemplateOutlet, TranslocoPipe, IconComponent, ErrorBannerComponent],
  templateUrl: './article-summary.component.html',
  styleUrl: './article-summary.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ArticleSummaryComponent {
  private readonly source = inject(ARTICLE_PAGE_SOURCE);
  private readonly streams = inject(SummaryStreams);
  private readonly bodies = inject(EntryBodyService);
  private readonly readerContent = inject(ReaderContentService);
  private readonly clipboard = inject(Clipboard);
  private readonly toast = inject(ToastService);
  private readonly announcer = inject(LiveAnnouncer);
  private readonly i18n = inject(TranslocoService);
  private readonly offline = injectOffline();
  private readonly availability = inject(SummaryAvailabilityService).summaries;
  protected readonly model = computed(() => this.availability().model);

  private readonly expanded = signal(false);
  private shownKey: string | null = null;

  private readonly streamKey = computed(() => {
    const target = this.source.summaryTarget();
    return target === null ? null : summaryStreamKey(target);
  });
  private readonly stream = computed(() => {
    const key = this.streamKey();
    return key === null ? null : this.streams.state(key);
  });

  protected readonly canGenerate = computed(
    () =>
      this.availability().available &&
      !this.offline() &&
      this.source.summaryTarget() !== null &&
      countWords(this.source.summaryText(), MINIMUM_WORDS) >= MINIMUM_WORDS,
  );

  protected readonly view = computed<SummaryView>(() => {
    const stream = this.stream();
    if (stream?.kind === 'writing') return stream;
    const summary = (stream?.kind === 'done' ? stream.summary : null) ?? this.source.savedSummary();
    const expanded = this.expanded();
    if (stream?.kind === 'failed') {
      return { kind: 'failed', messageKey: messageKeyFor(stream.problem), summary, expanded };
    }
    if (summary) return { kind: 'done', summary, expanded };

    return this.canGenerate() ? { kind: 'idle' } : { kind: 'hidden' };
  });

  constructor() {
    effect(() => {
      this.source.key();
      const key = this.streamKey();
      untracked(() => this.arrive(key));
    });
    inject(DestroyRef).onDestroy(() => this.leave());
    this.announceWhenWritten();
  }

  protected generate(): void {
    const target = this.source.summaryTarget();
    if (target === null) return;
    this.expanded.set(true);
    this.streams.generate(
      target,
      this.source.summaryText(),
      keeperFor(target, this.bodies, this.readerContent),
    );
  }

  protected toggle(): void {
    this.expanded.update((expanded) => !expanded);
  }

  protected copy(text: string): void {
    const key = this.clipboard.copy(text) ? 'reader.summary.copied' : 'reader.share.copyFailed';
    this.toast.show({ message: this.i18n.translate(key), durationMs: CONFIRMATION_DURATION_MS });
  }

  /** The writing card is busy rather than live, so the growing text is not read out again and again. */
  private announceWhenWritten(): void {
    let watchedKey: string | null = null;
    effect(() => {
      const key = this.streamKey();
      const stream = this.stream();
      if (stream?.kind === 'done' && key === watchedKey) {
        untracked(() => void this.announcer.announce(stream.summary.text, 'polite'));
      }
      watchedKey = stream?.kind === 'writing' ? key : null;
    });
  }

  /** A stream that ended while the reader was away has kept its summary already; one still writing shows. */
  private arrive(key: string | null): void {
    this.leave();
    if (key !== null) this.streams.release(key);
    this.shownKey = key;
    this.expanded.set(key !== null && this.streams.state(key)?.kind === 'writing');
  }

  private leave(): void {
    if (this.shownKey !== null) this.streams.release(this.shownKey);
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

/** Never the problem's own title: a stream error's is English the server or the client wrote. */
function messageKeyFor(problem: Problem | null): string {
  return problem !== null && WORDED_SUMMARY_PROBLEMS.has(problem.type)
    ? `reader.summary.problem.${problem.type}`
    : 'reader.summary.failed';
}
