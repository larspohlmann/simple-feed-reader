import { Component, ElementRef, inject, signal, ChangeDetectionStrategy } from '@angular/core';
import { HttpErrorResponse } from '@angular/common/http';
import { NonNullableFormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { Router } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { AuthService } from '../core/auth/auth.service';
import { TokenStore } from '../core/auth/token.store';
import { parseProblem } from '../core/problem';
import { adoptAutofilledValues } from '../auth/autofill';
import { AuthShellComponent } from '../auth/auth-shell/auth-shell.component';
import { ButtonComponent } from '../shared/button/button.component';
import { FormErrorComponent } from '../shared/form-error/form-error.component';
import { FieldComponent } from '../shared/field/field.component';
import { PasswordInputComponent } from '../shared/password-input/password-input.component';
import { SetupApi } from '../core/setup/setup-api';
import { SetupService } from '../core/setup/setup.service';

@Component({
  selector: 'app-setup',
  imports: [
    ReactiveFormsModule,
    TranslocoPipe,
    AuthShellComponent,
    ButtonComponent,
    FormErrorComponent,
    FieldComponent,
    PasswordInputComponent,
  ],
  templateUrl: './setup.component.html',
  changeDetection: ChangeDetectionStrategy.Eager,
  styleUrl: './setup.component.scss',
})
export class SetupComponent {
  private readonly fb = inject(NonNullableFormBuilder);
  private readonly api = inject(SetupApi);
  private readonly setup = inject(SetupService);
  private readonly auth = inject(AuthService);
  private readonly tokens = inject(TokenStore);
  private readonly router = inject(Router);
  private readonly i18n = inject(TranslocoService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);

  readonly form = this.fb.group({
    email: ['', [Validators.required, Validators.email]],
    password: ['', [Validators.required, Validators.minLength(12)]],
    secret: ['', [Validators.required]],
  });
  readonly loading = signal(false);
  readonly error = signal<string | null>(null);

  submit(): void {
    if (this.loading()) return;
    adoptAutofilledValues(this.host.nativeElement, this.form);

    if (this.form.invalid) {
      this.error.set(this.i18n.translate('setup.invalidInput'));
      return;
    }
    this.loading.set(true);
    this.error.set(null);
    const { email, password, secret } = this.form.getRawValue();
    this.api.createAdmin(email, password, secret).subscribe({
      next: (response) => {
        this.tokens.set(response.token);
        this.setup.markComplete();
        this.auth.loadMe().subscribe({
          next: () => void this.router.navigate(['/']),
          error: () => void this.router.navigate(['/']),
        });
      },
      error: (error: HttpErrorResponse) => {
        this.error.set(parseProblem(error).detail ?? this.i18n.translate('setup.failed'));
        this.loading.set(false);
      },
    });
  }
}
