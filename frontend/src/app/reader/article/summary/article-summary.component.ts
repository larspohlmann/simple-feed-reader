import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  ElementRef,
  computed,
  effect,
  inject,
  signal,
  untracked,
  viewChild,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { LiveAnnouncer } from '@angular/cdk/a11y';
import { Clipboard } from '@angular/cdk/clipboard';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Problem } from '../../../core/problem';
import { SummaryAvailabilityService } from '../../../core/summary-availability.service';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../../shared/toast/toast.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { ArticleSummaryActions } from './article-summary-actions';
import { SummaryStreams, summaryStreamKey } from './summary-streams';
import { SavedSummary } from './summary.models';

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
  | { kind: 'writing'; text: string }
  | { kind: 'done'; summary: SavedSummary; expanded: boolean }
  | { kind: 'failed'; messageKey: string; summary: SavedSummary | null; expanded: boolean };

/** The article's AI summary: the card it streams into, or the saved one. */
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
  protected readonly actions = inject(ArticleSummaryActions);
  private readonly clipboard = inject(Clipboard);
  private readonly toast = inject(ToastService);
  private readonly announcer = inject(LiveAnnouncer);
  private readonly i18n = inject(TranslocoService);
  private readonly availability = inject(SummaryAvailabilityService).summaries;
  protected readonly model = computed(() => this.availability().model);

  private readonly writingCard = viewChild<ElementRef<HTMLElement>>('writingCard');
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

  private readonly isExpanded = computed(() => {
    const key = this.streamKey();
    return this.expanded() || (key !== null && this.actions.startedKey() === key);
  });

  protected readonly canGenerate = this.actions.canGenerate;

  protected readonly view = computed<SummaryView>(() => {
    const stream = this.stream();
    if (stream?.kind === 'writing') return stream;
    const summary = (stream?.kind === 'done' ? stream.summary : null) ?? this.source.savedSummary();
    const expanded = this.isExpanded();
    if (stream?.kind === 'failed') {
      return { kind: 'failed', messageKey: messageKeyFor(stream.problem), summary, expanded };
    }
    if (summary) return { kind: 'done', summary, expanded };

    return { kind: 'hidden' };
  });

  constructor() {
    effect(() => {
      this.source.key();
      const key = this.streamKey();
      untracked(() => this.arrive(key));
    });
    inject(DestroyRef).onDestroy(() => this.leave());
    this.announceWhenWritten();
    this.focusWhereWritingStarts();
  }

  protected toggle(): void {
    this.expanded.set(!this.isExpanded());
    this.actions.forget();
  }

  protected copy(text: string): void {
    const key = this.clipboard.copy(text) ? 'reader.summary.copied' : 'reader.share.copyFailed';
    this.toast.show({ message: this.i18n.translate(key), durationMs: CONFIRMATION_DURATION_MS });
  }

  /** The writing card is busy rather than live, so the growing text is not read out again and again. */
  private announceWhenWritten(): void {
    effect(() => {
      const key = this.streamKey();
      const stream = this.stream();
      if (key === null || stream?.kind !== 'done' || this.actions.startedKey() !== key) return;
      untracked(() => {
        this.expanded.set(true);
        this.actions.forget();
        void this.announcer.announce(stream.summary.text, 'polite');
      });
    });
  }

  /** The control that started the summary vanishes with the tap, so the focus moves to the card it writes in. */
  private focusWhereWritingStarts(): void {
    effect(() => {
      const card = this.writingCard();
      const key = this.streamKey();
      if (card === undefined || key === null || this.actions.focusKey() !== key) return;
      untracked(() => {
        card.nativeElement.focus();
        this.actions.focusTaken();
      });
    });
  }

  /** A stream that ended while the reader was away has kept its summary already; one still writing shows. */
  private arrive(key: string | null): void {
    this.leave();
    if (key !== null) this.streams.release(key);
    this.shownKey = key;
    const writing = key !== null && this.streams.state(key)?.kind === 'writing';
    this.expanded.set(writing);
    if (writing) this.actions.watch(key);
    else this.actions.forget();
  }

  private leave(): void {
    if (this.shownKey !== null) this.streams.release(this.shownKey);
  }
}

/** Never the problem's own title: a stream error's is English the server or the client wrote. */
function messageKeyFor(problem: Problem | null): string {
  return problem !== null && WORDED_SUMMARY_PROBLEMS.has(problem.type)
    ? `reader.summary.problem.${problem.type}`
    : 'reader.summary.failed';
}
