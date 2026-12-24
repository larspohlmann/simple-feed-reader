import { A11yModule } from '@angular/cdk/a11y';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { HttpErrorResponse } from '@angular/common/http';
import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Observable, map } from 'rxjs';
import { LanguageService } from '../../../core/i18n/language.service';
import { Problem, parseProblem, problemText } from '../../../core/problem';
import { LABEL_NAME_MAX } from '../../../reader/labels/labels.models';
import { LabelsStore } from '../../../reader/labels/labels.store';
import { SubscriptionsStore } from '../../../reader/state/subscriptions.store';
import { ButtonComponent } from '../../../shared/button/button.component';
import { ChecklistComponent } from '../../../shared/checklist/checklist.component';
import { ConfirmService } from '../../../shared/confirm-dialog/confirm.service';
import { ErrorBannerComponent } from '../../../shared/error-banner/error-banner.component';
import { FaviconComponent } from '../../../shared/favicon/favicon.component';
import { inputValue } from '../../../shared/input-value';
import {
  MenuSelectComponent,
  MenuSelectOption,
} from '../../../shared/menu-select/menu-select.component';
import { OverlayPanelComponent } from '../../../shared/overlay-panel/overlay-panel.component';
import { PendingDotsComponent } from '../../../shared/pending-dots/pending-dots.component';
import { SegmentedChoiceComponent } from '../../../shared/segmented-choice/segmented-choice.component';
import { RULE_ACTION_TYPES, RULE_KINDS, RuleActionType, RuleKind } from '../rule';
import { UNKNOWN_FEED_PROBLEM, buildNameCollator } from '../rule-feeds';
import { RuleDto, RulesApi } from '../rules-api';
import { FeedsScope, RuleForm } from './rule-form';

const UNKNOWN_LABEL_PROBLEM = 'rule_unknown_label';
const RULE_GONE_PROBLEM = 'not_found';

const ACTION_SYMBOLS: Record<RuleActionType, string> = { mute: 'visibility_off', label: 'label' };

export interface RuleDialogData {
  /** Null for a new rule. */
  readonly rule: RuleDto | null;
}

/** What the dialog changed on the server; it closes without one when it changed nothing. */
export type RuleDialogResult =
  | { readonly type: 'saved'; readonly rule: RuleDto }
  | { readonly type: 'removed'; readonly ruleId: number };

