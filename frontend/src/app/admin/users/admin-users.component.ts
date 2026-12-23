import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { Problem, parseProblem } from '../../core/problem';
import { AuthService } from '../../core/auth/auth.service';
import { LanguageService } from '../../core/i18n/language.service';
import { pluralKey } from '../../core/i18n/plural-key';
import { formatLongDate, trialExpired } from '../../reader/format';
import { AvatarComponent } from '../../shared/avatar/avatar.component';
import { ButtonComponent } from '../../shared/button/button.component';
import { gravatarUrlFor } from '../../shared/user-avatar/gravatar';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { PillDirective } from '../../shared/pill/pill.directive';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { SkeletonComponent } from '../../shared/skeleton/skeleton.component';
import { ConfirmData } from '../../shared/confirm-dialog/confirm-dialog.component';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { AdminApi } from '../admin-api';
import { AdminAction, AdminUserDto, AdminUserStatus } from '../admin.models';
import { pickUserStatusTone } from './user-status-tone';

const GRAVATAR_SIZE = 64;

@Component({
  selector: 'app-admin-users',
  imports: [
    AvatarComponent,
    ButtonComponent,
    ErrorBannerComponent,
    SettingsGroupComponent,
    SettingsStackComponent,
    SkeletonComponent,
    TranslocoPipe,
    IconComponent,
    PillDirective,
    RouterLink,
  ],
  templateUrl: './admin-users.component.html',
  styleUrl: './admin-users.component.scss',
})
export class AdminUsersComponent implements OnInit {
  private readonly api = inject(AdminApi);
  private readonly auth = inject(AuthService);
  private readonly confirm = inject(ConfirmService);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);

  // The label for each entry comes from the `admin.status.<key>` translation key
  // ('all' for the no-filter option).
  readonly filters: readonly (AdminUserStatus | null)[] = [
    null,
    'pending_approval',
    'pending_verification',
    'active',
    'rejected',
    'suspended',
  ];

  readonly users = signal<AdminUserDto[]>([]);
  readonly loading = signal(false);
  readonly error = signal<Problem | null>(null);
  // A failed row action (e.g. a race with another admin) is shown inline without
  // wiping the loaded list — unlike a list-load error, which legitimately has no
  // rows to show.
  readonly actionError = signal<Problem | null>(null);
  readonly filter = signal<AdminUserStatus | null>(null);
  private readonly loaded = signal(false);
  readonly countsShown = computed(() => this.loaded() && this.error() === null);

  protected readonly pluralKey = pluralKey;
  protected readonly pickStatusTone = pickUserStatusTone;

  private readonly gravatarUrls = signal<ReadonlyMap<number, string | null>>(new Map());

  private readonly selfId = computed(() => this.auth.user()?.id ?? -1);

  readonly visibleUsers = computed(() => {
    const status = this.filter();
    const users = this.users();
    if (status !== null) return users.filter((user) => user.status === status);
    return [
      ...users.filter((user) => this.isPending(user)),
      ...users.filter((user) => !this.isPending(user)),
    ];
  });

  readonly counts = computed(() => {
    const counts: Record<AdminUserStatus | 'all', number> = {
      all: 0,
      pending_approval: 0,
      pending_verification: 0,
      active: 0,
      rejected: 0,
      suspended: 0,
    };
    for (const user of this.users()) {
      counts.all++;
      counts[user.status]++;
    }
    return counts;
  });

  ngOnInit(): void {
    this.load();
  }

  setFilter(status: AdminUserStatus | null): void {
    this.filter.set(status);
  }

  load(): void {
    this.loading.set(true);
    this.error.set(null);
    this.actionError.set(null);
    this.api.listUsers().subscribe({
      next: (response) => {
        this.users.set(response.users);
        this.loaded.set(true);
        this.loading.set(false);
        void this.resolveGravatars(response.users);
      },
      error: (error: HttpErrorResponse) => {
        this.error.set(parseProblem(error));
        this.loading.set(false);
      },
    });
  }

  act(user: AdminUserDto, action: AdminAction): void {
    this.actionError.set(null);
    this.api.act(user.id, action).subscribe({
      next: () => this.load(),
      error: (error: HttpErrorResponse) => this.actionError.set(parseProblem(error)),
    });
  }

  isSelf(user: AdminUserDto): boolean {
    return user.id === this.selfId();
  }

  // The UI language, not `LOCALE_ID`, picks the format: Transloco switches it at runtime.
  lastLoginLabel(user: AdminUserDto): string {
    if (user.lastLoginAt === null) return this.i18n.translate('admin.neverSignedIn');
    return this.i18n.translate('admin.lastLoginOn', {
      date: formatLongDate(user.lastLoginAt, this.language.lang()),
    });
  }

  /** The link's visible text stays the email address; the accessible name adds
   *  what activating it does, since the persistent chevron affordance is
   *  decorative-only (icons render `aria-hidden`). */
  emailLinkLabel(user: AdminUserDto): string {
    return `${user.email} — ${this.i18n.translate('admin.openDetail')}`;
  }

  /** True when the account's trial end date is in the past — the account is
   *  (or will be, on its next request) suspended by the trial. */
  trialExpired(user: AdminUserDto): boolean {
    return trialExpired(user.trialEndsAt);
  }

  isPending(user: AdminUserDto): boolean {
    return user.status === 'pending_approval' || user.status === 'pending_verification';
  }

  canReject(user: AdminUserDto): boolean {
    return this.isPending(user) && !this.isSelf(user);
  }

  signedUpLabel(user: AdminUserDto): string {
    return formatLongDate(user.createdAt, this.language.lang());
  }

  gravatarUrl(user: AdminUserDto): string | null {
    return this.gravatarUrls().get(user.id) ?? null;
  }

  private async resolveGravatars(users: readonly AdminUserDto[]): Promise<void> {
    const urls = await Promise.all(
      users.map(
        async (user) => [user.id, await gravatarUrlFor(user.email, GRAVATAR_SIZE)] as const,
      ),
    );
    if (this.users() === users) this.gravatarUrls.set(new Map(urls));
  }

  avatarName(user: AdminUserDto): string {
    return user.email
      .split('@')[0]
      .split(/[._+-]+/)
      .filter((part) => part !== '')
      .join(' ');
  }

  confirmThenReject(user: AdminUserDto): void {
    const data: ConfirmData = {
      title: this.i18n.translate('admin.confirm.rejectTitle'),
      message: this.i18n.translate('admin.confirm.rejectMessage', { email: user.email }),
      confirmLabel: this.i18n.translate('admin.reject'),
      danger: true,
    };
    this.confirm.confirmThen(data, () => this.act(user, 'reject'));
  }
}
