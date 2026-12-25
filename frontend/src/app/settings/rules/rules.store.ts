import { HttpErrorResponse } from '@angular/common/http';
import { DestroyRef, Injectable, computed, inject } from '@angular/core';
import { accountSignal, onIdentityChange } from '../../core/auth/session-identity';
import { Problem, parseProblem } from '../../core/problem';
import { EntriesStore } from '../../reader/state/entries.store';
import { PendingDigestChoices } from '../../reader/state/pending-digest-choices';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { StaleGatedLoad } from '../../reader/state/stale-gated-load';
import { TrendingCountStore } from '../../reader/trending/trending-count.store';
import { LabelRuleDto, RuleChange, RuleDto, RulesApi } from './rules-api';

export const MATCHING_POLL_MS = 5000;

/** The reader's rules, kept between visits, so that the pages showing them cannot disagree (#3233). */
@Injectable({ providedIn: 'root' })
export class RulesStore {
  private readonly api = inject(RulesApi);
  private readonly entries = inject(EntriesStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly trendingCount = inject(TrendingCountStore);

  private readonly listed = accountSignal<RuleDto[]>([]);
  private readonly loadedOnce = accountSignal(false);
  private readonly problem = accountSignal<Problem | null>(null);
  /** Whether the last load of this visit succeeded; rows kept from an earlier one may miss a rule. */
  private readonly isCurrent = accountSignal(false);
  private readonly loads = new StaleGatedLoad();
  private readonly digestChoices = new PendingDigestChoices({
    rows: this.listed,
    loads: this.loads,
    save: (id, includeInDigest) => this.api.setInDigest(id, includeInDigest),
    load: () => this.load(),
  });

  readonly rules = this.digestChoices.rows;
  readonly labelRules = computed(() =>
    this.rules().filter((rule): rule is LabelRuleDto => rule.action.type === 'label'),
  );
  /** Whether a load has succeeded; a later one that fails keeps the list. */
  readonly hasLoaded = this.loadedOnce.asReadonly();
  readonly loadError = this.problem.asReadonly();

  private pollTimer: ReturnType<typeof setTimeout> | null = null;
  private isWatched = false;

  constructor() {
    onIdentityChange(() => this.stopLoading());
  }

  /** Loads now, then every MATCHING_POLL_MS while a rule matches, until the page is gone. The router destroys a page
   *  before it creates the next, so one watches at a time. */
  watch(destroyRef: DestroyRef): void {
    this.isWatched = true;
    destroyRef.onDestroy(() => this.leave());
    this.load();
  }

  adoptChange(change: RuleChange): void {
    const changedId = change.type === 'saved' ? change.rule.id : change.ruleId;
    this.listed.update((rules) => {
      const others = rules.filter((rule) => rule.id !== changedId);
      return change.type === 'saved' ? [...others, change.rule] : others;
    });
    if (this.isCurrent()) this.schedulePoll();
    else this.load();
    this.reloadLists();
  }

  setIncludeInDigest(id: number, value: boolean): void {
    this.digestChoices.choose(id, value);
  }

  private leave(): void {
    this.isWatched = false;
    this.isCurrent.set(false);
    this.stopLoading();
  }

  private load(): void {
    if (!this.isWatched) return;
    this.stopLoading();
    this.problem.set(null);
    this.loads.run(
      this.api.list(),
      ({ rules }) => {
        const finished = this.hasFinishedMatching(rules);
        this.listed.set(rules);
        this.loadedOnce.set(true);
        this.finishLoad(null);
        if (finished) this.reloadLists();
      },
      (error) => this.finishLoad(parseProblem(error as HttpErrorResponse)),
    );
  }

  private finishLoad(problem: Problem | null): void {
    this.problem.set(problem);
    this.isCurrent.set(problem === null);
    this.schedulePoll();
  }

  /** Restarts the wait: a list still in flight when a change lands may have been read before it. */
  private schedulePoll(): void {
    this.stopLoading();
    if (!this.listed().some((rule) => rule.matching)) return;
    this.pollTimer = setTimeout(() => this.load(), MATCHING_POLL_MS);
  }

  private stopLoading(): void {
    if (this.pollTimer !== null) clearTimeout(this.pollTimer);
    this.pollTimer = null;
    this.loads.forget();
  }

  private hasFinishedMatching(fresh: readonly RuleDto[]): boolean {
    const matchingIds = new Set(
      this.listed()
        .filter((rule) => rule.matching)
        .map((rule) => rule.id),
    );
    return fresh.some((rule) => !rule.matching && matchingIds.has(rule.id));
  }

  private reloadLists(): void {
    this.entries.reload();
    this.readingCounts.reloadWithLabels();
    this.trendingCount.load();
  }
}
