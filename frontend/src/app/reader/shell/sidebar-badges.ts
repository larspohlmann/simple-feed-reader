import { inject } from '@angular/core';
import { NotificationCountStore } from '../notifications/notification-count.store';
import { ForYouCountStore } from '../state/for-you-count.store';
import { YourStreamCountStore } from '../state/your-stream-count.store';
import { TrendingCountStore } from '../trending/trending-count.store';

/** The stores behind the sidebar badges a feature counts for itself. */
export function injectSidebarBadges() {
  return {
    trending: inject(TrendingCountStore),
    forYou: inject(ForYouCountStore),
    yourStream: inject(YourStreamCountStore),
    notifications: inject(NotificationCountStore),
  };
}
