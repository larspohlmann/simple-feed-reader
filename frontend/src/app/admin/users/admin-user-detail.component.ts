import { HttpErrorResponse } from '@angular/common/http';
import { Component, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Observable } from 'rxjs';
import { Problem, parseProblem } from '../../core/problem';
import { AuthService } from '../../core/auth/auth.service';
import { LanguageService } from '../../core/i18n/language.service';
import { formatDateOr, formatLongDate } from '../../reader/format';
import { ConfirmData } from '../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { ButtonComponent } from '../../shared/button/button.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { SkeletonComponent } from '../../shared/skeleton/skeleton.component';
import { AdminApi } from '../admin-api';
import { AdminAction, AdminUserDetailDto } from '../admin.models';
import { AdminUserHeaderComponent } from './admin-user-header.component';
import { AdminUserLimitsComponent } from './admin-user-limits.component';

@Component({
  selector: 'app-admin-user-detail',
  imports: [
    AdminUserHeaderComponent,
    AdminUserLimitsComponent,
    ButtonComponent,
    ErrorBannerComponent,
    IconComponent,
    RouterLink,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    SkeletonComponent,
    TranslocoPipe,
  ],
  templateUrl: './admin-user-detail.component.html',
  styleUrl: './admin-user-detail.component.scss',
})
export class AdminUserDetailComponent {
  private readonly api = inject(AdminApi);
  private readonly auth = inject(AuthService);
  private readonly confirm = inject(ConfirmService);
  private readonly i18n = inject(TranslocoService);
  private readonly route = inject(ActivatedRoute);
  private readonly router = inject(Router);
  private readonly language = inject(LanguageService);

  readonly detail = signal<AdminUserDetailDto | null>(null);
  readonly loading = signal(true);
  readonly error = signal<Problem | null>(null);
  // A failed action (e.g. a race with another admin) is shown inline without
  // wiping the loaded detail — unlike a load error, which has nothing to show.
  readonly actionError = signal<Problem | null>(null);

  private id = 0;

  constructor() {
    this.route.paramMap.pipe(takeUntilDestroyed()).subscribe((params) => {
      this.id = Number(params.get('id'));
      this.load();
    });
  }

  load(): void {
    this.loading.set(true);
    this.error.set(null);
    this.actionError.set(null);
    this.api.userDetail(this.id).subscribe({
      next: (detail) => {
        this.detail.set(detail);
        this.loading.set(false);
      },
      error: (failure: HttpErrorResponse) => {
        this.error.set(parseProblem(failure));
        this.loading.set(false);
      },
    });
  }

  protected readonly isSelf = computed(() => this.detail()?.user.id === this.auth.user()?.id);

  canApprove(): boolean {
    const status = this.detail()?.user.status;
    return status !== undefined && status !== 'active';
  }

  canReject(): boolean {
    const status = this.detail()?.user.status;
    return !this.isSelf() && (status === 'pending_approval' || status === 'pending_verification');
  }

  canSuspend(): boolean {
    return !this.isSelf() && this.detail()?.user.status === 'active';
  }

  act(action: AdminAction): void {
    this.reloadAfter(this.api.act(this.id, action));
  }

  /** Destructive action: two-step treatment (danger-outline initiator, then
   *  filled-danger confirm). Mirrors AdminUsersComponent.confirmThenAct. */
  confirmThenAct(action: 'reject' | 'suspend'): void {
    const email = this.detail()?.user.email ?? '';
    const data: ConfirmData = {
      title: this.i18n.translate(`admin.confirm.${action}Title`),
      message: this.i18n.translate(`admin.confirm.${action}Message`, { email }),
      confirmLabel: this.i18n.translate(`admin.${action}`),
      danger: true,
    };
    this.confirm.confirmThen(data, () => this.act(action));
  }

  /** Deletion is irreversible and takes the account's content with it, so the
   *  confirm only enables once the admin types the target's email address. */
  confirmThenDelete(): void {
    const email = this.detail()?.user.email ?? '';
    const data: ConfirmData = {
      title: this.i18n.translate('admin.confirm.deleteTitle'),
      message: this.i18n.translate('admin.confirm.deleteMessage', { email }),
      confirmLabel: this.i18n.translate('admin.delete'),
      danger: true,
      requireText: email,
    };
    this.confirm.confirmThen(data, () => this.deleteAccount());
  }

  startTrial(days: number): void {
    this.reloadAfter(this.api.startTrial(this.id, days));
  }

  clearTrial(): void {
    this.reloadAfter(this.api.clearTrial(this.id));
  }

  saveMaxFeeds(limit: number | null): void {
    this.reloadAfter(this.api.setSubscriptionLimit(this.id, limit));
  }

  /** The active UI language drives the date format (via Intl), not
   *  `LOCALE_ID` — Transloco switches language at runtime, and a static
   *  `LOCALE_ID` (which `DatePipe` reads) can't follow that. */
  formatDate(iso: string): string {
    return formatLongDate(iso, this.language.lang());
  }

  approvedLabel(iso: string | null): string {
    return this.formatDateOrNever(iso, 'admin.detail.neverApproved');
  }

  loginLabel(iso: string | null): string {
    return this.formatDateOrNever(iso, 'admin.neverLoggedIn');
  }

  lastRefreshLabel(iso: string | null): string {
    return this.formatDateOrNever(iso, 'admin.detail.neverRefreshed');
  }

  private formatDateOrNever(iso: string | null, neverKey: string): string {
    return formatDateOr(iso, this.language.lang(), this.i18n.translate(neverKey));
  }

  private deleteAccount(): void {
    this.actionError.set(null);
    this.api.deleteUser(this.id).subscribe({
      next: () => void this.router.navigate(['/settings/admin/users']),
      error: (failure: HttpErrorResponse) => this.actionError.set(parseProblem(failure)),
    });
  }

  private reloadAfter(request: Observable<unknown>): void {
    this.actionError.set(null);
    request.subscribe({
      next: () => this.load(),
      error: (failure: HttpErrorResponse) => this.actionError.set(parseProblem(failure)),
    });
  }
}
