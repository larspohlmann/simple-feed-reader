import { HttpErrorResponse } from '@angular/common/http';
import {
  ChangeDetectionStrategy,
  Component,
  OnInit,
  computed,
  effect,
  inject,
  signal,
} from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription } from 'rxjs';
import { parseProblem, problemText } from '../../core/problem';
import { MutedTermKind } from '../../reader/models';
import { EntriesStore } from '../../reader/state/entries.store';
import { SubscriptionsStore } from '../../reader/state/subscriptions.store';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { FieldComponent } from '../../shared/field/field.component';
import { SegmentedChoiceComponent } from '../../shared/segmented-choice/segmented-choice.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { MutedTermDto, MutedTermsApi } from './muted-terms-api';

export const BACKFILL_POLL_MS = 5000;

type KindChoice = 'Words' | 'Account';

const KIND_CHOICES: readonly KindChoice[] = ['Words', 'Account'];
const KIND_OF_CHOICE: Record<KindChoice, MutedTermKind> = { Words: 'words', Account: 'account' };
const ERROR_KEYS: Record<string, string> = {
  muted_term_taken: 'settings.mutedTerms.errorTaken',
  muted_term_limit_reached: 'settings.mutedTerms.errorLimit',
  muted_term_not_a_handle: 'settings.mutedTerms.errorHandle',
};

@Component({
  selector: 'app-muted-terms-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FieldComponent,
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
  private readonly i18n = inject(TranslocoService);

  protected readonly kindChoices = KIND_CHOICES;
  protected readonly kind = signal<KindChoice>('Words');
  protected readonly text = signal('');
  protected readonly terms = signal<MutedTermDto[]>([]);
  protected readonly loaded = signal(false);
  protected readonly loadError = signal<string | null>(null);
  protected readonly addError = signal<string | null>(null);
  protected readonly adding = signal(false);
  private readonly failedPolls = signal(0);
  private poll: Subscription | null = null;
  protected readonly removingIds = signal<ReadonlySet<number>>(new Set());
  protected readonly canAdd = computed(() => this.text().trim() !== '' && !this.adding());

  constructor() {
    effect((onCleanup) => {
      this.failedPolls();
      if (!this.terms().some((term) => term.backfilling)) return;
      const timer = setTimeout(() => this.pollTerms(), BACKFILL_POLL_MS);
      onCleanup(() => clearTimeout(timer));
    });
  }

  ngOnInit(): void {
    this.reloadTerms();
  }

  protected pickKind(choice: KindChoice): void {
    this.kind.set(choice);
    this.addError.set(null);
  }

  protected typeText(event: Event): void {
    this.text.set((event.target as HTMLInputElement).value);
  }

  protected add(): void {
    const term = this.text().trim();
    if (term === '' || this.adding()) return;
    this.adding.set(true);
    this.addError.set(null);
    this.api.add(KIND_OF_CHOICE[this.kind()], term).subscribe({
      next: ({ term: added }) => {
        this.cancelPoll();
        this.adding.set(false);
        this.text.set('');
        this.terms.update((terms) => [...terms, added]);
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
        this.cancelPoll();
        this.finishRemoving(term.id);
        this.terms.update((terms) => terms.filter((candidate) => candidate.id !== term.id));
        this.reloadLists();
      },
      error: (error: HttpErrorResponse) => {
        this.finishRemoving(term.id);
        this.loadError.set(this.errorText(error));
      },
    });
  }

  protected reloadTerms(): void {
    this.api.list().subscribe({
      next: ({ terms }) => {
        this.terms.set(terms);
        this.loaded.set(true);
        this.loadError.set(null);
      },
      error: (error: HttpErrorResponse) => {
        this.loaded.set(true);
        this.loadError.set(this.errorText(error));
      },
    });
  }

  private pollTerms(): void {
    this.poll = this.api.list().subscribe({
      next: ({ terms }) => {
        const finished = this.finishedBackfilling(terms);
        this.terms.set(terms);
        this.loadError.set(null);
        if (finished) this.reloadLists();
      },
      error: (error: HttpErrorResponse) => {
        this.loadError.set(this.errorText(error));
        this.failedPolls.update((count) => count + 1);
      },
    });
  }

  /** A poll still in flight when an add or a remove lands may have read the list before it, and would undo it. */
  private cancelPoll(): void {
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
  }

  private errorText(error: HttpErrorResponse): string {
    const problem = parseProblem(error);
    const key = ERROR_KEYS[problem.type];
    return key === undefined ? problemText(problem, this.i18n) : this.i18n.translate(key);
  }
}
