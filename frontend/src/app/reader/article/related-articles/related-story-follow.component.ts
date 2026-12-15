import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { NeedsServerDirective } from '../../../offline/needs-server.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { ListActionDirective } from '../../../shared/list-action/list-action.directive';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { TrendingFollowAction } from '../../trending/trending-follow-action';
import { StoryRef } from '../../trending/trending.models';

/** Follows or unfollows the story the open article joined most recently (#2975). */
@Component({
  selector: 'app-related-story-follow',
  imports: [TranslocoPipe, IconComponent, ListActionDirective, NeedsServerDirective],
  templateUrl: './related-story-follow.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
  providers: [TrendingFollowAction],
})
export class RelatedStoryFollowComponent {
  readonly story = input.required<StoryRef>();

  protected readonly follow = inject(TrendingFollowAction);
  private readonly followedStories = inject(FollowedStoriesStore);
  protected readonly followed = computed(() => this.followedStories.isFollowed(this.story()));
}
