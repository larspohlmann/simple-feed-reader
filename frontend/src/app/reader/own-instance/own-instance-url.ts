import { SocialNetworkName } from '../../core/social-network';
import { parseHttpUrl } from '../../shared/url-host';

export interface OwnInstances {
  mastodon: string | null;
  lemmy: string | null;
  lemmyHosts: ReadonlySet<string>;
  opensProfilesInApp: boolean;
}

export interface LinkFacts {
  network?: SocialNetworkName | null;
  mastodonLinkText?: string;
  mastodonHandle?: string | null;
  homeUrl?: string | null;
}

const MASTODON_STATUS_PATHS = [/^\/@[^/]+\/\d+$/, /^\/users\/[^/]+\/statuses\/\d+$/];
const MENTION_PATH = /^\/(?:@[^/]+|users\/[^/]+)$/;
const HASHTAG_PATH = /^\/tags\/[^/]+$/;
const LEMMY_THREAD_PATH = /^\/(?:post|comment)\/\d+$/;
const LEMMY_ACTOR_PATH = /^\/([cu])\/([^/@]+)(?:@([^/]+))?$/;

export function instanceOrigin(serviceUrl: string): string | null {
  return parseHttpUrl(serviceUrl)?.origin ?? null;
}

interface Link {
  address: string;
  target: URL;
  facts: LinkFacts;
}

export function ownInstanceUrl(address: string, facts: LinkFacts, instances: OwnInstances): string {
  if (instances.mastodon === null && instances.lemmy === null) return address;
  const target = parseHttpUrl(address);
  if (target === null) return address;
  const homeUrl = pickHomeUrl(facts.homeUrl, instances);
  if (homeUrl !== null) return homeUrl;
  const link: Link = { address, target, facts };
  const isLemmy = isLemmyLink(link, instances);
  const instance = isLemmy ? instances.lemmy : instances.mastodon;
  if (instance === null || target.origin === instance) return address;
  const moved = isLemmy
    ? lemmyTarget(link, instance)
    : mastodonTarget(link, instance, instances.opensProfilesInApp);
  return moved ?? address;
}

function pickHomeUrl(homeUrl: string | null | undefined, instances: OwnInstances): string | null {
  if (homeUrl == null) return null;
  const origin = parseHttpUrl(homeUrl)?.origin;
  return origin === instances.lemmy || origin === instances.mastodon ? homeUrl : null;
}

function isLemmyLink({ target, facts }: Link, instances: OwnInstances): boolean {
  return (
    facts.network === 'lemmy' ||
    (facts.network == null && instances.lemmyHosts.has(target.hostname))
  );
}

function lemmyTarget({ address, target }: Link, instance: string): string | null {
  if (LEMMY_THREAD_PATH.test(target.pathname)) {
    return `${instance}/search?q=${encodeURIComponent(address)}&type=All`;
  }
  const actor = LEMMY_ACTOR_PATH.exec(target.pathname);
  if (actor === null) return null;
  const [, kind, name, domain] = actor;
  return `${instance}/${kind}/${name}@${domain ?? target.host}`;
}

function mastodonTarget(link: Link, instance: string, opensProfilesInApp: boolean): string | null {
  const { address, target, facts } = link;
  const path = target.pathname;
  const text = facts.mastodonLinkText ?? '';
  const isMastodon = facts.network === 'mastodon';
  if ((isMastodon || text.startsWith('@')) && MENTION_PATH.test(path)) {
    return opensProfilesInApp
      ? `${instance}/@${buildProfileHandle(link)}`
      : authorizeInteraction(instance, address);
  }
  if (isMastodon || MASTODON_STATUS_PATHS.some((shape) => shape.test(path))) {
    return authorizeInteraction(instance, address);
  }
  if (text.startsWith('#') && HASHTAG_PATH.test(path)) return `${instance}${path}`;
  return null;
}

function buildProfileHandle({ target, facts }: Link): string {
  const handle = facts.mastodonHandle?.replace(/^@/, '');
  if (handle) return handle;
  const name = target.pathname.replace(/^\/(?:@|users\/)/, '');
  return name.includes('@') ? name : `${name}@${target.host}`;
}

function authorizeInteraction(instance: string, address: string): string {
  return `${instance}/authorize_interaction?uri=${encodeURIComponent(address)}`;
}
