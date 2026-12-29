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
import { problemText } from '../../core/problem';
import { LabelsStore } from '../../reader/labels/labels.store';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { inputValue } from '../../shared/input-value';
import {
  MenuSelectComponent,
  MenuSelectOption,
} from '../../shared/menu-select/menu-select.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { RULE_ACTION_TYPES } from './rule';
import { RuleCardComponent } from './rule-card/rule-card.component';
import {
  CARD_SYMBOLS,
  RULE_CARD_KEYS,
  RuleCardKey,
  cardKeyOf,
  groupIntoCards,
  presetOf,
} from './rule-cards';
import { RuleDialogComponent, RuleDialogData } from './rule-dialog/rule-dialog.component';
import { RuleFeedLines } from './rule-feed-lines';
import { matchesSearch } from './rule-search';
import { RuleChange, RuleDto } from './rules-api';
import { DEFAULT_ORDER, RULES_ORDERS, RulesOrder, sortRules } from './rules-order';
import { RulesStore } from './rules.store';

const MAX_RULES_WITHOUT_BAR = 5;

@Component({
  selector: 'app-rules-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    IconComponent,
    MenuSelectComponent,
    RouterLink,
    RuleCardComponent,
    SettingsGroupComponent,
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
  private readonly feedLines = inject(RuleFeedLines);

  protected readonly inputValue = inputValue;
  protected readonly presetOf = presetOf;
  protected readonly actionTypes = RULE_ACTION_TYPES;
  protected readonly cardSymbols = CARD_SYMBOLS;
  protected readonly starts = RULE_CARD_KEYS.map((key) => ({
    key,
    exampleKey:
      key === 'label'
        ? 'settings.rules.card.label.example'
        : `settings.rules.dialog.placeholder.${key}`,
  }));

  private readonly rules = this.store.rules;
  protected readonly loadError = computed(() => {
    const problem = this.store.loadError();
    return problem === null ? null : problemText(problem, this.i18n);
  });
  protected readonly hasNoRules = computed(
    () => this.store.hasLoaded() && this.rules().length === 0 && this.loadError() === null,
  );

  protected readonly order = signal<RulesOrder>(DEFAULT_ORDER);
  protected readonly sortOptions = computed<MenuSelectOption<RulesOrder>[]>(() => {
    this.dictionary.loaded();
    return RULES_ORDERS.map((order) => ({
      value: order,
      label: this.i18n.translate(`settings.rules.sort.${order}`),
    }));
  });

  protected readonly searchText = signal('');
  protected readonly showsBar = computed(() => this.rules().length > MAX_RULES_WITHOUT_BAR);
  /** Without the bar nothing could clear a search, so none applies. */
  private readonly appliedSearch = computed(() =>
    this.showsBar() ? this.searchText().trim() : '',
  );
  protected readonly searching = computed(() => this.appliedSearch() !== '');

  private readonly openCards = signal<ReadonlySet<RuleCardKey>>(new Set());
  private readonly listedRules = computed(() =>
    this.searching() ? this.rules().filter((rule) => this.isFound(rule)) : this.rules(),
  );
  protected readonly cards = computed(() => {
    const searching = this.searching();
    const sorted = sortRules(this.listedRules(), this.order(), this.feedLines.collator());
    return groupIntoCards(sorted).map((card) => ({
      ...card,
      marked: this.appliedSearch(),
      open: searching || this.openCards().has(card.key),
      /** Its own while searching: a card closed by hand during a search must not stay closed after it. */
      identity: `${card.key}${searching ? '-found' : ''}`,
    }));
  });
  protected readonly showsMutedLink = computed(
    () => !this.searching() && this.rules().some((rule) => rule.action.type === 'mute'),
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

  protected openDialog(data: RuleDialogData): void {
    this.dialog
      .open<RuleChange, RuleDialogData>(RuleDialogComponent, { panelClass: 'app-dialog', data })
      .closed.subscribe((change) => {
        if (change === undefined) return;
        this.keepFocus();
        this.store.adoptChange(change);
        if (change.type !== 'saved') return;
        if (data.rule === null) this.searchText.set('');
        this.setCardOpen(cardKeyOf(change.rule), true);
      });
  }

  /** A search opens its cards itself, which says nothing about how they stand without it. */
  protected followToggle(key: RuleCardKey, open: boolean): void {
    if (!this.searching()) this.setCardOpen(key, open);
  }

  protected toggleDigest(rule: RuleDto): void {
    this.store.setIncludeInDigest(rule.id, !rule.includeInDigest);
  }

  private setCardOpen(key: RuleCardKey, open: boolean): void {
    this.openCards.update((keys) => {
      const others = [...keys].filter((other) => other !== key);
      return new Set(open ? [...others, key] : others);
    });
  }

  private isFound(rule: RuleDto): boolean {
    const { action } = rule;
    return matchesSearch(rule, this.appliedSearch(), {
      feedTitles: this.feedLines.collectTitles(rule),
      labelName: action.type === 'label' ? (this.labels.byId(action.labelId)?.name ?? null) : null,
    });
  }

  /** The closed dialog gave the focus back to its button, which loses it when its row moves or goes. */
  private keepFocus(): void {
    const focused = this.document.activeElement as HTMLElement | null;
    afterNextRender(() => (focused?.isConnected ? focused.focus() : this.newRuleButton().focus()), {
      injector: this.injector,
    });
  }
}
