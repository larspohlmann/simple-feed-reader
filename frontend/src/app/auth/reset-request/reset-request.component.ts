import { Component, ElementRef, inject, signal, ChangeDetectionStrategy } from '@angular/core';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { firstValueFrom } from 'rxjs';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { AuthApi } from '../auth-api';
import { AltchaService } from '../altcha.service';
import { adoptAutofilledValues } from '../autofill';
import { solveAltcha } from '../altcha';
import { AuthShellComponent } from '../auth-shell/auth-shell.component';
import { ButtonComponent } from '../../shared/button/button.component';
import { FormErrorComponent } from '../../shared/form-error/form-error.component';
import { FieldComponent } from '../../shared/field/field.component';
import { SetupService } from '../../core/setup/setup.service';

@Component({
  selector: 'app-reset-request',
  imports: [
    ReactiveFormsModule,
    RouterLink,
    TranslocoPipe,
    AuthShellComponent,
    ButtonComponent,
    FormErrorComponent,
    FieldComponent,
  ],
  templateUrl: './reset-request.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './reset-request.component.scss',
})
export class ResetRequestComponent {
  private readonly fb = inject(NonNullableFormBuilder);
  private readonly authApi = inject(AuthApi);
  private readonly altcha = inject(AltchaService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly i18n = inject(TranslocoService);
  private readonly setup = inject(SetupService);

  readonly form = this.fb.group({ email: ['', [Validators.required, Validators.email]] });
  readonly loading = signal(false);
  readonly done = signal(false);
  readonly mailEnabled = this.setup.mailEnabled;
  /** Only ever holds a client-side validation message. The request itself stays
   *  deliberately neutral -- see the catch below -- so nothing here can leak
   *  whether an address exists. */
  readonly error = signal<string | null>(null);

  async submit(): Promise<void> {
    if (this.loading()) return;
    adoptAutofilledValues(this.host.nativeElement, this.form);
    // Never return in silence: an unexplained no-op reads as a broken button.
    if (this.form.invalid) {
      this.form.markAllAsTouched();
      this.error.set(this.i18n.translate('auth.reset.requestInvalidInput'));
      return;
    }
    this.error.set(null);
    this.loading.set(true);
    try {
      const challenge = await firstValueFrom(this.altcha.challenge());
      const solution = await solveAltcha(challenge);
      await firstValueFrom(
        this.authApi.requestPasswordReset(this.form.getRawValue().email, solution),
      );
    } catch {
      // Neutral by design: never reveal whether the address exists or the call failed.
    } finally {
      this.done.set(true);
      this.loading.set(false);
    }
  }
}
