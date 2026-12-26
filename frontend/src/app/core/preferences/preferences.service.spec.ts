import { TestBed } from '@angular/core/testing';
import { CurrentUser, UserPreferences } from '../auth/auth.service';
import { Observable, of } from 'rxjs';
import { EntryTrait, HiddenTraits } from './entry-trait';
import { PREFERENCES_WRITER, PreferencesWriter, ReadingPreferences } from './preferences-writer';
import { PreferencesService } from './preferences.service';
import { SHARING_EVERYTHING } from './sharing';
import { jwtWith } from '../../../testing/jwt-testing';

class FakeWriter implements PreferencesWriter {
  written: Partial<ReadingPreferences>[] = [];
  result = true;

  write(change: Partial<ReadingPreferences>): Observable<boolean> {
    this.written.push(change);
    return of(this.result);
  }
}

function account(preferences: Partial<UserPreferences> = {}): CurrentUser {
  return {
    id: 1,
    email: 'a@example.com',
    roles: [],
    status: 'active',
    createdAt: '2026-08-02T10:00:00+00:00',
    locale: 'en',
    trialEndsAt: null,
    preferences: {
      scrapeFallbackEnabled: false,
      digest: {
        enabled: false,
        cadence: 'daily',
        sendHour: 8,
        weekday: 1,
        format: 'html',
        imageDelivery: 'embedded',
        imageBaseUrl: null,
        imageBaseUrlDefault: 'https://reader.example.com',
        timezone: 'UTC',
      },
      passkeyOfferAnswered: true,
      magazineStyle: 'boxed',
      sidebarStyle: 'boxed',
      theme: 'graphite',
      handedness: 'right',
      readingWidth: 'standard',
      sharing: SHARING_EVERYTHING,
      trendingEnabled: true,
      confirmMarkRead: true,
      articleLinkMenu: false,
      hiddenTraits: {},
      ...preferences,
    },
    ai: {
      ready: false,
      model: null,
      capabilities: null,
      summaries: { available: false, model: null },
    },
    mail: { enabled: true },
    catalog: { hasEntries: true },
    emailVerified: true,
  };
}

