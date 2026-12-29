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
import { RouterLink, RouterLinkActive } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { AuthService } from '../core/auth/auth.service';
import { PersistedToggle } from '../core/preferences/persisted-toggle';
import { VersionService } from '../core/version.service';
import { OverdueTasksStore } from '../reader/state/overdue-tasks.store';
import { SubscriptionsStore } from '../reader/state/subscriptions.store';
import { IconComponent } from '../shared/icon/icon.component';
import { MailHealthStore } from './admin/mail/mail-health.store';
import { SettingsNavExpansion } from './settings-nav-expansion';
import {
  COLLAPSIBLE_SETTINGS_GROUPS,
  CollapsibleSettingsGroup,
  PINNED_SETTINGS_SECTIONS,
  SETTINGS_SECTIONS,
  SettingsSection,
  SettingsSectionPath,
  findSectionForUrl,
} from './settings-sections';
import { injectSettingsUrl } from './settings-url';
import { PillDirective } from '../shared/pill/pill.directive';

type NavBadge =
  | { readonly kind: 'count'; readonly count: number; readonly labelKey: string }
  | { readonly kind: 'warning'; readonly count: number; readonly labelKey: string }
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
  imports: [
    NgTemplateOutlet,
    RouterLink,
    RouterLinkActive,
    PillDirective,
    TranslocoPipe,
    IconComponent,
  ],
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
  private readonly overdueTasks = inject(OverdueTasksStore);
  private readonly versions = inject(VersionService);
  private readonly updateAvailable = this.versions.updateAvailable;
  private readonly latestVersion = computed(() => this.versions.latest()?.version ?? '');

  private readonly expansion = inject(SettingsNavExpansion);
  private readonly url = injectSettingsUrl();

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
    const overdueCount = this.overdueTasks.count();
    if (overdueCount) {
      badges.set('admin/tasks', {
        kind: 'warning',
        count: overdueCount,
        labelKey: overdueCount === 1 ? 'reader.taskBehind' : 'reader.tasksBehind',
      });
    }
    if (this.updateAvailable()) {
      badges.set('admin/about', { kind: 'update', version: this.latestVersion() });
    }
    return badges;
  });

  readonly pinned = PINNED_SETTINGS_SECTIONS;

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
        this.overdueTasks.reloadIfStale();
        this.versions.loadIfStale();
      });
    });
  }
}
