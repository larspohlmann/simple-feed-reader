import { ChangeDetectionStrategy, Component, computed, inject, signal } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { formatLongDate, relativeTime } from '../../reader/format';
import { SocialFeedsPicker } from '../../reader/feeds/social-picker/social-feeds-picker.service';
import { ButtonComponent } from '../../shared/button/button.component';
import { ConfirmService } from '../../shared/confirm-dialog/confirm.service';
import { LanguageService } from '../../core/i18n/language.service';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { inputValue } from '../../shared/input-value';
import { PasswordInputComponent } from '../../shared/password-input/password-input.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { CONFIRMATION_DURATION_MS, ToastService } from '../../shared/toast/toast.service';
import { SocialNetworkName } from '../../core/social-network';
import { SocialAccount, SocialAccountsService, SyncChange } from './social-accounts.service';
import { PillDirective } from '../../shared/pill/pill.directive';

interface ReconnectDraft {
  readonly secret: string;
  readonly totp: string;
}

interface LemmyDraft {
  readonly instance: string;
  readonly username: string;
  readonly password: string;
  readonly totp: string;
}

const EMPTY_LEMMY_DRAFT: LemmyDraft = { instance: '', username: '', password: '', totp: '' };
const EMPTY_RECONNECT_DRAFT: ReconnectDraft = { secret: '', totp: '' };

