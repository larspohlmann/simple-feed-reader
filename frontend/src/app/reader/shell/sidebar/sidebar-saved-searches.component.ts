import { NgTemplateOutlet } from '@angular/common';
import { Component, computed, inject, input, output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { MenuCheckboxComponent } from '../../../shared/menu-checkbox/menu-checkbox.component';
import { PillDirective } from '../../../shared/pill/pill.directive';
import { SavedSearchDto } from '../../models';
import { SavedSearchesStore } from '../../state/saved-searches.store';
import { digestList } from './digest-list';
import { DigestMarkerComponent } from '../../../shared/digest-marker/digest-marker.component';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarRowMenuComponent } from './sidebar-row-menu.component';
import { SidebarShowMoreComponent } from './sidebar-show-more.component';

/** The sidebar's "Saved searches" group. Always rendered, so its expanded
 *  state survives the list emptying and refilling. */
@Component({
  selector: 'app-sidebar-saved-searches',
  imports: [
    NgTemplateOutlet,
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
  readonly organising = input(false);

  /** Removal was picked from a row's menu or sheet; the shell confirms it. */
  readonly removeSavedSearch = output<number>();

  protected readonly searches = inject(SavedSearchesStore);
  protected readonly rows = inject(SidebarRowActions);
  private readonly transloco = inject(TranslocoService);

  /** Id is the creation-order proxy: there is no date field. */
  private readonly newestFirst = computed(() =>
    [...this.savedSearches()].sort((left, right) => right.id - left.id),
  );

  /** Total unread matches across all saved searches, for the collapsed badge. */
  readonly savedSearchesUnread = computed(() =>
    this.savedSearches().reduce((sum, saved) => sum + saved.unreadCount, 0),
  );

  protected readonly list = digestList({
    folder: 'saved-searches',
    rows: this.newestFirst,
    activeId: this.activeSavedSearchId,
    organising: this.organising,
  });

  protected openSheet(saved: SavedSearchDto): void {
    this.rows.openDigestRowSheet({
      title: saved.term,
      digestOn: this.digestOn(),
      isIncluded: () => this.list.isIncluded(saved),
      setIncluded: (included) => this.searches.setIncludeInDigest(saved.id, included),
      removeLabel: this.transloco.translate('reader.removeSavedSearch'),
      remove: () => this.removeSavedSearch.emit(saved.id),
    });
  }
}
