import { InjectionToken, Signal, inject, signal } from '@angular/core';
import { EMPTY, catchError, of } from 'rxjs';
import { onIdentityChange } from '../../core/auth/session-identity';
import { SocialNetworkName } from '../../core/social-network';
import { toggled } from '../../core/toggled-set';
import { ExclusionSurface } from '../feed-exclusions';
import { NetworkExclusionSurface, NetworkExclusionsApi } from '../network-exclusions-api';
import { EntriesStore } from './entries.store';
import { FollowedStoriesStore } from './followed-stories.store';
import { sameMembers } from './same-members';
import { countsAreStale } from './sidebar-freshness';
import { SubscriptionsStore } from './subscriptions.store';
import { ForYouCountStore } from './for-you-count.store';
import { YourStreamCountStore } from './your-stream-count.store';
import { TrendingCountStore } from '../trending/trending-count.store';

/** A surface's stored network switches, whatever default its store keeps. */
export interface NetworkSwitchStore {
  readonly excludedNetworks: Signal<ReadonlySet<SocialNetworkName>>;
  toggleNetwork(network: SocialNetworkName): void;
}

/** The surfaces whose network switches have their own endpoints; saved searches keep theirs with the searches. */
export type NetworkExcludingSurface = Exclude<ExclusionSurface, 'savedSearches'>;

const ENDPOINT_SURFACE: Readonly<Record<NetworkExcludingSurface, NetworkExclusionSurface>> = {
  allItems: 'all-items',
  forYou: 'for-you',
  yourStream: 'your-stream',
  trending: 'trending',
};

/** The social networks the user keeps out of one surface; every other network's feeds count. */
export class NetworkExclusionsStore implements NetworkSwitchStore {
  private readonly api = inject(NetworkExclusionsApi);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly entries = inject(EntriesStore);
  private readonly followedStories = inject(FollowedStoriesStore);
  private readonly trendingCount = inject(TrendingCountStore);
  private readonly forYouCount = inject(ForYouCountStore);
  private readonly yourStreamCount = inject(YourStreamCountStore);

  private readonly stored = signal<ReadonlySet<SocialNetworkName>>(new Set(), {
    equal: sameMembers,
  });
  readonly excludedNetworks = this.stored.asReadonly();
  private lastLoadedAt = 0;

  constructor(private readonly surface: NetworkExcludingSurface) {
    onIdentityChange(() => {
      this.stored.set(new Set());
      this.lastLoadedAt = 0;
    });
  }

  loadIfStale(): void {
    if (countsAreStale(this.lastLoadedAt)) this.load();
  }

  load(): void {
    this.lastLoadedAt = Date.now();
    this.api
      .excludedNetworks(ENDPOINT_SURFACE[this.surface])
      .pipe(catchError(() => EMPTY))
      .subscribe((response) => this.stored.set(new Set(response.excludedNetworks)));
  }

  toggleNetwork(network: SocialNetworkName): void {
    const endpoint = ENDPOINT_SURFACE[this.surface];
    const write = this.excludedNetworks().has(network)
      ? this.api.include(endpoint, network)
      : this.api.exclude(endpoint, network);
    this.stored.update((current) => toggled(current, network));
    write.pipe(catchError(() => of(undefined))).subscribe(() => {
      this.load();
      this.recount();
      this.entries.reloadIfShowing(this.surface);
    });
  }

  private recount(): void {
    switch (this.surface) {
      case 'allItems':
        this.subscriptions.reloadCountsQuietly();
        break;
      case 'forYou':
        this.forYouCount.load();
        break;
      case 'yourStream':
        this.yourStreamCount.load();
        break;
      case 'trending':
        this.followedStories.load();
        this.trendingCount.load();
        break;
    }
  }
}

/** One store per surface with its own endpoints, built once for the app. */
export const NETWORK_EXCLUSION_STORES = new InjectionToken<
  Readonly<Record<NetworkExcludingSurface, NetworkExclusionsStore>>
>('NETWORK_EXCLUSION_STORES', {
  providedIn: 'root',
  factory: () => ({
    allItems: new NetworkExclusionsStore('allItems'),
    forYou: new NetworkExclusionsStore('forYou'),
    yourStream: new NetworkExclusionsStore('yourStream'),
    trending: new NetworkExclusionsStore('trending'),
  }),
});
