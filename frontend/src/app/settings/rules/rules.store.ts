import { DestroyRef, Injectable, computed, inject } from '@angular/core';
import { map } from 'rxjs';
import { EntriesStore } from '../../reader/state/entries.store';
import { PendingDigestChoices } from '../../reader/state/pending-digest-choices';
import { ReadingCounts } from '../../reader/state/reading-counts.service';
import { TrendingCountStore } from '../../reader/trending/trending-count.store';
import { WatchedList } from '../watched-list';
import { LabelRuleDto, RuleChange, RuleDto, RulesApi } from './rules-api';

/** The reader's rules, kept between visits, so that the pages showing them cannot disagree (#3233). */
@Injectable({ providedIn: 'root' })
export class RulesStore {
  private readonly api = inject(RulesApi);
  private readonly entries = inject(EntriesStore);
  private readonly readingCounts = inject(ReadingCounts);
  private readonly trendingCount = inject(TrendingCountStore);

  private readonly list = new WatchedList<RuleDto>({
    list: () => this.api.list().pipe(map(({ rules }) => rules)),
    isUnfinished: (rule) => rule.matching,
    adopted: (before, fresh) => {
      if (this.hasFinishedMatching(before, fresh)) this.reloadLists();
    },
  });
  private readonly digestChoices = new PendingDigestChoices({
    rows: this.list.rows,
    loads: this.list.loads,
    save: (id, includeInDigest) => this.api.setInDigest(id, includeInDigest),
    load: () => this.list.load(),
  });

  readonly rules = this.digestChoices.rows;
  readonly labelRules = computed(() =>
    this.rules().filter((rule): rule is LabelRuleDto => rule.action.type === 'label'),
  );
  readonly hasLoaded = this.list.hasLoaded;
  readonly loadError = this.list.loadError;

  watch(destroyRef: DestroyRef): void {
    this.list.watch(destroyRef);
  }

  adoptChange(change: RuleChange): void {
    const changedId = change.type === 'saved' ? change.rule.id : change.ruleId;
    this.list.rows.update((rules) => {
      const others = rules.filter((rule) => rule.id !== changedId);
      return change.type === 'saved' ? [...others, change.rule] : others;
    });
    this.list.followChange();
    this.reloadLists();
  }

  setIncludeInDigest(id: number, value: boolean): void {
    this.digestChoices.choose(id, value);
  }

  private hasFinishedMatching(before: readonly RuleDto[], fresh: readonly RuleDto[]): boolean {
    const matchingIds = new Set(before.filter((rule) => rule.matching).map((rule) => rule.id));
    return fresh.some((rule) => !rule.matching && matchingIds.has(rule.id));
  }

  private reloadLists(): void {
    this.entries.reload();
    this.readingCounts.reloadWithLabels();
    this.trendingCount.load();
  }
}
