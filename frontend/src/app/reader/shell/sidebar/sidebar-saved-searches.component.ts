import { Component, computed, inject, input, output, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { MenuCheckboxComponent } from '../../../shared/menu-checkbox/menu-checkbox.component';
import { PillDirective } from '../../../shared/pill/pill.directive';
import { cappedRows } from '../../../shared/row-limit';
import { SavedSearchDto } from '../../models';
import { SavedSearchesStore } from '../../state/saved-searches.store';
import { DigestMarkerComponent } from './digest-marker.component';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarRowMenuComponent } from './sidebar-row-menu.component';
import { SidebarShowMoreComponent } from './sidebar-show-more.component';
import { unreadFirstRows } from './unread-first-rows';

/** The sidebar's "Saved searches" group. Always rendered, so its expanded
 *  state survives the list emptying and refilling. */
@Component({
  selector: 'app-sidebar-saved-searches',
  imports: [
    RouterLink,
    TranslocoPipe,
    IconComponent,
    PillDirective,
    MenuCheckboxComponent,
    DigestMarkerComponent,
    SidebarRowMenuComponent,
    SidebarShowMoreComponent,
  ],
  templateUrl: './sidebar-saved-searches.component.html',
  styleUrl: './sidebar-saved-searches.component.scss',
})
export class SidebarSavedSearchesComponent {
  readonly savedSearches = input<SavedSearchDto[]>([]);
  /** The saved search the list is currently showing, by id, or null. */
  readonly activeSavedSearchId = input<number | null>(null);
  /** The combined saved-searches list is the current selection. */
  readonly combinedActive = input(false);
  readonly digestOn = input(false);

  /** Removal was picked from a row's menu; the shell confirms it. */
  readonly removeSavedSearch = output<number>();

  protected readonly searches = inject(SavedSearchesStore);
  protected readonly rows = inject(SidebarRowActions);

  /** Whether the group is expanded. In-memory only, default collapsed — mirrors
   *  the tags' expand behaviour (state resets on reload). */
  readonly savedSearchesExpanded = signal(false);

  /** Id is the creation-order proxy: there is no date field. */
  private readonly newestFirst = computed(() =>
    [...this.savedSearches()].sort((left, right) => right.id - left.id),
  );
  private readonly unreadFirst = computed(() => unreadFirstRows(this.newestFirst()));

  /** Total unread matches across all saved searches, for the collapsed badge. */
  readonly savedSearchesUnread = computed(() =>
    this.savedSearches().reduce((sum, saved) => sum + saved.unreadCount, 0),
  );

  /** "Show more" is in memory only and closes when the section re-opens (#876). */
  protected readonly savedSearchList = cappedRows({
    rows: this.unreadFirst,
    isPinned: (row) => row.id === this.activeSavedSearchId(),
  });

  toggleSavedSearches(): void {
    const opening = !this.savedSearchesExpanded();
    this.savedSearchesExpanded.set(opening);
    if (opening) {
      this.savedSearchList.collapse();
    }
  }
}
