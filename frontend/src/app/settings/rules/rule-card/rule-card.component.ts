import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, input, output } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { pluralKey } from '../../../core/i18n/plural-key';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { ButtonComponent } from '../../../shared/button/button.component';
import { DisclosureComponent } from '../../../shared/disclosure/disclosure.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { LabelGlyphComponent } from '../../../shared/label-glyph/label-glyph.component';
import { PillDirective } from '../../../shared/pill/pill.directive';
import { injectNameCollator } from '../name-collator';
import {
  CARD_SYMBOLS,
  countMatches,
  groupByLabel,
  labelIdsOf,
  NAMED_IN_CARD,
  OpenPart,
  RuleCardKey,
} from '../rule-cards';
import { RuleInfoComponent } from '../rule-info/rule-info.component';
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
    RuleInfoComponent,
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
  readonly openParts = input<ReadonlySet<OpenPart>>(new Set());
  /** The searched text, marked in the rows' terms. */
  readonly marked = input('');

  readonly toggled = output<{ part: OpenPart; open: boolean }>();
  readonly edit = output<RuleDto>();
  readonly add = output<void>();
  readonly digestToggled = output<RuleDto>();

  private readonly labels = inject(LabelsStore);
  private readonly collator = injectNameCollator();

  protected readonly pluralKey = pluralKey;
  protected readonly symbol = computed(() => CARD_SYMBOLS[this.key()]);
  protected readonly searching = computed(() => this.marked() !== '');

  /** None on the label card: a post that two label rules match would count twice. */
  protected readonly matchTotal = computed(() =>
    this.key() === 'label' ? null : countMatches(this.rules()),
  );

  private readonly knownLabels = computed(() =>
    labelIdsOf(this.rules())
      .map((id) => this.labels.byId(id))
      .filter((label) => label !== null),
  );
  protected readonly namedLabels = computed(() => this.knownLabels().slice(0, NAMED_IN_CARD));
  protected readonly unnamedLabelCount = computed(() => this.knownLabels().length - NAMED_IN_CARD);

  protected readonly labelGroups = computed(() =>
    groupByLabel(this.rules(), this.knownLabels(), this.collator()),
  );

  protected isOpen(part: OpenPart): boolean {
    return this.searching() || this.openParts().has(part);
  }
}
