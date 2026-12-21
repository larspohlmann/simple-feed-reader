import {
  SETTINGS_SECTIONS,
  SettingsSectionPath,
  findSectionForUrl,
  sectionLabelKey,
} from './settings-sections';

describe('SETTINGS_SECTIONS', () => {
  it('has unique paths', () => {
    const paths = SETTINGS_SECTIONS.map((section) => section.path);
    expect(new Set(paths).size).toBe(paths.length);
  });

  it('keeps admin sections under the admin/ path prefix, and only them', () => {
    for (const section of SETTINGS_SECTIONS) {
      expect(section.path.startsWith('admin/')).toBe(section.group === 'admin');
    }
  });

  it('gives every section an icon and a label key', () => {
    for (const section of SETTINGS_SECTIONS) {
      expect(section.icon).not.toBe('');
      expect(section.labelKey).toMatch(/^\w+\./);
    }
  });

  it('lists no Profile section; the profile lives on the For you page (#1353)', () => {
    expect(SETTINGS_SECTIONS.map((section) => section.path)).not.toContain('profile');
  });

  it('lists Preferences first, the section the settings area opens on (#2529)', () => {
    expect(SETTINGS_SECTIONS[0].path).toBe('preferences');
  });

  it('pins Preferences, Appearance, Organise then Account, and nothing else (#3131)', () => {
    const pinned = SETTINGS_SECTIONS.filter((section) => section.group === 'pinned');
    expect(pinned.map((section) => section.path)).toEqual([
      'preferences',
      'appearance',
      'organise',
      'account',
    ]);
  });

  it('lists each group as one run, in menu order', () => {
    const runs = SETTINGS_SECTIONS.map((section) => section.group).filter(
      (group, index, groups) => index === 0 || group !== groups[index - 1],
    );
    expect(runs).toEqual(['pinned', 'feeds', 'recommendations', 'configure', 'info', 'admin']);
  });

  it('puts each entry in the group #3127 and #3131 name', () => {
    const pathsIn = (group: string) =>
      SETTINGS_SECTIONS.filter((section) => section.group === group).map((section) => section.path);
    expect(pathsIn('feeds')).toEqual([
      'visibility',
      'muted-terms',
      'feed-directory',
      'import',
      'send-to-reader',
      'summaries',
    ]);
    expect(pathsIn('recommendations')).toEqual(['trending', 'your-stream', 'for-you']);
    expect(pathsIn('configure')).toEqual([
      'offline',
      'social',
      'sharing',
      'email',
      'saved-searches',
      'ai',
    ]);
    expect(pathsIn('info')).toEqual(['statistics', 'credits']);
  });

  it('keeps the Send to reader icon and label', () => {
    const sendToReader = SETTINGS_SECTIONS.find((section) => section.path === 'send-to-reader');
    expect(sendToReader?.icon).toBe('send');
    expect(sendToReader?.labelKey).toBe('settings.sendToReader.title');
  });

  it('finds the section for a nested url', () => {
    expect(findSectionForUrl('/settings/muted-terms/hidden/4')?.path).toBe('muted-terms');
    expect(findSectionForUrl('/settings')).toBeNull();
  });

  it('rejects a path no section owns rather than titling a page with nothing', () => {
    // The parameter type keeps a caller from asking in the first place; the
    // cast is how a spec reaches the guard behind it.
    expect(() => sectionLabelKey('admin/nowhere' as SettingsSectionPath)).toThrow();
  });
});
