import { Injectable, inject } from '@angular/core';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { StoryRef } from './trending.models';

/** Whether a followed story goes into the digest mail, as its header switches it (#3275). */
@Injectable({ providedIn: 'root' })
export class StoryDigest {
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly availability = inject(DigestAvailabilityService);

  /** Null while the story has no digest switch: not followed, or no digest to be in. */
  inclusion(story: StoryRef): boolean | null {
    if (!this.availability.digestOn() || !this.followedStories.isFollowed(story)) return null;
    return this.followedStories.byId(story.id)?.includeInDigest ?? null;
  }

  toggle(story: StoryRef): void {
    const included = this.inclusion(story);
    if (included !== null) this.followedStories.setIncludeInDigest(story.id, !included);
  }
}
