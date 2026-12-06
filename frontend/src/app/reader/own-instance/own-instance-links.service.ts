import { computed, inject, Injectable, Signal } from '@angular/core';
import { SocialNetworkName } from '../../core/social-network';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { OPENS_PROFILES_IN_APP } from './app-link-platform';
import { instanceOrigin, LinkFacts, OwnInstances, ownInstanceUrl } from './own-instance-url';

@Injectable({ providedIn: 'root' })
export class OwnInstanceLinks {
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly opensProfilesInApp = inject(OPENS_PROFILES_IN_APP);

  readonly instances: Signal<OwnInstances> = computed(
    () => ({
      mastodon: this.findInstance('mastodon'),
      lemmy: this.findInstance('lemmy'),
      lemmyHosts: new Set(this.subscriptions.lemmyHosts()),
      opensProfilesInApp: this.opensProfilesInApp,
    }),
    { equal: sameInstances },
  );

  open(address: string, facts: LinkFacts = {}): string {
    return ownInstanceUrl(address, facts, this.instances());
  }

  private findInstance(network: SocialNetworkName): string | null {
    const account = this.subscriptions.socialAccounts().find((ref) => ref.network === network);
    return account === undefined ? null : instanceOrigin(account.serviceUrl);
  }
}

function sameInstances(left: OwnInstances, right: OwnInstances): boolean {
  return (
    left.mastodon === right.mastodon &&
    left.lemmy === right.lemmy &&
    left.lemmyHosts.size === right.lemmyHosts.size &&
    [...left.lemmyHosts].every((host) => right.lemmyHosts.has(host))
  );
}
