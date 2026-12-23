import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Observable } from 'rxjs';
import { LanguageService } from '../../../core/i18n/language.service';
import { parseProblem, problemText } from '../../../core/problem';
import { SubscriptionRows } from '../../../reader/state/subscription-rows';
import { SubscriptionsStore } from '../../../reader/state/subscriptions.store';
import { ButtonComponent } from '../../../shared/button/button.component';
import { Checklist } from '../../../shared/checklist/checklist';
import { ChecklistComponent } from '../../../shared/checklist/checklist.component';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { FaviconComponent } from '../../../shared/favicon/favicon.component';
import { OverlayPanelComponent } from '../../../shared/overlay-panel/overlay-panel.component';
import { PendingDotsComponent } from '../../../shared/pending-dots/pending-dots.component';
import { SegmentedChoiceComponent } from '../../../shared/segmented-choice/segmented-choice.component';
import { MutedTermKind } from '../muted-term';
import {
  ALL_FEEDS,
  FeedOption,
  MutedTermFeeds,
  UNKNOWN_FEED_PROBLEM,
  feedOption,
  offeredFeeds,
} from '../muted-term-feeds';

export interface MutedTermFeedsDialogData {
  /** Null for the term still being typed into the form. */
  readonly term: string | null;
  readonly kind: MutedTermKind;
  readonly feeds: MutedTermFeeds;
  readonly save: (feeds: MutedTermFeeds) => Observable<unknown>;
}

type FeedsChoice = 'all' | 'only';

@Component({
  selector: 'app-muted-term-feeds-dialog',
  imports: [
    A11yModule,
    ButtonComponent,
    ChecklistComponent,
    ErrorBannerComponent,
    FaviconComponent,
    OverlayPanelComponent,
    PendingDotsComponent,
    SegmentedChoiceComponent,
    TranslocoPipe,
  ],
  templateUrl: './muted-term-feeds-dialog.component.html',
  styleUrl: './muted-term-feeds-dialog.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class MutedTermFeedsDialogComponent {
  private readonly ref = inject<DialogRef<void>>(DialogRef);
  protected readonly data = inject<MutedTermFeedsDialogData>(DIALOG_DATA);
  protected readonly subscriptions = inject(SubscriptionsStore);
  private readonly rows = inject(SubscriptionRows);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);

  protected readonly choices: readonly FeedsChoice[] = ['all', 'only'];
  protected readonly choice = signal<FeedsChoice>(this.data.feeds.allFeeds ? 'all' : 'only');

  private readonly collator = computed(
    () => new Intl.Collator(this.language.lang(), { sensitivity: 'base', numeric: true }),
  );
  protected readonly offered = computed(() =>
    offeredFeeds(this.subscriptions.subscriptions(), this.data.kind, this.collator()),
  );
  protected readonly picks = new Checklist<number, FeedOption>(
    this.offered,
    () => this.data.feeds.subscriptionIds,
    (id) => this.findUnofferedFeed(id),
  );

  protected readonly loadError = computed(() => {
    const problem = this.subscriptions.error();
    return problem === null ? null : problemText(problem, this.i18n);
  });
  protected readonly saving = signal(false);
  protected readonly saveError = signal<string | null>(null);
  protected readonly canSave = computed(
    () =>
      this.choice() === 'all' ||
      (this.subscriptions.resolved() && this.loadError() === null && this.picks.hasPick()),
  );

  constructor() {
    this.loadSubscriptions();
  }

  protected save(): void {
    if (this.saving()) return;
    const closeWasDisabled = this.ref.disableClose;
    this.ref.disableClose = true;
    this.saving.set(true);
    this.saveError.set(null);
    const feeds =
      this.choice() === 'all' ? ALL_FEEDS : { allFeeds: false, subscriptionIds: this.picks.keys() };
    this.data.save(feeds).subscribe({
      complete: () => this.ref.close(),
      error: (error: HttpErrorResponse) => {
        this.saving.set(false);
        this.ref.disableClose = closeWasDisabled;
        const problem = parseProblem(error);
        this.saveError.set(problemText(problem, this.i18n));
        if (problem.type === UNKNOWN_FEED_PROBLEM) this.subscriptions.load();
      },
    });
  }

  protected cancel(): void {
    this.ref.close();
  }

  /** The counts tick marks the rows fresh without adding any, so a feed that joined elsewhere needs a load. */
  private loadSubscriptions(): void {
    if (this.data.feeds.subscriptionIds.some((id) => this.rows.find(id) === null)) {
      this.subscriptions.load();
    } else {
      this.subscriptions.loadIfStale();
    }
  }

  private findUnofferedFeed(id: number): FeedOption | null {
    const subscription = this.rows.find(id);
    return subscription ? feedOption(subscription) : null;
  }
}
