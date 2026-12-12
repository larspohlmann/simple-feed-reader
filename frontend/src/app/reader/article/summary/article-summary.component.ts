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
import { HttpErrorResponse } from '@angular/common/http';
import { Clipboard } from '@angular/cdk/clipboard';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription } from 'rxjs';
import { AiAvailabilityService } from '../../../core/ai-availability.service';
import { Problem, parseProblem } from '../../../core/problem';
import { injectOffline } from '../../../offline/connectivity.service';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../../shared/toast/toast.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { ArticleSummaryApi } from './article-summary-api';
import { countWords } from './body-text';
import { SavedSummary, SummaryStreamEvent } from './summary.models';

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

type Writing = { kind: 'writing'; text: string } | { kind: 'failed'; problem: Problem | null };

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
  private readonly api = inject(ArticleSummaryApi);
  private readonly clipboard = inject(Clipboard);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);
  private readonly offline = injectOffline();
  private readonly availability = inject(AiAvailabilityService).summaries;
  protected readonly model = computed(() => this.availability().model);

  private readonly writing = signal<Writing | null>(null);
  private readonly written = signal<SavedSummary | null>(null);
  private readonly expanded = signal(false);
  private stream: Subscription | null = null;

  protected readonly canGenerate = computed(
    () =>
      this.availability().available &&
      !this.offline() &&
      this.source.summaryTarget() !== null &&
      countWords(this.source.summaryText()) >= MINIMUM_WORDS,
  );

  protected readonly view = computed<SummaryView>(() => {
    const writing = this.writing();
    if (writing?.kind === 'writing') return writing;
    const summary = this.written() ?? this.source.savedSummary();
    const expanded = this.expanded();
    if (writing?.kind === 'failed') {
      return { kind: 'failed', messageKey: messageKeyFor(writing.problem), summary, expanded };
    }
    if (summary) return { kind: 'done', summary, expanded };

    return this.canGenerate() ? { kind: 'idle' } : { kind: 'hidden' };
  });

  constructor() {
    effect(() => {
      this.source.key();
      untracked(() => this.forget());
    });
    inject(DestroyRef).onDestroy(() => this.stream?.unsubscribe());
  }

  protected generate(): void {
    const target = this.source.summaryTarget();
    if (target === null) return;
    this.stream?.unsubscribe();
    this.writing.set({ kind: 'writing', text: '' });
    this.stream = this.api.generate(target, this.source.summaryText()).subscribe({
      next: (event) => this.take(event),
      error: (error: unknown) =>
        this.fail(error instanceof HttpErrorResponse ? parseProblem(error) : null),
      complete: () => this.failUnfinished(),
    });
  }

  protected toggle(): void {
    this.expanded.update((expanded) => !expanded);
  }

  protected copy(text: string): void {
    const key = this.clipboard.copy(text) ? 'reader.summary.copied' : 'reader.share.copyFailed';
    this.toast.show({ message: this.i18n.translate(key), durationMs: CONFIRMATION_DURATION_MS });
  }

  private take(event: SummaryStreamEvent): void {
    switch (event.type) {
      case 'delta':
        this.writing.set({ kind: 'writing', text: event.text });
        return;
      case 'done':
        this.finish(event.summary);
        return;
      case 'error':
        this.fail(event.problem);
    }
  }

  private finish(summary: SavedSummary): void {
    this.writing.set(null);
    this.written.set(summary);
    this.expanded.set(true);
    this.source.keepSummary(summary);
  }

  private fail(problem: Problem | null): void {
    this.stream?.unsubscribe();
    this.writing.set({ kind: 'failed', problem });
  }

  private failUnfinished(): void {
    if (this.writing()?.kind === 'writing') this.fail(null);
  }

  private forget(): void {
    this.stream?.unsubscribe();
    this.stream = null;
    this.writing.set(null);
    this.written.set(null);
    this.expanded.set(false);
  }
}

/** Never the problem's own title: a stream error's is English the server or the client wrote. */
function messageKeyFor(problem: Problem | null): string {
  return problem !== null && WORDED_SUMMARY_PROBLEMS.has(problem.type)
    ? `reader.summary.problem.${problem.type}`
    : 'reader.summary.failed';
}