describe('PreferencesService', () => {
  let writer: FakeWriter;

  const service = (): PreferencesService => TestBed.inject(PreferencesService);

  beforeEach(() => {
    localStorage.clear();
    writer = new FakeWriter();
    TestBed.configureTestingModule({
      providers: [{ provide: PREFERENCES_WRITER, useValue: writer }],
    });
  });

  it('defaults to scraping disabled', () => {
    expect(service().scrapeFallbackEnabled()).toBe(false);
  });

  it('applies the value locally and writes it through', () => {
    const preferencesService = service();

    preferencesService.setScrapeFallbackEnabled(true);

    expect(preferencesService.scrapeFallbackEnabled()).toBe(true);
    expect(writer.written).toEqual([{ scrapeFallbackEnabled: true }]);
    expect(preferencesService.saveFailed()).toBe(false);
  });

  it('flags a failed write without reverting the local value', () => {
    writer.result = false;
    const preferencesService = service();

    preferencesService.setScrapeFallbackEnabled(true);

    expect(preferencesService.scrapeFallbackEnabled()).toBe(true);
    expect(preferencesService.saveFailed()).toBe(true);
  });

  it('adopts the account value without writing it back', () => {
    const preferencesService = service();

    preferencesService.adopt(account({ scrapeFallbackEnabled: true, trendingEnabled: false }));

    expect(preferencesService.scrapeFallbackEnabled()).toBe(true);
    expect(preferencesService.trendingEnabled()).toBe(false);
    expect(writer.written).toEqual([]);
  });

  describe('Trending (#2017, D39)', () => {
    it('defaults to shown', () => {
      expect(service().trendingEnabled()).toBe(true);
    });

    it('applies the value locally and writes only Trending through', () => {
      const preferencesService = service();

      preferencesService.setTrendingEnabled(false);

      expect(preferencesService.trendingEnabled()).toBe(false);
      expect(writer.written).toEqual([{ trendingEnabled: false }]);
      expect(preferencesService.trendingSaveFailed()).toBe(false);
    });

    it('flags a failed write on its own banner, keeping the local value', () => {
      writer.result = false;
      const preferencesService = service();

      preferencesService.setTrendingEnabled(false);

      expect(preferencesService.trendingEnabled()).toBe(false);
      expect(preferencesService.trendingSaveFailed()).toBe(true);
      expect(preferencesService.saveFailed()).toBe(false);
    });

    it('reads a missing account field as shown', () => {
      const preferencesService = service();
      const fromAnOlderServer: Partial<UserPreferences> = { ...account().preferences };
      delete fromAnOlderServer.trendingEnabled;

      preferencesService.adopt({ ...account(), preferences: fromAnOlderServer as UserPreferences });

      expect(preferencesService.trendingEnabled()).toBe(true);
    });

    describe("with the account's cached choice on this device", () => {
      const cacheKey = 'sfr.user.7.trending-enabled';

      beforeEach(() => localStorage.setItem('sfr.jwt', jwtWith({ userId: 7 })));

      it('paints a cached off as hidden before the account loads', () => {
        localStorage.setItem(cacheKey, 'false');

        expect(service().trendingEnabled()).toBe(false);
      });

      it("lets the account's value overwrite the cache", () => {
        localStorage.setItem(cacheKey, 'false');
        const preferencesService = service();

        preferencesService.adopt(account({ trendingEnabled: true }));

        expect(preferencesService.trendingEnabled()).toBe(true);
        expect(localStorage.getItem(cacheKey)).toBeNull();
      });

      it('caches an off from the account, and from the toggle, for the next start', () => {
        service().adopt(account({ trendingEnabled: false }));
        expect(localStorage.getItem(cacheKey)).toBe('false');

        localStorage.removeItem(cacheKey);
        service().setTrendingEnabled(false);
        expect(localStorage.getItem(cacheKey)).toBe('false');
      });
    });

    it("confirms the switch once the account's value or a toggle sets it, until a sign-out", () => {
      const preferencesService = service();
      expect(preferencesService.trendingConfirmed()).toBe(false);

      preferencesService.adopt(account({ trendingEnabled: false }));
      expect(preferencesService.trendingConfirmed()).toBe(true);

      preferencesService.reset();
      expect(preferencesService.trendingConfirmed()).toBe(false);

      preferencesService.setTrendingEnabled(true);
      expect(preferencesService.trendingConfirmed()).toBe(true);
    });

    it('shows Trending again for the next account after a sign-out', () => {
      writer.result = false;
      const preferencesService = service();
      preferencesService.setTrendingEnabled(false);

      preferencesService.reset();

      expect(preferencesService.trendingEnabled()).toBe(true);
      expect(preferencesService.trendingSaveFailed()).toBe(false);
    });
  });

  describe('confirming mark read', () => {
    it('asks by default', () => {
      expect(service().confirmMarkRead()).toBe(true);
    });

    it('applies the value locally and writes only that preference through', () => {
      const preferencesService = service();

      preferencesService.setConfirmMarkRead(false);

      expect(preferencesService.confirmMarkRead()).toBe(false);
      expect(writer.written).toEqual([{ confirmMarkRead: false }]);
    });

    it('flags a failed write, keeping the local value', () => {
      writer.result = false;
      const preferencesService = service();

      preferencesService.setConfirmMarkRead(false);

      expect(preferencesService.confirmMarkRead()).toBe(false);
      expect(preferencesService.confirmMarkReadSaveFailed()).toBe(true);
    });

    it('adopts the account value', () => {
      const preferencesService = service();

      preferencesService.adopt(account({ confirmMarkRead: false }));

      expect(preferencesService.confirmMarkRead()).toBe(false);
    });

    it('asks when an older server sends no value', () => {
      const preferencesService = service();
      preferencesService.setConfirmMarkRead(false);
      const fromAnOlderServer: Partial<UserPreferences> = account().preferences;
      delete fromAnOlderServer.confirmMarkRead;

      preferencesService.adopt({ ...account(), preferences: fromAnOlderServer as UserPreferences });

      expect(preferencesService.confirmMarkRead()).toBe(true);
    });

    it('asks again for the next account after a sign-out', () => {
      writer.result = false;
      const preferencesService = service();
      preferencesService.setConfirmMarkRead(false);

      preferencesService.reset();

      expect(preferencesService.confirmMarkRead()).toBe(true);
      expect(preferencesService.confirmMarkReadSaveFailed()).toBe(false);
    });
  });

  describe('the article link menu', () => {
    it('is off by default', () => {
      expect(service().articleLinkMenu()).toBe(false);
    });

    it('applies the value locally and writes only that preference through', () => {
      const preferencesService = service();

      preferencesService.setArticleLinkMenu(true);

      expect(preferencesService.articleLinkMenu()).toBe(true);
      expect(writer.written).toEqual([{ articleLinkMenu: true }]);
    });

    it('flags a failed write, keeping the local value', () => {
      writer.result = false;
      const preferencesService = service();

      preferencesService.setArticleLinkMenu(true);

      expect(preferencesService.articleLinkMenu()).toBe(true);
      expect(preferencesService.articleLinkMenuSaveFailed()).toBe(true);
    });

    it('adopts the account value', () => {
      const preferencesService = service();

      preferencesService.adopt(account({ articleLinkMenu: true }));

      expect(preferencesService.articleLinkMenu()).toBe(true);
    });

    it('stays off when an older server sends no value', () => {
      const preferencesService = service();
      preferencesService.setArticleLinkMenu(true);
      const fromAnOlderServer: Partial<UserPreferences> = account().preferences;
      delete fromAnOlderServer.articleLinkMenu;

      preferencesService.adopt({ ...account(), preferences: fromAnOlderServer as UserPreferences });

      expect(preferencesService.articleLinkMenu()).toBe(false);
    });

    it('is off again for the next account after a sign-out', () => {
      writer.result = false;
      const preferencesService = service();
      preferencesService.setArticleLinkMenu(true);

      preferencesService.reset();

      expect(preferencesService.articleLinkMenu()).toBe(false);
      expect(preferencesService.articleLinkMenuSaveFailed()).toBe(false);
    });
  });

  describe('hiding entries by trait (#3285)', () => {
    it('hides nothing by default', () => {
      expect(service().hiddenTraits()).toEqual({});
    });

    it('applies the value at once and writes only that trait through', () => {
      const preferencesService = service();

      const onSaved = jest.fn();
      preferencesService.setTraitHidden('youtube_short', true, onSaved);

      expect(preferencesService.hiddenTraits()).toEqual({ youtube_short: true });
      expect(writer.written).toEqual([{ hiddenTraits: { youtube_short: true } }]);
      expect(onSaved).toHaveBeenCalledTimes(1);
      expect(preferencesService.hiddenTraitsSaveFailed().youtube_short).toBe(false);
    });

    it('keeps the other traits the account sent', () => {
      const preferencesService = service();
      preferencesService.adopt(
        account({ hiddenTraits: { youtube_short: false, podcast: true } as HiddenTraits }),
      );

      preferencesService.setTraitHidden('youtube_short', true, jest.fn());

      expect(preferencesService.hiddenTraits()).toEqual({ youtube_short: true, podcast: true });
      expect(writer.written).toEqual([{ hiddenTraits: { youtube_short: true } }]);
    });

    it('flags a failed write, keeping the local value, and does not call it saved', () => {
      writer.result = false;
      const preferencesService = service();
      const onSaved = jest.fn();

      preferencesService.setTraitHidden('youtube_short', true, onSaved);

      expect(preferencesService.hiddenTraits()).toEqual({ youtube_short: true });
      expect(preferencesService.hiddenTraitsSaveFailed().youtube_short).toBe(true);
      expect(onSaved).not.toHaveBeenCalled();
    });

    it('adopts the account value', () => {
      const preferencesService = service();

      preferencesService.adopt(account({ hiddenTraits: { youtube_short: true } }));

      expect(preferencesService.hiddenTraits()).toEqual({ youtube_short: true });
    });

    it('hides nothing when an older server sends no value', () => {
      const preferencesService = service();
      preferencesService.setTraitHidden('youtube_short', true, jest.fn());
      const fromAnOlderServer: Partial<UserPreferences> = account().preferences;
      delete fromAnOlderServer.hiddenTraits;

      preferencesService.adopt({ ...account(), preferences: fromAnOlderServer as UserPreferences });

      expect(preferencesService.hiddenTraits()).toEqual({});
    });

    it('hides nothing for the next account after a sign-out', () => {
      writer.result = false;
      const preferencesService = service();
      preferencesService.setTraitHidden('youtube_short', true, jest.fn());

      preferencesService.reset();

      expect(preferencesService.hiddenTraits()).toEqual({});
      expect(preferencesService.hiddenTraitsSaveFailed()).toEqual({});
    });

    const podcast = 'podcast' as EntryTrait;

    it('keeps the failed save of one trait when another is saved', () => {
      const preferencesService = service();
      writer.result = false;
      preferencesService.setTraitHidden('youtube_short', true, jest.fn());

      writer.result = true;
      preferencesService.setTraitHidden(podcast, true, jest.fn());

      expect(preferencesService.hiddenTraitsSaveFailed()).toEqual({
        youtube_short: true,
        podcast: false,
      });
    });

    it('flags only the trait whose save failed', () => {
      const preferencesService = service();
      preferencesService.setTraitHidden('youtube_short', true, jest.fn());

      writer.result = false;
      preferencesService.setTraitHidden(podcast, true, jest.fn());

      expect(preferencesService.hiddenTraitsSaveFailed()).toEqual({
        youtube_short: false,
        podcast: true,
      });
    });

    it('forgets every failed save at a sign-out', () => {
      writer.result = false;
      const preferencesService = service();
      preferencesService.setTraitHidden('youtube_short', true, jest.fn());
      preferencesService.setTraitHidden(podcast, true, jest.fn());

      preferencesService.reset();

      expect(preferencesService.hiddenTraitsSaveFailed()).toEqual({});
    });
  });
});
