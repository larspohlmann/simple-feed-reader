import { ChangeDetectionStrategy, Component, computed, inject, input, output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { LanguageService } from '../../../core/i18n/language.service';
import { pluralKey } from '../../../core/i18n/plural-key';
import { DigestAvailabilityService } from '../../../core/preferences/digest-availability.service';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { formatInteger } from '../../../reader/format';
import { selectionQueryParams } from '../../../reader/query/selection-params';
import { ButtonComponent } from '../../../shared/button/button.component';
import { FaviconComponent } from '../../../shared/favicon/favicon.component';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { IconButtonDirective } from '../../../shared/icon-button/icon-button.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { LabelGlyphComponent } from '../../../shared/label-glyph/label-glyph.component';
import { MarkedTextComponent } from '../../../shared/marked-text/marked-text.component';
import { PillDirective } from '../../../shared/pill/pill.directive';
import { ProgressRingComponent } from '../../../shared/progress-ring/progress-ring.component';
import { RuleFeedLines } from '../rule-feed-lines';
import { hasNoFeedLeft, shortFeedName } from '../rule-feeds';
import { RuleDto } from '../rules-api';

/** One rule in an open card; draws the hairline above itself. */
@Component({
  selector: 'app-rule-row',
  imports: [
    ButtonComponent,
    FaviconComponent,
    FlagToggleDirective,
    IconButtonDirective,
    IconComponent,
    LabelGlyphComponent,
    MarkedTextComponent,
    PillDirective,
    ProgressRingComponent,
    RouterLink,
    TranslocoPipe,
  ],
  templateUrl: './rule-row.component.html',
  styleUrl: './rule-row.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { 'data-testid': 'rule-row' },
})
export class RuleRowComponent {
  readonly rule = input.required<RuleDto>();
  /** The searched text, marked in the term. */
  readonly marked = input('');

  readonly edit = output<void>();
  readonly digestToggled = output<void>();

  private readonly labels = inject(LabelsStore);
  private readonly language = inject(LanguageService);
  protected readonly feedLines = inject(RuleFeedLines);
  protected readonly digestOn = inject(DigestAvailabilityService).digestOn;

  protected readonly pluralKey = pluralKey;
  protected readonly shortFeedName = shortFeedName;

  /** Null for a mute rule, until the labels have loaded, and for a label that is gone. */
  protected readonly label = computed(() => {
    const action = this.rule().action;
    return action.type === 'label' ? this.labels.byId(action.labelId) : null;
  });
  /** Where the pill and the count of a label rule lead; null for a mute rule. */
  protected readonly labelledView = computed(() => {
    const action = this.rule().action;
    return action.type === 'label'
      ? selectionQueryParams({ view: 'labeled', label: action.labelId })
      : null;
  });
  protected readonly matchCount = computed(() =>
    formatInteger(this.rule().matchCount, this.language.lang()),
  );
  protected readonly lostItsFeeds = computed(() => hasNoFeedLeft(this.rule()));
  protected readonly showsFeeds = computed(() => this.feedLines.canName(this.rule()));
  protected readonly namedFeeds = computed(() => this.feedLines.pickNamed(this.rule()));
  protected readonly shortensAName = computed(() =>
    this.namedFeeds().feeds.some((feed) => shortFeedName(feed.title) !== feed.title),
  );
  protected readonly showsNote = computed(
    () => this.rule().action.type === 'label' || this.showsFeeds(),
  );
}
