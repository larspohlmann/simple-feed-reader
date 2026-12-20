import { TestBed } from '@angular/core/testing';
import { SettingsNavExpansion } from './settings-nav-expansion';

describe('SettingsNavExpansion', () => {
  afterEach(() => localStorage.clear());

  it('starts every group closed', () => {
    const expansion = TestBed.inject(SettingsNavExpansion);
    for (const group of ['feeds', 'recommendations', 'configure', 'info', 'admin'] as const) {
      expect(expansion.toggleFor(group).expanded()).toBe(false);
    }
  });

  it('remembers an opened group under sfr.settings.nav.<group>.collapsed', () => {
    TestBed.inject(SettingsNavExpansion).toggleFor('feeds').toggle();
    expect(localStorage.getItem('sfr.settings.nav.feeds.collapsed')).toBe('false');

    TestBed.resetTestingModule();
    expect(TestBed.inject(SettingsNavExpansion).toggleFor('feeds').expanded()).toBe(true);
  });

  it('hands out the same toggle for a group every time', () => {
    const expansion = TestBed.inject(SettingsNavExpansion);
    expect(expansion.toggleFor('info')).toBe(expansion.toggleFor('info'));
  });
});
