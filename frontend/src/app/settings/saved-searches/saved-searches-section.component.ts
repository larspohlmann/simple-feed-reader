import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { IconComponent } from '../../shared/icon/icon.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { ToggleComponent } from '../../shared/toggle/toggle.component';

@Component({
  selector: 'app-saved-searches-section',
  imports: [
    IconComponent,
    RouterLink,
    SettingsGroupComponent,
    SettingsRowComponent,
    SettingsStackComponent,
    ToggleComponent,
    TranslocoPipe,
  ],
  templateUrl: './saved-searches-section.component.html',
  styleUrl: './saved-searches-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SavedSearchesSectionComponent {
  private readonly searches = inject(SavedSearchesStore);
  readonly availability = inject(DigestAvailabilityService).state;
  readonly savedSearches = this.searches.savedSearches;
  readonly hasLoaded = this.searches.hasLoaded;

  constructor() {
    this.searches.reloadIfStale();
  }

  onIncludeInDigest(id: number, included: boolean): void {
    this.searches.setIncludeInDigest(id, included);
  }
}