@Component({
  selector: 'app-rule-dialog',
  imports: [
    A11yModule,
    ButtonComponent,
    ChecklistComponent,
    ErrorBannerComponent,
    FaviconComponent,
    MenuSelectComponent,
    OverlayPanelComponent,
    PendingDotsComponent,
    SegmentedChoiceComponent,
    TranslocoPipe,
  ],
  templateUrl: './rule-dialog.component.html',
  styleUrl: './rule-dialog.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RuleDialogComponent {
  private readonly ref = inject<DialogRef<RuleDialogResult>>(DialogRef);
  private readonly api = inject(RulesApi);
  private readonly confirm = inject(ConfirmService);
  protected readonly labels = inject(LabelsStore);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);
  protected readonly subscriptions = inject(SubscriptionsStore);
  protected readonly rule = inject<RuleDialogData>(DIALOG_DATA).rule;

  protected readonly form = new RuleForm(this.rule, {
    subscriptions: this.subscriptions.subscriptions,
    labels: this.labels.labels,
    collator: computed(() => buildNameCollator(this.language.lang())),
  });

  protected readonly inputValue = inputValue;
  protected readonly labelNameMax = LABEL_NAME_MAX;
  protected readonly scopes: readonly FeedsScope[] = ['all', 'only'];
  protected readonly kindOptions = RULE_KINDS.map((kind): MenuSelectOption<RuleKind> => ({
    value: kind,
    label: this.i18n.translate(`settings.rules.kind.${kind}`),
  }));
  protected readonly actionOptions = RULE_ACTION_TYPES.map(
    (type): MenuSelectOption<RuleActionType> => ({
      value: type,
      label: this.i18n.translate(`settings.rules.action.${type}`),
      symbol: ACTION_SYMBOLS[type],
    }),
  );
  protected readonly labelOptions = computed(() =>
    this.labels.labels().map((label): MenuSelectOption<number> => ({
      value: label.id,
      label: label.name,
      labelGlyph: label,
    })),
  );

  protected readonly feedsError = computed(() => this.formatProblem(this.subscriptions.error()));
  /** Labels held from before still serve, so a failed load matters only while none is chosen. */
  protected readonly labelsError = computed(() =>
    this.form.action() === null ? this.formatProblem(this.labels.error()) : null,
  );
  private readonly feedsSettled = computed(
    () =>
      this.form.scope() === 'all' ||
      (this.subscriptions.resolved() && this.subscriptions.error() === null),
  );

  protected readonly running = signal<'save' | 'remove' | null>(null);
  protected readonly error = signal<string | null>(null);
  protected readonly creatingLabel = signal(false);
  protected readonly labelNameError = signal<string | null>(null);
  protected readonly canSave = computed(
    () =>
      this.form.draft() !== null &&
      this.feedsSettled() &&
      !this.creatingLabel() &&
      this.running() !== 'remove',
  );

  constructor() {
    this.labels.reloadIfStale();
    this.subscriptions.loadIfStale();
  }

  protected save(): void {
    const draft = this.form.draft();
    if (draft === null || this.running() !== null) return;
    if (!this.form.hasChanged()) {
      this.cancel();
      return;
    }
    const answer = this.rule === null ? this.api.add(draft) : this.api.change(this.rule.id, draft);
    this.running.set('save');
    this.closeAfter(answer.pipe(map(({ rule }) => ({ type: 'saved', rule }))));
  }

  protected askToRemove(rule: RuleDto): void {
    this.confirm.confirmThen(
      {
        title: this.i18n.translate('settings.rules.dialog.removeTitle'),
        message: this.i18n.translate(`settings.rules.dialog.removeQuestion.${rule.action.type}`, {
          term: rule.term,
        }),
        confirmLabel: this.i18n.translate('settings.rules.dialog.remove'),
        danger: true,
      },
      () => this.remove(rule),
    );
  }

  private remove({ id }: RuleDto): void {
    this.running.set('remove');
    this.closeAfter(this.api.remove(id).pipe(map(() => ({ type: 'removed', ruleId: id }))));
  }

  protected cancel(): void {
    this.ref.close();
  }

  protected createLabel(name: string): void {
    this.creatingLabel.set(true);
    this.labels.create(name).subscribe({
      next: (label) => {
        this.creatingLabel.set(false);
        this.form.labelId.set(label.id);
      },
      error: (error: HttpErrorResponse) => {
        this.creatingLabel.set(false);
        this.labelNameError.set(problemText(parseProblem(error), this.i18n));
      },
    });
  }

  private closeAfter(change: Observable<RuleDialogResult>): void {
    this.ref.disableClose = true;
    this.error.set(null);
    change.subscribe({
      next: (result) => this.ref.close(result),
      error: (error: HttpErrorResponse) => this.recover(parseProblem(error)),
    });
  }

  private recover(problem: Problem): void {
    if (this.rule !== null && problem.type === RULE_GONE_PROBLEM) {
      this.ref.close({ type: 'removed', ruleId: this.rule.id });
      return;
    }
    this.ref.disableClose = false;
    this.running.set(null);
    this.error.set(problemText(problem, this.i18n));
    if (problem.type === UNKNOWN_LABEL_PROBLEM) this.labels.reload();
    if (problem.type === UNKNOWN_FEED_PROBLEM) this.subscriptions.load();
  }

  private formatProblem(problem: Problem | null): string | null {
    return problem === null ? null : problemText(problem, this.i18n);
  }
}
