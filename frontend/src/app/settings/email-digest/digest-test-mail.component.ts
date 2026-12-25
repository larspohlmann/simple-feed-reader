import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { DigestService } from '../../core/preferences/digest.service';
import { DigestTestMailResult } from '../../core/preferences/digest-writer';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';

const DEFAULT_TEST_MAIL_DAYS = 7;
/** The look-back window the backend accepts, mirroring `SendTestDigestRequest`'s
 *  `Assert\Range` (#636). The form shows this range and blocks a send outside it,
 *  so the server's 422 is never the way the user learns the limit. */
const MIN_TEST_MAIL_DAYS = 1;
const MAX_TEST_MAIL_DAYS = 30;

/** How an inline feedback line reads: neutral info, a positive confirmation, or
 *  an error. Drives both the colour and the icon so a failure never shows in the
 *  neutral/positive styling (#636). */
type FeedbackSeverity = 'info' | 'success' | 'error';

interface TestMailFeedback {
  readonly key: string;
  readonly severity: FeedbackSeverity;
  readonly icon: string;
}

/** Maps a test-mail result to the message, severity and icon that report it. */
const TEST_MAIL_FEEDBACK: Record<DigestTestMailResult, TestMailFeedback> = {
  sent: { key: 'settings.emailDigest.testMailSent', severity: 'success', icon: 'check_circle' },
  empty: { key: 'settings.emailDigest.testMailEmpty', severity: 'info', icon: 'info' },
  rateLimited: {
    key: 'settings.emailDigest.testMailRateLimited',
    severity: 'error',
    icon: 'error',
  },
  failed: { key: 'settings.emailDigest.testMailFailed', severity: 'error', icon: 'error' },
};

/** Sends a digest now, over a window of past days (#636). */
@Component({
  selector: 'app-digest-test-mail',
  imports: [
    ButtonComponent,
    IconComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    TranslocoPipe,
  ],
  templateUrl: './digest-test-mail.component.html',
  styleUrl: './digest-test-mail.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class DigestTestMailComponent {
  private readonly digest = inject(DigestService);

  /** A test digest with nothing included could only come back empty. */
  readonly nothingIncluded = input.required<boolean>();
  /** Until every list has arrived the note would be a guess; a failed one must not block the send. */
  readonly sourcesLoaded = input.required<boolean>();

  readonly minTestMailDays = MIN_TEST_MAIL_DAYS;
  readonly maxTestMailDays = MAX_TEST_MAIL_DAYS;

  readonly testMailDays = signal(DEFAULT_TEST_MAIL_DAYS);
  readonly sendingTestMail = signal(false);
  readonly testMailResult = signal<DigestTestMailResult | null>(null);

  /** True when the day count is outside the accepted range, so the form can show
   *  the reason and block the send before it reaches the backend's 422. */
  readonly testMailDaysInvalid = computed(() => {
    const days = this.testMailDays();
    return !Number.isInteger(days) || days < MIN_TEST_MAIL_DAYS || days > MAX_TEST_MAIL_DAYS;
  });

  readonly testMailFeedback = computed<TestMailFeedback | null>(() => {
    const result = this.testMailResult();
    return result === null ? null : TEST_MAIL_FEEDBACK[result];
  });

  onTestMailDays(event: Event): void {
    this.testMailDays.set(Math.round(+(event.target as HTMLInputElement).value));
  }

  /** `DigestWriter.sendTest()` never errors, but a stubbed caller in a test
   *  or a future writer might -- the `error` handler keeps that from wedging
   *  the button in its loading state. */
  sendTestMail(): void {
    this.sendingTestMail.set(true);
    this.testMailResult.set(null);
    this.digest.sendTest(this.testMailDays()).subscribe({
      next: (result) => {
        this.sendingTestMail.set(false);
        this.testMailResult.set(result);
      },
      error: () => {
        this.sendingTestMail.set(false);
        this.testMailResult.set('failed');
      },
    });
  }
}
