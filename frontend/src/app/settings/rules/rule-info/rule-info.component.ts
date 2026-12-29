import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { LanguageService } from '../../../core/i18n/language.service';
import { pluralKey } from '../../../core/i18n/plural-key';
import { formatInteger } from '../../../reader/format';
import { ProgressRingComponent } from '../../../shared/progress-ring/progress-ring.component';
import { NAMED_IN_CARD } from '../rule-cards';
import { hasNoFeedLeft } from '../rule-feeds';
import { RuleDto } from '../rules-api';

/** What the rules under a card's or a label group's head do; once it is open, their rows say all but the total. */
@Component({
  selector: 'app-rule-info',
  imports: [NgTemplateOutlet, ProgressRingComponent, TranslocoPipe],
  templateUrl: './rule-info.component.html',
  styleUrl: './rule-info.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class RuleInfoComponent {
  /** Whose head it stands in; leads the test ids. */
  readonly owner = input.required<'rule-card' | 'rule-group'>();
  readonly rules = input.required<readonly RuleDto[]>();
  readonly open = input.required<boolean>();
  /** How many posts the rules hide or label; null where the head tells neither that nor the terms. */
  readonly postCount = input.required<number | null>();

  private readonly language = inject(LanguageService);

  protected readonly pluralKey = pluralKey;
  protected readonly actionType = computed(() => this.rules()[0].action.type);
  protected readonly formattedCount = computed(() =>
    formatInteger(this.postCount() ?? 0, this.language.lang()),
  );
  protected readonly namedTerms = computed(() =>
    this.rules()
      .slice(0, NAMED_IN_CARD)
      .map((rule) => rule.term)
      .join(', '),
  );
  protected readonly unnamedTermCount = computed(() => this.rules().length - NAMED_IN_CARD);

  /** Of the rule that is least far; null when none is matching. */
  protected readonly matchingProgress = computed(() => {
    const matching = this.rules().filter((rule) => rule.matching);
    return matching.length === 0 ? null : Math.min(...matching.map((rule) => rule.progress ?? 0));
  });
  protected readonly showsMatching = computed(
    () => !this.open() && this.matchingProgress() !== null,
  );
  protected readonly feedlessRuleCount = computed(() => this.rules().filter(hasNoFeedLeft).length);
}
