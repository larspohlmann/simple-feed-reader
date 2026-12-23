import { ChangeDetectionStrategy, Component, computed, inject, input, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { MenuCheckboxComponent } from '../../../shared/menu-checkbox/menu-checkbox.component';
import { cappedRows } from '../../../shared/row-limit';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { FollowedStoryDto } from '../../trending/trending.models';
import { STORY_LIST_QUERY_PARAMS, storyListLink, storyRootState } from '../../trending/story';
import { DigestMarkerComponent } from './digest-marker.component';
import { SidebarFollowedBellComponent } from './sidebar-followed-bell.component';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarRowMenuComponent } from './sidebar-row-menu.component';
import { SidebarShowMoreComponent } from './sidebar-show-more.component';
import { unreadFirstRows } from './unread-first-rows';

/** The sidebar's "Followed stories" card (#2128): one row per followed Trending story, most unread first (#3145). */
@Component({
  selector: 'app-sidebar-followed-stories',
  imports: [
    RouterLink,
    TranslocoPipe,
    IconComponent,
    MenuCheckboxComponent,
    DigestMarkerComponent,
    SidebarFollowedBellComponent,
    SidebarRowMenuComponent,
    SidebarShowMoreComponent,
  ],
  templateUrl: './sidebar-followed-stories.component.html',
  styleUrl: './sidebar-followed-stories.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SidebarFollowedStoriesComponent {
  readonly stories = input<FollowedStoryDto[]>([]);
  readonly activeStoryId = input<number | null>(null);
  readonly digestOn = input(false);

  protected readonly followed = inject(FollowedStoriesStore);
  protected readonly rows = inject(SidebarRowActions);
  protected readonly storyListLink = storyListLink;
  protected readonly storyListQueryParams = STORY_LIST_QUERY_PARAMS;
  protected readonly storyRootState = storyRootState;

  readonly expanded = signal(false);
  protected readonly newTotal = computed(() =>
    this.stories().reduce((sum, story) => sum + story.newCount, 0),
  );
  protected readonly unreadTotal = computed(() =>
    this.stories().reduce((sum, story) => sum + story.unreadCount, 0),
  );
  private readonly unreadFirst = computed(() => unreadFirstRows(this.stories()));
  protected readonly storyList = cappedRows({
    rows: this.unreadFirst,
    isPinned: (story) => story.id === this.activeStoryId(),
  });

  toggle(): void {
    this.expanded.update((open) => !open);
    this.storyList.collapse();
  }
}
