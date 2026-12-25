import { SocialNetworkName } from '../../../core/social-network';
import { EntryDto, EntryListRowDto } from '../../models';
import { entryLinkNetwork } from '../../own-instance/entry-link-facts';
import { feedAvatarUrl, networkOf } from '../../state/social-sections';
import { SubscriptionRows } from '../../state/subscription-rows';

/** The poster when someone other than the feed posted it, else the feed by its display name. */
export function sourceNameOf(
  entry: Pick<EntryDto, 'poster' | 'subscriptionId' | 'source'>,
  rows: SubscriptionRows,
): string {
  return entry.poster?.name ?? rows.find(entry.subscriptionId)?.title ?? entry.source;
}

/** The post's own network, else its feed's (a Lemmy community's own feed names no other), else its links'. */
export function entryNetwork(
  entry: Pick<EntryDto, 'subscriptionId' | 'community' | 'discussionHomeUrl'> &
    Partial<Pick<EntryDto, 'social'>>,
  rows: SubscriptionRows,
): SocialNetworkName | null {
  const feed = rows.find(entry.subscriptionId);
  return entry.social?.network ?? (feed ? networkOf(feed) : null) ?? entryLinkNetwork(entry);
}

export interface SocialByline {
  name: string;
  network: SocialNetworkName | null;
  avatarUrl: string | null;
}

/** How a card names the account behind a post. */
export function socialBylineOf(entry: EntryListRowDto, rows: SubscriptionRows): SocialByline {
  return {
    name: sourceNameOf(entry, rows),
    network: entryNetwork(entry, rows),
    avatarUrl: entry.poster?.imageUrl ?? feedAvatarUrl(rows.find(entry.subscriptionId)),
  };
}

export function formatCommunityLabel(
  community: Pick<NonNullable<EntryDto['community']>, 'name'>,
): string {
  return `c/${community.name}`;
}
