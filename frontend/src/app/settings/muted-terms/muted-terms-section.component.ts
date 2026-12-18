import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  OnInit,
  computed,
  inject,
  linkedSignal,
  signal,
} from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Params, RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription, map } from 'rxjs';
import { LanguageService } from '../../core/i18n/language.service';
import { parseProblem, problemText } from '../../core/problem';
import { MUTED_TERM_KINDS, MutedTermKind, kindFromParam, kindQueryParams } from './muted-term';
import { EntriesStore } from '../../reader/state/entries.store';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { TrendingUnopenedStore } from '../../reader/trending/trending-unopened.store';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { FieldComponent } from '../../shared/field/field.component';
import { PendingDotsComponent } from '../../shared/pending-dots/pending-dots.component';
import { SegmentedChoiceComponent } from '../../shared/segmented-choice/segmented-choice.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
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
})
export class MutedTermsSectionComponent implements OnInit {
  private readonly api = inject(MutedTermsApi);
  private readonly entries = inject(EntriesStore);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly trendingUnopened = inject(TrendingUnopenedStore);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);

  protected readonly kindChoices = MUTED_TERM_KINDS;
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
  private pollTimer: ReturnType<typeof setTimeout> | null = null;
  private poll: Subscription | null = null;
  protected readonly removingIds = signal<ReadonlySet<number>>(new Set());
  protected readonly canAdd = computed(() => this.text().trim() !== '' && !this.adding());
  protected readonly sortKeys: readonly MutedTermsSortKey[] = ['name', 'hidden'];
  protected readonly order = signal<MutedTermsOrder>(DEFAULT_ORDER);
  private readonly collator = computed(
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
  }

  ngOnInit(): void {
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
    this.api.add(this.kind(), term).subscribe({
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
      },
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
    this.subscriptions.reloadCountsQuietly();
    this.trendingUnopened.load();
  }

  private errorText(error: HttpErrorResponse): string {
    return problemText(parseProblem(error), this.i18n);
  }
}
