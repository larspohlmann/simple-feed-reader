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
import { HttpErrorResponse } from '@angular/common/http';
import { Clipboard } from '@angular/cdk/clipboard';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription } from 'rxjs';
import { AiAvailabilityService } from '../../../core/ai-availability.service';
import { translationOf } from '../../../core/i18n/translation-of';
import { Problem, parseProblem } from '../../../core/problem';
import { injectOffline } from '../../../offline/connectivity.service';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../../shared/toast/toast.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { ArticleSummaryApi } from './article-summary-api';
import { countWords, plainTextOf } from './body-text';
import { SavedSummary, SummaryStreamEvent } from './summary.models';

const MINIMUM_WORDS = 200;

type WrittenSummary =
  | { kind: 'writing'; text: string }
  | { kind: 'done'; summary: SavedSummary }
  | { kind: 'failed'; problem: Problem | null };

type SummaryView =
  | { kind: 'hidden' }
  | { kind: 'idle' }
  | { kind: 'writing'; text: string }
  | { kind: 'done'; summary: SavedSummary; expanded: boolean }
  | { kind: 'failed'; messageKey: string };

/** The article's AI summary: a strip that writes one, the card it streams into, or the saved one. */
@Component({
  selector: 'app-article-summary',
  imports: [TranslocoPipe, IconComponent, ErrorBannerComponent],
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
  protected readonly offline = injectOffline();
  private readonly availability = inject(AiAvailabilityService).summaries;
  protected readonly model = computed(() => this.availability().model);

  private readonly written = signal<WrittenSummary | null>(null);
  private readonly expanded = signal(false);
  private stream: Subscription | null = null;

  private readonly shownText = computed(() => plainTextOf(this.source.body()?.html ?? ''));
  protected readonly canGenerate = computed(
    () =>
      this.availability().available &&
      !this.offline() &&
      this.source.summaryTarget() !== null &&
      countWords(this.shownText()) >= MINIMUM_WORDS,
  );

  protected readonly view = computed<SummaryView>(() => {
    const written = this.written();
    if (written?.kind === 'writing') return written;
    if (written?.kind === 'failed') {
      return { kind: 'failed', messageKey: this.messageKeyFor(written.problem) };
    }
    const summary = written?.summary ?? this.source.savedSummary();
    if (summary) return { kind: 'done', summary, expanded: this.expanded() };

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
    this.written.set({ kind: 'writing', text: '' });
    this.stream = this.api.generate(target, this.shownText()).subscribe({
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
        this.written.set({ kind: 'writing', text: event.text });
        return;
      case 'done':
        this.written.set({ kind: 'done', summary: event.summary });
        this.expanded.set(true);
        return;
      case 'error':
        this.fail(event.problem);
    }
  }

  private fail(problem: Problem | null): void {
    this.stream?.unsubscribe();
    this.written.set({ kind: 'failed', problem });
  }

  private failUnfinished(): void {
    if (this.written()?.kind === 'writing') this.fail(null);
  }

  private forget(): void {
    this.stream?.unsubscribe();
    this.stream = null;
    this.written.set(null);
    this.expanded.set(false);
  }

  /** Never the problem's own title: a stream error's is English the server or the client wrote. */
  private messageKeyFor(problem: Problem | null): string {
    const key = `problem.${problem?.type}`;
    return problem !== null && translationOf(this.i18n, key) !== null
      ? key
      : 'reader.summary.failed';
  }
}
