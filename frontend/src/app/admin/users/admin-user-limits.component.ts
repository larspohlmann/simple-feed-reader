import {
  ChangeDetectionStrategy,
  Component,
  computed,
  inject,
  input,
  linkedSignal,
  output,
  signal,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { LanguageService } from '../../core/i18n/language.service';
import { formatLongDate, trialDaysRemaining } from '../../reader/format';
import { ButtonComponent } from '../../shared/button/button.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { AdminUserDetailDto } from '../admin.models';

type TrialState = 'none' | 'active' | 'expired';

const maxTrialDays = 3650;
const defaultTrialDays = 14;

const trialActionKeys: Record<TrialState, string> = {
  none: 'admin.detail.startTrial',
  active: 'admin.detail.extendTrial',
  expired: 'admin.detail.restartTrial',
};

@Component({
  selector: 'app-admin-user-limits',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [ButtonComponent, SettingsRowComponent, TranslocoPipe],
  templateUrl: './admin-user-limits.component.html',
  styleUrl: './admin-user-limits.component.scss',
})
export class AdminUserLimitsComponent {
  private readonly language = inject(LanguageService);

  readonly detail = input.required<AdminUserDetailDto>();

  readonly trialStarted = output<number>();
  readonly trialCleared = output<void>();
  readonly limitSaved = output<number | null>();

  protected readonly maxTrialDays = maxTrialDays;

  protected readonly defaultTrialDays = defaultTrialDays;

  // The inputs bind only these seeds: binding the typed state would let Angular wipe "5e" as ''.
  protected readonly maxFeedsSeed = computed(() => this.detail().limits.maxSubscriptions);

  protected readonly trialDays = signal<number | null>(defaultTrialDays);
  protected readonly maxFeeds = linkedSignal(() => this.maxFeedsSeed());
  // A number input holding "1e" or "-" reports '' like an empty one; that must not read as "default".
  private readonly maxFeedsUnparseable = linkedSignal({
    source: this.maxFeedsSeed,
    computation: () => false,
  });

  protected readonly trialState = computed<TrialState>(() => {
    const endsAt = this.detail().limits.trialEndsAt;
    if (endsAt === null) return 'none';
    return trialDaysRemaining(endsAt) !== null ? 'active' : 'expired';
  });

  protected readonly trialDaysLeft = computed(
    () => trialDaysRemaining(this.detail().limits.trialEndsAt) ?? 0,
  );

  /** A suspended account whose trial has ended was suspended by the trial, not by an admin. */
  protected readonly suspendedByTrial = computed(
    () => this.detail().user.status === 'suspended' && this.trialState() === 'expired',
  );

  protected readonly trialDescriptionKey = computed(() => {
    switch (this.trialState()) {
      case 'none':
        return 'admin.detail.trialNoneDesc';
      case 'active':
        return 'admin.detail.trialActiveDesc';
      case 'expired':
        return this.suspendedByTrial()
          ? 'admin.detail.trialSuspendedDesc'
          : 'admin.detail.trialExpiredDesc';
    }
  });

  protected readonly trialEndLabel = computed(() => {
    const endsAt = this.detail().limits.trialEndsAt;
    return endsAt === null ? '' : formatLongDate(endsAt, this.language.lang());
  });

  protected readonly trialActionKey = computed(() => trialActionKeys[this.trialState()]);

  protected readonly trialDaysValid = computed(() => {
    const days = this.trialDays();
    return days !== null && Number.isInteger(days) && days >= 1 && days <= maxTrialDays;
  });

  protected readonly maxFeedsValid = computed(() => {
    if (this.maxFeedsUnparseable()) return false;
    const limit = this.maxFeeds();
    return limit === null || (Number.isInteger(limit) && limit >= 1);
  });

  protected readTrialDays(event: Event): void {
    this.trialDays.set(this.readNumber(event));
  }

  protected readMaxFeeds(event: Event): void {
    this.maxFeedsUnparseable.set((event.target as HTMLInputElement).validity.badInput);
    this.maxFeeds.set(this.readNumber(event));
  }

  protected startTrial(): void {
    const days = this.trialDays();
    if (days === null || !this.trialDaysValid()) return;
    this.trialStarted.emit(days);
  }

  protected saveLimit(): void {
    if (!this.maxFeedsValid()) return;
    this.limitSaved.emit(this.maxFeeds());
  }

  private readNumber(event: Event): number | null {
    const value = (event.target as HTMLInputElement).valueAsNumber;
    return Number.isNaN(value) ? null : value;
  }
}
