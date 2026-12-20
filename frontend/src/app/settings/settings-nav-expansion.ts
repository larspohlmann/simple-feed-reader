import { Injectable } from '@angular/core';
import { PersistedToggle, persistedToggle } from '../core/preferences/persisted-toggle';
import { COLLAPSIBLE_SETTINGS_GROUPS, CollapsibleSettingsGroup } from './settings-sections';

/** Held at the root so the rail and the hub, both mounted on a phone-width /settings, agree. */
@Injectable({ providedIn: 'root' })
export class SettingsNavExpansion {
  private readonly toggles = new Map<CollapsibleSettingsGroup, PersistedToggle>(
    COLLAPSIBLE_SETTINGS_GROUPS.map((group) => [
      group,
      persistedToggle(() => `sfr.settings.nav.${group}.collapsed`, 'collapsed'),
    ]),
  );

  toggleFor(group: CollapsibleSettingsGroup): PersistedToggle {
    const toggle = this.toggles.get(group);
    if (toggle === undefined) throw new Error(`No settings group ${group}`);
    return toggle;
  }
}
