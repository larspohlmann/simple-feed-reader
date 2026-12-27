import { DOCUMENT } from '@angular/common';
import { DestroyRef, Injectable, computed, effect, inject } from '@angular/core';
import { NotificationCountStore } from '../notifications/notification-count.store';
import { NewPostsWatch } from './new-posts-watch.service';

interface DottedIcon {
  readonly vectorHref: string;
  readonly rasterHref: string;
}

const NOTIFICATION_ICON: DottedIcon = {
  vectorHref: 'favicon-unseen.svg?v=1',
  rasterHref: 'favicon-unseen-32.png?v=1',
};

const NEW_POSTS_ICON: DottedIcon = {
  vectorHref: 'favicon-new-posts.svg?v=1',
  rasterHref: 'favicon-new-posts-32.png?v=1',
};

/** Dots the tab icon: red for an unseen notification, else amber for posts waiting in the open list. Injected for its effect. */
@Injectable()
export class FaviconDot {
  private readonly links = Array.from(
    inject(DOCUMENT).head.querySelectorAll<HTMLLinkElement>('link[rel="icon"]'),
    (link) => ({
      link,
      plainHref: link.getAttribute('href') ?? '',
      isVector: link.getAttribute('type') === 'image/svg+xml',
    }),
  );

  constructor() {
    const unseenTotal = inject(NotificationCountStore).unseenTotal;
    const newPosts = inject(NewPostsWatch).pending;
    const icon = computed(() => {
      if (unseenTotal() > 0) return NOTIFICATION_ICON;
      return newPosts() === null ? null : NEW_POSTS_ICON;
    });
    effect(() => this.show(icon()));
    inject(DestroyRef).onDestroy(() => this.show(null));
  }

  private show(icon: DottedIcon | null): void {
    for (const { link, plainHref, isVector } of this.links) {
      const dottedHref = isVector ? icon?.vectorHref : icon?.rasterHref;
      link.setAttribute('href', dottedHref ?? plainHref);
    }
  }
}
