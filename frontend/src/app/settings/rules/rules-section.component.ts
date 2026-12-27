import { Dialog } from '@angular/cdk/dialog';
import { DOCUMENT } from '@angular/common';
import {
  ChangeDetectionStrategy,
  Component,
  DestroyRef,
  Injector,
  OnInit,
  afterNextRender,
  computed,
  effect,
  inject,
  signal,
  viewChild,
} from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { ActiveDictionary } from '../../core/i18n/active-dictionary';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { problemText } from '../../core/problem';
import { LabelTally } from '../../reader/labels/labels.models';
import { LabelsStore } from '../../reader/labels/labels.store';
import { selectionQueryParams } from '../../reader/query/selection-params';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { FlagToggleDirective } from '../../shared/flag-toggle/flag-toggle.directive';
import { IconButtonDirective } from '../../shared/icon-button/icon-button.directive';
import { IconComponent } from '../../shared/icon/icon.component';
import { LabelGlyphComponent } from '../../shared/label-glyph/label-glyph.component';
import {
  MenuSelectComponent,
  MenuSelectOption,
} from '../../shared/menu-select/menu-select.component';
import { PillDirective } from '../../shared/pill/pill.directive';
import { ProgressRingComponent } from '../../shared/progress-ring/progress-ring.component';
import { SegmentedChoiceComponent } from '../../shared/segmented-choice/segmented-choice.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ACTION_SYMBOLS, RULE_ACTION_TYPES, RuleAction, RuleActionType } from './rule';
import { RuleDialogComponent, RuleDialogData } from './rule-dialog/rule-dialog.component';
import { RuleFeedLines } from './rule-feed-lines';
import { hasNoFeedLeft } from './rule-feeds';
import { RuleChange, RuleDto } from './rules-api';
import { DEFAULT_ORDER, RULES_ORDERS, RulesOrder, sortRules } from './rules-order';
import { RulesStore } from './rules.store';

type RulesFilter = 'all' | RuleActionType;

@Component({
  selector: 'app-rules-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    FlagToggleDirective,
    IconButtonDirective,
    IconComponent,
    LabelGlyphComponent,
    MenuSelectComponent,
    PillDirective,
    ProgressRingComponent,
    RouterLink,
    SegmentedChoiceComponent,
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
  private readonly store = inject(RulesStore);
  private readonly labels = inject(LabelsStore);
  private readonly i18n = inject(TranslocoService);
  private readonly dictionary = inject(ActiveDictionary);
  private readonly dialog = inject(Dialog);
  private readonly document = inject(DOCUMENT);
  private readonly injector = inject(Injector);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly feedLines = inject(RuleFeedLines);
  protected readonly digestOn = inject(DigestAvailabilityService).digestOn;

  protected readonly hasNoFeedLeft = hasNoFeedLeft;
  protected readonly selectionQueryParams = selectionQueryParams;
  protected readonly actionTypes = RULE_ACTION_TYPES;
  protected readonly actionSymbols = ACTION_SYMBOLS;
  protected readonly filters: readonly RulesFilter[] = ['all', ...RULE_ACTION_TYPES];

  private readonly rules = this.store.rules;
  protected readonly hasLoaded = this.store.hasLoaded;
  protected readonly loadError = computed(() => {
    const problem = this.store.loadError();
    return problem === null ? null : problemText(problem, this.i18n);
  });
  protected readonly pickedFilter = signal<RulesFilter>('all');
  protected readonly order = signal<RulesOrder>(DEFAULT_ORDER);
  protected readonly sortOptions = computed<MenuSelectOption<RulesOrder>[]>(() => {
    this.dictionary.loaded();
    return RULES_ORDERS.map((order) => ({
      value: order,
      label: this.i18n.translate(`settings.rules.sort.${order}`),
    }));
  });

  protected readonly showsBar = computed(() => this.rules().length > 1);
  /** Without the bar nothing could lift a filter, so none applies. */
  protected readonly filter = computed(() => (this.showsBar() ? this.pickedFilter() : 'all'));
  protected readonly filterCounts = computed(
    () =>
      Object.fromEntries(
        this.filters.map((filter) => [filter, this.filterRules(filter).length]),
      ) as Record<RulesFilter, number>,
  );
  protected readonly visibleRules = computed(() =>
    sortRules(this.filterRules(this.filter()), this.order(), this.feedLines.collator()),
  );

  private readonly newRuleButton = viewChild.required<ButtonComponent>('newRule');

  constructor() {
    effect(() => this.feedLines.loadMissingSubscriptions(this.rules()));
  }

  ngOnInit(): void {
    this.feedLines.loadSubscriptionsIfStale();
    this.labels.reloadIfStale();
    this.store.watch(this.destroyRef);
  }

  /** The label a rule sets; null for a mute rule, until the labels have loaded, and for a label that is gone. */
  protected findLabel(action: RuleAction): LabelTally | null {
    return action.type === 'label' ? this.labels.byId(action.labelId) : null;
  }

  protected openDialog(rule: RuleDto | null): void {
    this.dialog
      .open<RuleChange, RuleDialogData>(RuleDialogComponent, {
        panelClass: 'app-dialog',
        data: { rule },
      })
      .closed.subscribe((change) => {
        if (change === undefined) return;
        this.keepFocus();
        this.store.adoptChange(change);
      });
  }

  protected toggleDigest(rule: RuleDto): void {
    this.store.setIncludeInDigest(rule.id, !rule.includeInDigest);
  }

  private filterRules(filter: RulesFilter): RuleDto[] {
    return this.rules().filter((rule) => filter === 'all' || rule.action.type === filter);
  }

  /** The closed dialog gave the focus back to its button, which loses it when its row moves or goes. */
  private keepFocus(): void {
    const focused = this.document.activeElement as HTMLElement | null;
    afterNextRender(() => (focused?.isConnected ? focused.focus() : this.newRuleButton().focus()), {
      injector: this.injector,
    });
  }
}
