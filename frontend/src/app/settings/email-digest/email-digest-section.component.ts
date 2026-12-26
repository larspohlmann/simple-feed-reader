import { ChangeDetectionStrategy, Component, DestroyRef, computed, inject } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { ActiveDictionary } from '../../core/i18n/active-dictionary';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { DigestService } from '../../core/preferences/digest.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { problemText } from '../../core/problem';
import { LabelsStore } from '../../reader/labels/labels.store';
import { FollowedStoriesStore } from '../../reader/state/followed-stories.store';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { injectNameCollator } from '../rules/name-collator';
import { LabelRuleDto } from '../rules/rules-api';
import { DEFAULT_ORDER, sortRules } from '../rules/rules-order';
import { RulesStore } from '../rules/rules.store';
import { DigestImageExplanationComponent } from './digest-image-explanation.component';
import { DigestScheduleComponent } from './digest-schedule.component';
import { DigestSourceComponent, DigestSourceRow } from './digest-source.component';
import { DigestTestMailComponent } from './digest-test-mail.component';

/** When the digest mail goes out, everything it can include, and a test of it (#3233). */
@Component({
  selector: 'app-email-digest-section',
  imports: [
    DigestImageExplanationComponent,
    DigestScheduleComponent,
    DigestSourceComponent,
    DigestTestMailComponent,
    SettingsGroupComponent,
    SettingsStackComponent,
    TranslocoPipe,
  ],
  templateUrl: './email-digest-section.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EmailDigestSectionComponent {
  private readonly labels = inject(LabelsStore);
  private readonly i18n = inject(TranslocoService);
  private readonly dictionary = inject(ActiveDictionary);
  private readonly collator = injectNameCollator();
  private readonly format = inject(DigestService).format;
  protected readonly searches = inject(SavedSearchesStore);
  protected readonly stories = inject(FollowedStoriesStore);
  protected readonly rules = inject(RulesStore);

  protected readonly availability = inject(DigestAvailabilityService).state;
  protected readonly explainsImages = computed(
    () => this.availability() !== 'mailDisabled' && this.format() === 'html',
  );
  protected readonly trendingEnabled = inject(PreferencesService).trendingEnabled;

  protected readonly searchRows = computed<DigestSourceRow[]>(() =>
    this.searches
      .savedSearches()
      .map(({ id, term, includeInDigest }) => ({ id, title: term, includeInDigest })),
  );

  /** The mail leaves the followed stories out while Trending is off, so none counts here either. */
  protected readonly storyRows = computed<DigestSourceRow[]>(() => {
    if (!this.trendingEnabled()) return [];
    this.dictionary.loaded();
    return this.stories.stories().map(({ id, headline, includeInDigest }) => ({
      id,
      title: headline ?? this.i18n.translate('reader.followedStoryFallback'),
      includeInDigest,
    }));
  });

  protected readonly ruleRows = computed<DigestSourceRow[]>(() => {
    this.dictionary.loaded();
    return sortRules(this.rules.labelRules(), DEFAULT_ORDER, this.collator()).map((rule) => ({
      id: rule.id,
      title: rule.term,
      description: this.describeRule(rule),
      includeInDigest: rule.includeInDigest,
    }));
  });

  protected readonly rulesError = computed(() => {
    this.dictionary.loaded();
    const problem = this.rules.loadError();
    return problem === null ? null : problemText(problem, this.i18n);
  });

  protected readonly sourcesLoaded = computed(
    () => this.searches.hasLoaded() && this.stories.hasLoaded() && this.rules.hasLoaded(),
  );
  protected readonly nothingIncluded = computed(() =>
    [...this.searchRows(), ...this.storyRows(), ...this.ruleRows()].every(
      (row) => !row.includeInDigest,
    ),
  );

  constructor() {
    this.searches.reloadIfStale();
    this.stories.reloadIfStale();
    this.labels.reloadIfStale();
    this.rules.watch(inject(DestroyRef));
  }

  private describeRule({ kind, action }: LabelRuleDto): string {
    const kindText = this.i18n.translate(`settings.rules.kind.${kind}`);
    const label = this.labels.byId(action.labelId);
    return label === null ? kindText : `${kindText} · ${label.name}`;
  }
}
