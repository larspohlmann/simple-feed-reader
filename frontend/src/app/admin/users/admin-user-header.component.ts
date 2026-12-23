import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { LanguageService } from '../../core/i18n/language.service';
import { relativeTime } from '../../reader/format';
import { AvatarComponent } from '../../shared/avatar/avatar.component';
import { PillDirective } from '../../shared/pill/pill.directive';
import { AdminUserDetailDto } from '../admin.models';
import { pickUserStatusTone } from './user-status-tone';

@Component({
  selector: 'app-admin-user-header',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [AvatarComponent, PillDirective, TranslocoPipe],
  templateUrl: './admin-user-header.component.html',
  styleUrl: './admin-user-header.component.scss',
})
export class AdminUserHeaderComponent {
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);

  readonly detail = input.required<AdminUserDetailDto>();

  protected readonly statusTone = computed(() => pickUserStatusTone(this.detail().user.status));

  protected readonly roleLabel = computed(() =>
    this.i18n.translate(
      this.detail().user.roles.includes('ROLE_ADMIN')
        ? 'admin.detail.roleAdmin'
        : 'admin.detail.roleUser',
    ),
  );

  protected readonly languageName = computed(() => {
    const locale = this.detail().user.locale;
    try {
      const names = new Intl.DisplayNames([this.language.lang()], { type: 'language' });
      return names.of(locale) ?? locale;
    } catch {
      return locale;
    }
  });

  protected readonly joinedLabel = computed(() =>
    this.i18n.translate('admin.detail.joined', {
      age: relativeTime(this.detail().user.createdAt, this.language.lang()),
    }),
  );

  protected readonly meterShare = computed(() => {
    const { feedsCount, feedsLimit } = this.detail().footprint;
    if (feedsLimit <= 0) return 100;
    return Math.min((feedsCount * 100) / feedsLimit, 100);
  });

  protected readonly lastLoginLabel = computed(() =>
    this.relativeOrNever(this.detail().user.lastLoginAt, 'admin.neverLoggedIn'),
  );

  protected readonly lastRefreshLabel = computed(() =>
    this.relativeOrNever(this.detail().footprint.lastRefreshAt, 'admin.detail.neverRefreshed'),
  );

  private relativeOrNever(iso: string | null, neverKey: string): string {
    return iso ? relativeTime(iso, this.language.lang()) : this.i18n.translate(neverKey);
  }
}
