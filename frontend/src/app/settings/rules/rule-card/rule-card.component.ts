import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, input, output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { LanguageService } from '../../../core/i18n/language.service';
import { pluralKey } from '../../../core/i18n/plural-key';
import { formatInteger } from '../../../reader/format';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { selectionQueryParams } from '../../../reader/query/selection-params';
import { ButtonComponent } from '../../../shared/button/button.component';
import { DisclosureComponent } from '../../../shared/disclosure/disclosure.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { LabelGlyphComponent } from '../../../shared/label-glyph/label-glyph.component';
import { PillDirective } from '../../../shared/pill/pill.directive';
import { ProgressRingComponent } from '../../../shared/progress-ring/progress-ring.component';
import { injectNameCollator } from '../name-collator';
import {
  CARD_SYMBOLS,
  countMatches,
  groupByLabel,
  labelIdsOf,
  NAMED_IN_CARD,
  RuleCardKey,
} from '../rule-cards';
import { hasNoFeedLeft } from '../rule-feeds';
import { RuleRowComponent } from '../rule-row/rule-row.component';
import { RuleDto } from '../rules-api';

/** The rules of one kind: a head that says what they do, and a row for each once it is open. */
@Component({
  selector: 'app-rule-card',
  imports: [
    ButtonComponent,
    DisclosureComponent,
    IconComponent,
    LabelGlyphComponent,
    NgTemplateOutlet,
    PillDirective,
    ProgressRingComponent,
    RouterLink,
    RuleRowComponent,
    TranslocoPipe,
  ],
  templateUrl: './rule-card.component.html',
  styleUrl: './rule-card.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  host: { 'data-testid': 'rule-card', '[attr.data-card]': 'key()' },
})
export class RuleCardComponent {
  readonly key = input.required<RuleCardKey>();
  readonly rules = input.required<readonly RuleDto[]>();
  readonly open = input(false);
  /** The searched text, marked in the rows' terms. */
  readonly marked = input('');

  readonly toggled = output<boolean>();
  readonly edit = output<RuleDto>();
  readonly add = output<void>();
  readonly digestToggled = output<RuleDto>();

  private readonly labels = inject(LabelsStore);
  private readonly language = inject(LanguageService);
  private readonly collator = injectNameCollator();

  protected readonly pluralKey = pluralKey;
  protected readonly selectionQueryParams = selectionQueryParams;
  protected readonly symbol = computed(() => CARD_SYMBOLS[this.key()]);
  protected readonly searching = computed(() => this.marked() !== '');

  protected readonly matchTotal = computed(() => countMatches(this.rules()));
  protected readonly formattedTotal = computed(() =>
    formatInteger(this.matchTotal(), this.language.lang()),
  );
  protected readonly namedTerms = computed(() =>
    this.rules()
      .slice(0, NAMED_IN_CARD)
      .map((rule) => rule.term)
      .join(', '),
  );
  protected readonly unnamedTermCount = computed(() => this.rules().length - NAMED_IN_CARD);

  private readonly knownLabels = computed(() =>
    labelIdsOf(this.rules())
      .map((id) => this.labels.byId(id))
      .filter((label) => label !== null),
  );
  protected readonly namedLabels = computed(() => this.knownLabels().slice(0, NAMED_IN_CARD));
  protected readonly unnamedLabelCount = computed(() => this.knownLabels().length - NAMED_IN_CARD);

  protected readonly labelGroups = computed(() =>
    groupByLabel(this.rules(), (id) => this.labels.byId(id), this.collator()),
  );

  /** Of the rule that is least far; null when none is matching. */
  protected readonly matchingProgress = computed(() => {
    const matching = this.rules().filter((rule) => rule.matching);
    return matching.length === 0 ? null : Math.min(...matching.map((rule) => rule.progress ?? 0));
  });
  protected readonly feedlessRuleCount = computed(() => this.rules().filter(hasNoFeedLeft).length);
}
