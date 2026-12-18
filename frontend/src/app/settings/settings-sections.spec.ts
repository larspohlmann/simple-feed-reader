import { SETTINGS_SECTIONS, SettingsSectionPath, sectionLabelKey } from './settings-sections';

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

  it('lists no Profile section; the profile lives on the AI page (#1353)', () => {
    expect(SETTINGS_SECTIONS.map((section) => section.path)).not.toContain('profile');
  });

  it('lists Preferences first, the section the settings area opens on (#2529)', () => {
    expect(SETTINGS_SECTIONS[0].path).toBe('preferences');
  });

  it('lists Visibility right after Organise', () => {
    const paths = SETTINGS_SECTIONS.map((section) => section.path);
    expect(paths[paths.indexOf('organise') + 1]).toBe('visibility');
  });

  it('lists Muted terms right after Visibility', () => {
    const paths = SETTINGS_SECTIONS.map((section) => section.path);
    expect(paths[paths.indexOf('visibility') + 1]).toBe('muted-terms');
  });

  it('lists Your stream directly before AI', () => {
    const paths = SETTINGS_SECTIONS.map((section) => section.path);
    expect(paths[paths.indexOf('ai') - 1]).toBe('your-stream');
  });

  it('lists Credits right after Statistics, for every user (#2731)', () => {
    const paths = SETTINGS_SECTIONS.map((section) => section.path);
    const credits = SETTINGS_SECTIONS[paths.indexOf('statistics') + 1];
    expect(credits.path).toBe('credits');
    expect(credits.group).toBe('general');
  });

  it('lists Send to reader right after Import', () => {
    const paths = SETTINGS_SECTIONS.map((section) => section.path);
    const sendToReader = SETTINGS_SECTIONS[paths.indexOf('import') + 1];
    expect(sendToReader.path).toBe('send-to-reader');
    expect(sendToReader.icon).toBe('send');
    expect(sendToReader.labelKey).toBe('settings.sendToReader.title');
    expect(sendToReader.group).toBe('general');
  });

  it('rejects a path no section owns rather than titling a page with nothing', () => {
    // The parameter type keeps a caller from asking in the first place; the
    // cast is how a spec reaches the guard behind it.
    expect(() => sectionLabelKey('admin/nowhere' as SettingsSectionPath)).toThrow();
  });
});
