import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { FollowedStoriesStore } from '../../reader/state/followed-stories.store';
import { SavedSearchesStore } from '../../reader/state/saved-searches.store';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { DigestScheduleComponent } from '../email-digest/digest-schedule.component';
import { DigestTestMailComponent } from '../email-digest/digest-test-mail.component';

@Component({
  selector: 'app-email-section',
  imports: [DigestScheduleComponent, DigestTestMailComponent, SettingsStackComponent],
  templateUrl: './email-section.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class EmailSectionComponent {
  private readonly searches = inject(SavedSearchesStore);
  private readonly followed = inject(FollowedStoriesStore);

  readonly state = inject(DigestAvailabilityService).state;
  readonly hasLoaded = computed(() => this.searches.hasLoaded() && this.followed.hasLoaded());
  readonly nothingIncluded = computed(() =>
    [...this.searches.savedSearches(), ...this.followed.stories()].every(
      (source) => !source.includeInDigest,
    ),
  );

  constructor() {
    this.searches.reloadIfStale();
    this.followed.reloadIfStale();
  }
}
