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
  signal,
} from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Subscription } from 'rxjs';
import { parseProblem, problemText } from '../../core/problem';
import { LabelTally } from '../../reader/labels/labels.models';
import { LabelsStore } from '../../reader/labels/labels.store';
import { EntriesStore } from '../../reader/state/entries.store';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { TrendingCountStore } from '../../reader/trending/trending-count.store';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { LabelGlyphComponent } from '../../shared/label-glyph/label-glyph.component';
import { PendingDotsComponent } from '../../shared/pending-dots/pending-dots.component';
import { PillDirective } from '../../shared/pill/pill.directive';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { RuleAction } from './rule';
import {
  RuleDialogComponent,
  RuleDialogData,
  RuleDialogResult,
} from './rule-dialog/rule-dialog.component';
import { RuleFeedLines } from './rule-feed-lines';
import { hasNoFeedLeft } from './rule-feeds';
import { RuleDto, RulesApi } from './rules-api';
import { DEFAULT_ORDER, RulesOrder, RulesSortKey, nextOrder, sortRules } from './rules-order';

export const BACKFILL_POLL_MS = 5000;

type RulesFilter = 'all' | RuleAction['type'];

@Component({
  selector: 'app-rules-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    IconComponent,
    LabelGlyphComponent,
    PendingDotsComponent,
    PillDirective,
    RouterLink,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    TranslocoPipe,
  ],
  templateUrl: './rules-section.component.html',
  styleUrl: './rules-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [RuleFeedLines],
})
export class RulesSectionComponent implements OnInit {
  private readonly api = inject(RulesApi);
  private readonly entries = inject(EntriesStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly trendingCount = inject(TrendingCountStore);
  private readonly labels = inject(LabelsStore);
  private readonly i18n = inject(TranslocoService);
  private readonly dialog = inject(Dialog);
  protected readonly feedLines = inject(RuleFeedLines);

  protected readonly hasNoFeedLeft = hasNoFeedLeft;
  protected readonly filters: readonly RulesFilter[] = ['all', 'mute', 'label'];
  protected readonly sortKeys: readonly RulesSortKey[] = ['name', 'matches'];

  private readonly rules = signal<RuleDto[]>([]);
  protected readonly loaded = signal(false);
  protected readonly loadError = signal<string | null>(null);
  private readonly pickedFilter = signal<RulesFilter>('all');
  protected readonly order = signal<RulesOrder>(DEFAULT_ORDER);

  protected readonly showsBar = computed(() => this.rules().length > 1);
  /** Without the bar nothing could lift a filter, so none applies. */
  protected readonly filter = computed(() => (this.showsBar() ? this.pickedFilter() : 'all'));
  protected readonly filterCounts = computed<Record<RulesFilter, number>>(() => ({
    all: this.rules().length,
    mute: this.rules().filter((rule) => rule.action.type === 'mute').length,
    label: this.rules().filter((rule) => rule.action.type === 'label').length,
  }));
  protected readonly visibleRules = computed(() => {
    const filter = this.filter();
    return sortRules(
      this.rules().filter((rule) => filter === 'all' || rule.action.type === filter),
      this.order(),
      this.feedLines.collator(),
    );
  });

  private pollTimer: ReturnType<typeof setTimeout> | null = null;
  private poll: Subscription | null = null;

  constructor() {
    inject(DestroyRef).onDestroy(() => this.cancelPoll());
    effect(() => this.feedLines.loadMissingSubscriptions(this.rules()));
  }

  ngOnInit(): void {
    this.feedLines.loadSubscriptionsIfStale();
    this.labels.reloadIfStale();
    this.api.list().subscribe({
      next: ({ rules }) => {
        this.applyRules(rules);
        this.loaded.set(true);
        this.schedulePoll();
      },
      error: (error: HttpErrorResponse) => {
        this.loaded.set(true);
        this.loadError.set(this.errorText(error));
      },
    });
  }

  protected pickFilter(filter: RulesFilter): void {
    this.pickedFilter.set(filter);
  }

  protected pickSort(by: RulesSortKey): void {
    this.order.update((current) => nextOrder(current, by));
  }

  /** The label a rule sets; null for a mute rule, until the labels have loaded, and for a label that is gone. */
  protected findLabel(action: RuleAction): LabelTally | null {
    if (action.type !== 'label') return null;
    return this.labels.labels().find((label) => label.id === action.labelId) ?? null;
  }

  protected openDialog(rule: RuleDto | null): void {
    this.dialog
      .open<RuleDialogResult, RuleDialogData>(RuleDialogComponent, {
        panelClass: 'app-dialog',
        data: { rule },
      })
      .closed.subscribe((result) => {
        if (result !== undefined) this.adoptChange(result);
      });
  }

  private adoptChange(change: RuleDialogResult): void {
    const changedId = change.type === 'saved' ? change.rule.id : change.ruleId;
    this.rules.update((rules) => {
      const others = rules.filter((rule) => rule.id !== changedId);
      return change.type === 'saved' ? [...others, change.rule] : others;
    });
    this.schedulePoll();
    this.reloadLists();
  }

  private applyRules(rules: RuleDto[]): void {
    this.rules.set(rules);
    this.loadError.set(null);
  }

  /** Restarts the wait: a poll still in flight when a change lands may have read the list before it. */
  private schedulePoll(): void {
    this.cancelPoll();
    if (!this.rules().some((rule) => rule.matching)) return;
    this.pollTimer = setTimeout(() => this.pollRules(), BACKFILL_POLL_MS);
  }

  private pollRules(): void {
    this.pollTimer = null;
    this.poll = this.api.list().subscribe({
      next: ({ rules }) => {
        const finished = this.hasFinishedMatching(rules);
        this.applyRules(rules);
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

  private hasFinishedMatching(fresh: readonly RuleDto[]): boolean {
    const matchingIds = new Set(
      this.rules()
        .filter((rule) => rule.matching)
        .map((rule) => rule.id),
    );
    return fresh.some((rule) => !rule.matching && matchingIds.has(rule.id));
  }

  private reloadLists(): void {
    this.entries.reload();
    this.readingCounts.reload();
    this.trendingCount.load();
    this.labels.reload();
  }

  private errorText(error: HttpErrorResponse): string {
    return problemText(parseProblem(error), this.i18n);
  }
}
