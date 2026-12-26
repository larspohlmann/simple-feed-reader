import { NgTemplateOutlet } from '@angular/common';
import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { IconComponent } from '../../../shared/icon/icon.component';
import { MenuCheckboxComponent } from '../../../shared/menu-checkbox/menu-checkbox.component';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { FollowedStoryDto } from '../../trending/trending.models';
import { STORY_LIST_QUERY_PARAMS, storyListLink, storyRootState } from '../../trending/story';
import { digestList } from './digest-list';
import { DigestMarkerComponent } from '../../../shared/digest-marker/digest-marker.component';
import { SidebarFollowedBellComponent } from './sidebar-followed-bell.component';
import { SidebarRowActions } from './sidebar-row-actions.service';
import { SidebarRowMenuComponent } from './sidebar-row-menu.component';
import { SidebarShowMoreComponent } from './sidebar-show-more.component';

/** The sidebar's "Followed stories" card (#2128): one row per followed Trending story, most unread first (#3145). */
@Component({
  selector: 'app-sidebar-followed-stories',
  imports: [
    NgTemplateOutlet,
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
  readonly organising = input(false);

  protected readonly followed = inject(FollowedStoriesStore);
  protected readonly rows = inject(SidebarRowActions);
  private readonly transloco = inject(TranslocoService);
  protected readonly storyListLink = storyListLink;
  protected readonly storyListQueryParams = STORY_LIST_QUERY_PARAMS;
  protected readonly storyRootState = storyRootState;

  protected readonly newTotal = computed(() =>
    this.stories().reduce((sum, story) => sum + story.newCount, 0),
  );
  protected readonly unreadTotal = computed(() =>
    this.stories().reduce((sum, story) => sum + story.unreadCount, 0),
  );
  protected readonly list = digestList({
    folder: 'followed-stories',
    rows: this.stories,
    activeId: this.activeStoryId,
    organising: this.organising,
  });

  protected openSheet(story: FollowedStoryDto, title: string): void {
    this.rows.openDigestRowSheet({
      title,
      digestOn: this.digestOn(),
      isIncluded: () => this.list.isIncluded(story),
      setIncluded: (included) => this.followed.setIncludeInDigest(story.id, included),
      removeLabel: this.transloco.translate('reader.unfollowStory'),
      remove: () => this.followed.unfollow(story.id),
    });
  }
}
