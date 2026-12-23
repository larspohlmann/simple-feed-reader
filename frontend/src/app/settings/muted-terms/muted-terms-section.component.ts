import { Dialog } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  OnInit,
  computed,
  effect,
  inject,
  linkedSignal,
  signal,
} from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Params, RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription, map, of, tap } from 'rxjs';
import { LanguageService } from '../../core/i18n/language.service';
import { parseProblem, problemText } from '../../core/problem';
import { MUTED_TERM_KINDS, MutedTermKind, kindFromParam, kindQueryParams } from './muted-term';
import { EntriesStore } from '../../reader/state/entries.store';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { TrendingCountStore } from '../../reader/trending/trending-count.store';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { FieldComponent } from '../../shared/field/field.component';
import { PendingDotsComponent } from '../../shared/pending-dots/pending-dots.component';
import { SegmentedChoiceComponent } from '../../shared/segmented-choice/segmented-choice.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import {
  MutedTermFeedsDialogComponent,
  MutedTermFeedsDialogData,
} from './feeds-dialog/muted-term-feeds-dialog.component';
import { MutedTermFeedLines } from './muted-term-feed-lines';
import { ALL_FEEDS, MutedTermFeeds, UNKNOWN_FEED_PROBLEM, hasNoFeedLeft } from './muted-term-feeds';
import { MutedTermDto, MutedTermsApi } from './muted-terms-api';
import {
  DEFAULT_ORDER,
  MutedTermsOrder,
  MutedTermsSortKey,
  nextOrder,
  sortTerms,
} from './muted-terms-order';

export const BACKFILL_POLL_MS = 5000;

@Component({
  selector: 'app-muted-terms-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FieldComponent,
    PendingDotsComponent,
    RouterLink,
    SegmentedChoiceComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    TranslocoPipe,
  ],
  templateUrl: './muted-terms-section.component.html',
  styleUrl: './muted-terms-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [MutedTermFeedLines],
})
export class MutedTermsSectionComponent implements OnInit {
  private readonly api = inject(MutedTermsApi);
  private readonly entries = inject(EntriesStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly trendingCount = inject(TrendingCountStore);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);
  protected readonly feedLines = inject(MutedTermFeedLines);
  private readonly dialog = inject(Dialog);

  protected readonly kindChoices = MUTED_TERM_KINDS;
  protected readonly hasNoFeedLeft = hasNoFeedLeft;
  protected readonly kindLinks = Object.fromEntries(
    MUTED_TERM_KINDS.map((kind) => [kind, kindQueryParams(kind)]),
  ) as Record<MutedTermKind, Params>;
  protected readonly kind = toSignal(
    inject(ActivatedRoute).queryParamMap.pipe(map((params) => kindFromParam(params.get('kind')))),
    { requireSync: true },
  );
  protected readonly text = signal('');
  protected readonly terms = signal<MutedTermDto[]>([]);
  protected readonly loaded = signal(false);
  protected readonly loadError = signal<string | null>(null);
  protected readonly addError = linkedSignal<MutedTermKind, string | null>({
    source: this.kind,
    computation: () => null,
  });
  protected readonly adding = signal(false);
  protected readonly formFeeds = linkedSignal<MutedTermKind, MutedTermFeeds>({
    source: this.kind,
    computation: () => ALL_FEEDS,
  });
  private pollTimer: ReturnType<typeof setTimeout> | null = null;
  private poll: Subscription | null = null;
  protected readonly removingIds = signal<ReadonlySet<number>>(new Set());
  protected readonly canAdd = computed(() => this.text().trim() !== '' && !this.adding());
  protected readonly sortKeys: readonly MutedTermsSortKey[] = ['name', 'hidden'];
  protected readonly order = signal<MutedTermsOrder>(DEFAULT_ORDER);
  protected readonly collator = computed(
    () => new Intl.Collator(this.language.lang(), { sensitivity: 'base', numeric: true }),
  );
  protected readonly visibleTerms = computed(() =>
    sortTerms(
      this.terms().filter((term) => term.kind === this.kind()),
      this.order(),
      this.collator(),
    ),
  );
  protected readonly kindCounts = computed(() => {
    const counts = Object.fromEntries(MUTED_TERM_KINDS.map((kind) => [kind, 0])) as Record<
      MutedTermKind,
      number
    >;
    for (const term of this.terms()) counts[term.kind]++;
    return counts;
  });

  constructor() {
    inject(DestroyRef).onDestroy(() => this.cancelPoll());
    effect(() => this.feedLines.loadMissingSubscriptions(this.terms()));
  }

