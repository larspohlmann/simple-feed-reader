import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { AuthService } from '../../core/auth/auth.service';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { DigestService } from '../../core/preferences/digest.service';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';

/** The 24 send-hour choices, each labelled as a zero-padded 24-hour clock time
 *  (e.g. "08:00") so the option reads unambiguously as a time of day rather than
 *  a bare number (#636). The value stays the plain hour the backend expects. */
const SEND_HOURS: readonly { value: number; label: string }[] = Array.from(
  { length: 24 },
  (_unused, hour) => ({ value: hour, label: `${String(hour).padStart(2, '0')}:00` }),
);

/** ISO-8601 weekday numbering (1=Mon … 7=Sun), matching `DigestSettings::getWeekday()`
 *  on the backend -- see `backend/src/Entity/DigestSettings.php`. */
const WEEKDAYS: readonly { value: number; labelKey: string }[] = [
  { value: 1, labelKey: 'settings.emailDigest.weekdayMonday' },
  { value: 2, labelKey: 'settings.emailDigest.weekdayTuesday' },
  { value: 3, labelKey: 'settings.emailDigest.weekdayWednesday' },
  { value: 4, labelKey: 'settings.emailDigest.weekdayThursday' },
  { value: 5, labelKey: 'settings.emailDigest.weekdayFriday' },
  { value: 6, labelKey: 'settings.emailDigest.weekdaySaturday' },
  { value: 7, labelKey: 'settings.emailDigest.weekdaySunday' },
];

/** When the digest goes out. Whether this instance can send mail and the address
 *  is verified cannot be fixed from a row, so those states say so instead. */
@Component({
  selector: 'app-digest-schedule',
  imports: [
    ButtonComponent,
    IconComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  templateUrl: './digest-schedule.component.html',
  styleUrl: './digest-schedule.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DigestScheduleComponent {
  private readonly auth = inject(AuthService);
  readonly digest = inject(DigestService);
  readonly state = inject(DigestAvailabilityService).state;

  readonly hours = SEND_HOURS;
  readonly weekdays = WEEKDAYS;

  /** True while a resend request is in flight, so the button can show its
   *  loading state and the user cannot fire a second request by clicking again. */
  readonly resending = signal(false);

  readonly controlsDisabled = computed(() => this.state() !== 'ready');

  resend(): void {
    this.resending.set(true);
    this.auth.resendVerification().subscribe({
      next: () => this.resending.set(false),
      error: () => this.resending.set(false),
    });
  }

  onCadence(event: Event): void {
    const cadence = (event.target as HTMLSelectElement).value as 'daily' | 'weekly';
    this.digest.setCadence(cadence);
  }

  onSendHour(event: Event): void {
    this.digest.setSendHour(+(event.target as HTMLSelectElement).value);
  }

  onWeekday(event: Event): void {
    this.digest.setWeekday(+(event.target as HTMLSelectElement).value);
  }

  onFormat(event: Event): void {
    const format = (event.target as HTMLSelectElement).value as 'html' | 'text';
    this.digest.setFormat(format);
  }
}
