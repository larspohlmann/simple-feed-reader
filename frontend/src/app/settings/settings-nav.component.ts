import {
  ChangeDetectionStrategy,
  Component,
  computed,
  effect,
  inject,
  input,
  untracked,
} from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { toSignal } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router, RouterLink, RouterLinkActive } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { filter, map } from 'rxjs';
import { AuthService } from '../core/auth/auth.service';
import { PersistedToggle } from '../core/preferences/persisted-toggle';
import { VersionService } from '../core/version.service';
import { SubscriptionsStore } from '../reader/state/subscriptions.store';
import { IconComponent } from '../shared/icon/icon.component';
import { MailHealthStore } from './admin/mail/mail-health.store';
import { SettingsNavExpansion } from './settings-nav-expansion';
import {
  COLLAPSIBLE_SETTINGS_GROUPS,
  CollapsibleSettingsGroup,
  SETTINGS_SECTIONS,
  SettingsSection,
  SettingsSectionPath,
  findSectionForUrl,
} from './settings-sections';

type NavBadge =
  | { readonly kind: 'count'; readonly count: number; readonly labelKey: string }
  | { readonly kind: 'update'; readonly version: string };

interface NavGroup {
  readonly id: CollapsibleSettingsGroup;
  readonly labelKey: string;
  readonly sections: readonly SettingsSection[];
  readonly toggle: PersistedToggle;
  readonly badges: readonly NavBadge[];
}

/** The settings navigation, rendered from SETTINGS_SECTIONS in one of two
 *  framings: `rail` (persistent desktop column) or `hub` (the full-page list
 *  that IS the mobile /settings route). Same data, same markup — the variant
 *  class picks the styling. */
@Component({
  selector: 'app-settings-nav',
  imports: [NgTemplateOutlet, RouterLink, RouterLinkActive, TranslocoPipe, IconComponent],
  templateUrl: './settings-nav.component.html',
  styleUrl: './settings-nav.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SettingsNavComponent {
  readonly variant = input.required<'rail' | 'hub'>();
  private readonly auth = inject(AuthService);
  private readonly mailHealth = inject(MailHealthStore);
  private readonly unhealthyCount = inject(SubscriptionsStore).unhealthyCount;
  private readonly mailFailureCount = this.mailHealth.failureCount;
  private readonly versions = inject(VersionService);
  private readonly updateAvailable = this.versions.updateAvailable;
  private readonly latestVersion = computed(() => this.versions.latest()?.version ?? '');

  private readonly expansion = inject(SettingsNavExpansion);
  private readonly router = inject(Router);

  private readonly url = toSignal(
    this.router.events.pipe(
      filter((event): event is NavigationEnd => event instanceof NavigationEnd),
      map((event) => event.urlAfterRedirects),
    ),
    { initialValue: this.router.url },
  );

  readonly badges = computed<ReadonlyMap<SettingsSectionPath, NavBadge>>(() => {
    const badges = new Map<SettingsSectionPath, NavBadge>();
    if (this.unhealthyCount()) {
      badges.set('organise', {
        kind: 'count',
        count: this.unhealthyCount(),
        labelKey: 'settings.health.badgeLabel',
      });
    }
    if (this.mailFailureCount()) {
      badges.set('admin/mail', {
        kind: 'count',
        count: this.mailFailureCount(),
        labelKey: 'settings.mail.health.badgeLabel',
      });
    }
    if (this.updateAvailable()) {
      badges.set('admin/about', { kind: 'update', version: this.latestVersion() });
    }
    return badges;
  });

  readonly pinned = SETTINGS_SECTIONS.filter((section) => section.group === 'pinned');

  readonly groups = computed<readonly NavGroup[]>(() => {
    const visible = this.auth.isAdmin()
      ? COLLAPSIBLE_SETTINGS_GROUPS
      : COLLAPSIBLE_SETTINGS_GROUPS.filter((group) => group !== 'admin');
    return visible.map((id) => {
      const sections = SETTINGS_SECTIONS.filter((section) => section.group === id);
      return {
        id,
        labelKey: `settings.nav.${id}`,
        sections,
        toggle: this.expansion.toggleFor(id),
        badges: sections.flatMap((section) => this.badges().get(section.path) ?? []),
      };
    });
  });

  constructor() {
    effect(() => {
      const group = findSectionForUrl(this.url())?.group;
      if (group === undefined || group === 'pinned') return;
      untracked(() => this.expansion.toggleFor(group).open());
    });
    let checkedForAdmin = false;
    effect(() => {
      if (checkedForAdmin || !this.auth.isAdmin()) return;
      checkedForAdmin = true;
      untracked(() => {
        this.mailHealth.refresh();
        this.versions.loadIfStale();
      });
    });
  }
}