  ngOnInit(): void {
    this.feedLines.loadSubscriptionsIfStale();
    this.api.list().subscribe({
      next: ({ terms }) => {
        this.applyTerms(terms);
        this.loaded.set(true);
        this.schedulePoll();
      },
      error: (error: HttpErrorResponse) => {
        this.loaded.set(true);
        this.loadError.set(this.errorText(error));
      },
    });
  }

  protected pickSort(by: MutedTermsSortKey): void {
    this.order.update((current) => nextOrder(current, by));
  }

  protected typeText(event: Event): void {
    this.text.set((event.target as HTMLInputElement).value);
  }

  protected add(): void {
    const term = this.text().trim();
    if (term === '' || this.adding()) return;
    this.adding.set(true);
    this.addError.set(null);
    this.api.add(this.kind(), term, this.formFeeds()).subscribe({
      next: ({ term: added }) => {
        this.adding.set(false);
        this.text.set('');
        this.terms.update((terms) => [...terms.filter(({ id }) => id !== added.id), added]);
        this.schedulePoll();
        this.reloadLists();
      },
      error: (error: HttpErrorResponse) => {
        this.adding.set(false);
        this.addError.set(this.errorText(error));
        if (parseProblem(error).type === UNKNOWN_FEED_PROBLEM) this.feedLines.reloadSubscriptions();
      },
    });
  }

  protected chooseFormFeeds(): void {
    this.openFeedsDialog({
      term: null,
      kind: this.kind(),
      feeds: this.formFeeds(),
      save: (feeds) => of(feeds).pipe(tap((chosen) => this.formFeeds.set(chosen))),
    });
  }

  protected changeFeeds(term: MutedTermDto): void {
    this.openFeedsDialog({
      term: term.term,
      kind: term.kind,
      feeds: term,
      save: (feeds) =>
        this.api
          .changeFeeds(term.id, feeds)
          .pipe(tap(({ term: changed }) => this.adoptChangedTerm(changed))),
    });
  }

  protected remove(term: MutedTermDto): void {
    if (this.removingIds().has(term.id)) return;
    this.removingIds.update((ids) => new Set(ids).add(term.id));
    this.api.remove(term.id).subscribe({
      next: () => {
        this.finishRemoving(term.id);
        this.terms.update((terms) => terms.filter((candidate) => candidate.id !== term.id));
        this.schedulePoll();
        this.reloadLists();
      },
      error: (error: HttpErrorResponse) => {
        this.finishRemoving(term.id);
        this.loadError.set(this.errorText(error));
      },
    });
  }

  private openFeedsDialog(data: MutedTermFeedsDialogData): void {
    this.dialog.open<void, MutedTermFeedsDialogData>(MutedTermFeedsDialogComponent, {
      panelClass: 'app-dialog',
      data,
    });
  }

  private adoptChangedTerm(changed: MutedTermDto): void {
    this.terms.update((terms) => terms.map((term) => (term.id === changed.id ? changed : term)));
    this.schedulePoll();
    this.reloadLists();
  }

  private applyTerms(terms: MutedTermDto[]): void {
    this.terms.set(terms);
    this.loadError.set(null);
  }

  /** Restarts the wait: a poll still in flight when an add or a remove lands may have read the list before it. */
  private schedulePoll(): void {
    this.cancelPoll();
    if (!this.terms().some((term) => term.backfilling)) return;
    this.pollTimer = setTimeout(() => this.pollTerms(), BACKFILL_POLL_MS);
  }

  private pollTerms(): void {
    this.pollTimer = null;
    this.poll = this.api.list().subscribe({
      next: ({ terms }) => {
        const finished = this.finishedBackfilling(terms);
        this.applyTerms(terms);
        if (finished) this.reloadLists();
        this.schedulePoll();
      },
      error: (error: HttpErrorResponse) => {
        this.loadError.set(this.errorText(error));
        this.schedulePoll();
      },
    });
  }

  private cancelPoll(): void {
    if (this.pollTimer !== null) clearTimeout(this.pollTimer);
    this.pollTimer = null;
    this.poll?.unsubscribe();
    this.poll = null;
  }

  private finishedBackfilling(fresh: readonly MutedTermDto[]): boolean {
    const backfillingIds = new Set(
      this.terms()
        .filter((term) => term.backfilling)
        .map((term) => term.id),
    );
    return fresh.some((term) => !term.backfilling && backfillingIds.has(term.id));
  }

  protected isRemoving(term: MutedTermDto): boolean {
    return this.removingIds().has(term.id);
  }

  private finishRemoving(id: number): void {
    this.removingIds.update((ids) => {
      const remaining = new Set(ids);
      remaining.delete(id);
      return remaining;
    });
  }

  private reloadLists(): void {
    this.entries.reload();
    this.readingCounts.reload();
    this.trendingCount.load();
  }

  private errorText(error: HttpErrorResponse): string {
    return problemText(parseProblem(error), this.i18n);
  }
}
