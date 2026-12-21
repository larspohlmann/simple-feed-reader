export const COLLAPSIBLE_SETTINGS_GROUPS = [
  'feeds',
  'recommendations',
  'configure',
  'info',
  'admin',
] as const;
export type CollapsibleSettingsGroup = (typeof COLLAPSIBLE_SETTINGS_GROUPS)[number];
export type SettingsGroup = 'pinned' | CollapsibleSettingsGroup;

export interface SettingsSection {
  /** Child route path under /settings — doubles as the routerLink target. */
  readonly path: string;
  /** Material Symbol name for <app-icon>. */
  readonly icon: string;
  readonly labelKey: string;
  readonly group: SettingsGroup;
  /** Opts the section out of the default content column width. */
  readonly wide?: boolean;
}

/** The one list both nav renderings (rail and hub) draw from. Adding a section
 *  means one entry here plus one route in settings.routes.ts — the shell stays
 *  untouched (#180's extensibility criterion). */
export const SETTINGS_SECTIONS = [
  { path: 'preferences', icon: 'tune', labelKey: 'settings.preferences', group: 'pinned' },
  { path: 'appearance', icon: 'palette', labelKey: 'settings.appearance.title', group: 'pinned' },
  {
    path: 'organise',
    icon: 'rss_feed',
    labelKey: 'settings.organise.title',
    group: 'pinned',
    wide: true,
  },
  { path: 'account', icon: 'person', labelKey: 'settings.account.title', group: 'pinned' },
  {
    path: 'visibility',
    icon: 'visibility',
    labelKey: 'settings.visibility.title',
    group: 'feeds',
    wide: true,
  },
  {
    path: 'muted-terms',
    icon: 'visibility_off',
    labelKey: 'settings.mutedTerms.title',
    group: 'feeds',
  },
  {
    path: 'feed-directory',
    icon: 'travel_explore',
    labelKey: 'settings.feedDirectory.title',
    group: 'feeds',
    wide: true,
  },
  { path: 'import', icon: 'import_export', labelKey: 'settings.opml.title', group: 'feeds' },
  { path: 'send-to-reader', icon: 'send', labelKey: 'settings.sendToReader.title', group: 'feeds' },
  { path: 'summaries', icon: 'summarize', labelKey: 'settings.summaries.title', group: 'feeds' },
  {
    path: 'trending',
    icon: 'trending_up',
    labelKey: 'settings.trending',
    group: 'recommendations',
  },
  {
    path: 'your-stream',
    icon: 'stream',
    labelKey: 'settings.yourStream.title',
    group: 'recommendations',
  },
  {
    path: 'for-you',
    icon: 'auto_awesome',
    labelKey: 'settings.forYou.title',
    group: 'recommendations',
  },
  { path: 'offline', icon: 'cloud_off', labelKey: 'settings.offline.title', group: 'configure' },
  { path: 'social', icon: 'forum', labelKey: 'settings.social.title', group: 'configure' },
  { path: 'sharing', icon: 'share', labelKey: 'settings.sharing', group: 'configure' },
  { path: 'email', icon: 'mail', labelKey: 'settings.email.title', group: 'configure' },
  {
    path: 'saved-searches',
    icon: 'search',
    labelKey: 'settings.savedSearches.title',
    group: 'configure',
  },
  { path: 'ai', icon: 'smart_toy', labelKey: 'settings.ai.title', group: 'configure' },
  { path: 'statistics', icon: 'insights', labelKey: 'settings.statistics.title', group: 'info' },
  { path: 'credits', icon: 'license', labelKey: 'settings.credits.title', group: 'info' },
  { path: 'admin/users', icon: 'shield_person', labelKey: 'admin.title', group: 'admin' },
  {
    path: 'admin/catalog',
    icon: 'category',
    labelKey: 'admin.catalog',
    group: 'admin',
    wide: true,
  },
  {
    path: 'admin/settings',
    icon: 'toggle_on',
    labelKey: 'settings.instance.title',
    group: 'admin',
  },
  {
    path: 'admin/retention',
    icon: 'auto_delete',
    labelKey: 'settings.retention.title',
    group: 'admin',
  },
  { path: 'admin/proxy', icon: 'vpn_lock', labelKey: 'settings.proxy.title', group: 'admin' },
  { path: 'admin/mail', icon: 'outgoing_mail', labelKey: 'settings.mail.title', group: 'admin' },
  { path: 'admin/grafana', icon: 'monitoring', labelKey: 'settings.grafana.title', group: 'admin' },
  { path: 'admin/tasks', icon: 'stacks', labelKey: 'settings.tasks.title', group: 'admin' },
  { path: 'admin/about', icon: 'info', labelKey: 'settings.about.title', group: 'admin' },
] as const satisfies readonly SettingsSection[];

export const PINNED_SETTINGS_SECTIONS = SETTINGS_SECTIONS.filter(
  (section) => section.group === 'pinned',
);

/** The path of a section that exists. A typo in a caller is a compile error,
 *  not a settings area that throws on load. */
export type SettingsSectionPath = (typeof SETTINGS_SECTIONS)[number]['path'];

/** The label of one section, by route path. The route table titles each page
 *  through this, so a section's tab title and its nav entry cannot drift. */
export function sectionLabelKey(path: SettingsSectionPath): string {
  const section = SETTINGS_SECTIONS.find((candidate) => candidate.path === path);
  if (section === undefined) throw new Error(`No settings section for path "${path}"`);
  return section.labelKey;
}

export function findSectionForUrl(url: string): SettingsSection | null {
  return SETTINGS_SECTIONS.find((section) => url.startsWith(`/settings/${section.path}`)) ?? null;
}