@Component({
  selector: 'app-social-section',
  imports: [
    ButtonComponent,
    ErrorBannerComponent,
    IconComponent,
    NgTemplateOutlet,
    PasswordInputComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    PillDirective,
    TranslocoPipe,
  ],
  providers: [SocialAccountsService],
  templateUrl: './social-section.component.html',
  styleUrl: './social-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SocialSectionComponent {
  protected readonly svc = inject(SocialAccountsService);
  private readonly confirm = inject(ConfirmService);
  private readonly picker = inject(SocialFeedsPicker);
  private readonly toast = inject(ToastService);
  private readonly i18n = inject(TranslocoService);
  private readonly language = inject(LanguageService);

  protected readonly blueskyAccounts = this.accountsOf('bluesky');
  protected readonly mastodonAccounts = this.accountsOf('mastodon');
  protected readonly lemmyAccounts = this.accountsOf('lemmy');

  protected readonly blueskyFormOpen = signal(false);
  protected readonly mastodonFormOpen = signal(false);
  protected readonly blueskyHandle = signal('');
  protected readonly blueskyPassword = signal('');
  protected readonly mastodonInstance = signal('');
  protected readonly mastodonToken = signal('');
  protected readonly mastodonHost = computed(() => typedInstanceHost(this.mastodonInstance()));
  protected readonly lemmyFormOpen = signal(false);
  protected readonly lemmyDraft = signal<LemmyDraft>(EMPTY_LEMMY_DRAFT);
  protected readonly reconnectDrafts = signal<Readonly<Record<number, ReconnectDraft>>>({});
  protected readonly inputValue = inputValue;

  constructor() {
    this.svc.load();
  }

  protected reconnectTitleKey(account: SocialAccount): string {
    return RECONNECT_TITLE_KEYS[account.network];
  }

  protected describeSince(account: SocialAccount): string {
    const date = formatLongDate(account.connectedAt, this.language.lang());
    return this.i18n.translate('settings.social.connectedSince', { date });
  }

  protected describeImportSource(account: SocialAccount): string {
    const network = this.i18n.translate(`settings.social.${account.network}`);
    if (account.status === 'connected') return network;
    return `${network} · ${this.i18n.translate('settings.social.needsReconnect')}`;
  }

  protected describeSync(account: SocialAccount): string {
    const { checkedAt, skipped } = account.sync;
    if (checkedAt === null) return this.i18n.translate('settings.social.syncNever');
    const when = relativeTime(checkedAt, this.language.lang());
    if (skipped === null) return this.i18n.translate('settings.social.syncChecked', { when });
    const network = this.i18n.translate(`settings.social.${account.network}`);
    return this.i18n.translate(`settings.social.syncSkipped.${skipped}`, { when, network });
  }

  protected describeChange(change: SyncChange): string {
    return this.i18n.translate(`settings.social.syncChange.${change.reason}`, {
      name: change.name,
    });
  }

  protected reconnectDraft(id: number): ReconnectDraft {
    return this.reconnectDrafts()[id] ?? EMPTY_RECONNECT_DRAFT;
  }

  protected setReconnectSecret(id: number, secret: string): void {
    this.reconnectDrafts.update((current) => ({
      ...current,
      [id]: { ...this.reconnectDraft(id), secret },
    }));
  }

  protected setReconnectTotp(id: number, totp: string): void {
    this.reconnectDrafts.update((current) => ({
      ...current,
      [id]: { ...this.reconnectDraft(id), totp },
    }));
  }

  private forgetReconnectDraft(id: number): void {
    this.reconnectDrafts.update((current) =>
      Object.fromEntries(Object.entries(current).filter(([key]) => Number(key) !== id)),
    );
  }

  protected connectBluesky(): void {
    this.svc.connectBluesky(this.blueskyHandle(), this.blueskyPassword()).subscribe({
      next: () => {
        this.resetBlueskyForm();
        this.announceConnected();
      },
      error: () => undefined,
    });
  }

  protected connectMastodon(): void {
    this.svc.connectMastodon(this.mastodonInstance(), this.mastodonToken()).subscribe({
      next: () => {
        this.resetMastodonForm();
        this.announceConnected();
      },
      error: () => undefined,
    });
  }

  protected connectLemmy(): void {
    const { instance, username, password, totp: rawTotp } = this.lemmyDraft();
    const totp = rawTotp.trim();
    this.svc
      .connectLemmy({
        instanceUrl: instance,
        username,
        password,
        totpToken: totp === '' ? null : totp,
      })
      .subscribe({
        next: () => {
          this.resetLemmyForm();
          this.announceConnected();
        },
        error: () => undefined,
      });
  }

  protected resetBlueskyForm(): void {
    this.blueskyHandle.set('');
    this.blueskyPassword.set('');
    this.blueskyFormOpen.set(false);
  }

  protected resetMastodonForm(): void {
    this.mastodonInstance.set('');
    this.mastodonToken.set('');
    this.mastodonFormOpen.set(false);
  }

  protected setLemmyField(field: keyof LemmyDraft, value: string): void {
    this.lemmyDraft.update((draft) => ({ ...draft, [field]: value }));
  }

  protected resetLemmyForm(): void {
    this.lemmyDraft.set(EMPTY_LEMMY_DRAFT);
    this.lemmyFormOpen.set(false);
  }

  protected reconnect(account: SocialAccount): void {
    const { secret, totp } = this.reconnectDraft(account.id);
    this.svc.reconnect(account.id, secret, totp.trim() === '' ? null : totp.trim()).subscribe({
      next: () => {
        this.forgetReconnectDraft(account.id);
        this.announceConnected();
      },
      error: () => undefined,
    });
  }

  protected openImport(account: SocialAccount): void {
    this.picker.open(account).subscribe(() => this.svc.load());
  }

  protected makeDefault(account: SocialAccount): void {
    this.svc.makeDefault(account.id);
  }

  protected disconnect(account: SocialAccount): void {
    this.confirm.confirmThen(
      {
        title: this.i18n.translate('settings.social.disconnectTitle', { handle: account.handle }),
        message: this.i18n.translate('settings.social.disconnectMessage', {
          network: this.i18n.translate(`settings.social.${account.network}`),
        }),
        confirmLabel: this.i18n.translate('settings.social.disconnect'),
        danger: true,
      },
      () => {
        this.svc.disconnect(account.id);
        this.forgetReconnectDraft(account.id);
      },
    );
  }

  private accountsOf(network: SocialNetworkName) {
    return computed(() =>
      (this.svc.accounts() ?? []).filter((account) => account.network === network),
    );
  }

  private announceConnected(): void {
    this.toast.show({
      message: this.i18n.translate('settings.social.connected'),
      durationMs: CONFIRMATION_DURATION_MS,
    });
  }
}

const RECONNECT_TITLE_KEYS: Record<SocialNetworkName, string> = {
  bluesky: 'settings.social.appPassword',
  mastodon: 'settings.social.accessToken',
  lemmy: 'settings.social.lemmyPassword',
};

function typedInstanceHost(instance: string): string | null {
  const typed = instance.trim();
  if (typed === '') return null;
  try {
    const { host, hostname } = new URL(typed.includes('://') ? typed : `https://${typed}`);
    return hostname.includes('.') ? host : null;
  } catch {
    return null;
  }
}
