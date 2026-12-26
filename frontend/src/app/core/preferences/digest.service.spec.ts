import { TestBed } from '@angular/core/testing';
import { Observable, of } from 'rxjs';
import { CurrentUser } from '../auth/auth.service';
import {
  DIGEST_WRITER,
  DigestConfig,
  DigestImageCheckResult,
  DigestTestMailResult,
  DigestWriter,
} from './digest-writer';
import { DigestService } from './digest.service';
import { SHARING_EVERYTHING } from './sharing';

class FakeWriter implements DigestWriter {
  written: DigestConfig[] = [];
  result = true;
  testMailDaysRequested: number[] = [];
  testMailResult: DigestTestMailResult = 'sent';

  write(config: DigestConfig): Observable<boolean> {
    this.written.push(config);
    return of(this.result);
  }

  sendTest(days: number): Observable<DigestTestMailResult> {
    this.testMailDaysRequested.push(days);
    return of(this.testMailResult);
  }

  checkImageAddress(): Observable<DigestImageCheckResult> {
    return of('works');
  }
}

const aDigestConfig = (over: Partial<DigestConfig> = {}): DigestConfig => ({
  enabled: false,
  cadence: 'daily',
  sendHour: 8,
  weekday: 1,
  format: 'html',
  imageDelivery: 'embedded',
  imageBaseUrl: null,
  ...over,
});

const WEEKLY_TEXT = aDigestConfig({
  enabled: true,
  cadence: 'weekly',
  sendHour: 20,
  weekday: 5,
  format: 'text',
});

const user = (digest: DigestConfig, timezone = 'UTC'): CurrentUser => ({
  id: 1,
  email: 'a@example.com',
  roles: [],
  status: 'active',
  createdAt: '2026-08-02T10:00:00+00:00',
  locale: 'en',
  trialEndsAt: null,
  preferences: {
    scrapeFallbackEnabled: false,
    digest: { ...digest, timezone, imageBaseUrlDefault: 'https://reader.example.com' },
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
    hideShorts: false,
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
});

describe('DigestService', () => {
  let writer: FakeWriter;

  const service = (): DigestService => TestBed.inject(DigestService);

  beforeEach(() => {
    writer = new FakeWriter();
    TestBed.configureTestingModule({
      providers: [{ provide: DIGEST_WRITER, useValue: writer }],
    });
  });

  it('defaults to disabled, daily, 8am, Monday, UTC, html with embedded images', () => {
    const digestService = service();

    expect(digestService.enabled()).toBe(false);
    expect(digestService.cadence()).toBe('daily');
    expect(digestService.sendHour()).toBe(8);
    expect(digestService.weekday()).toBe(1);
    expect(digestService.timezone()).toBe('UTC');
    expect(digestService.format()).toBe('html');
    expect(digestService.imageDelivery()).toBe('embedded');
    expect(digestService.imageBaseUrl()).toBeNull();
    expect(digestService.imageBaseUrlDefault()).toBe('');
  });

  it('applies a changed field locally and writes the full config through', () => {
    const digestService = service();

    digestService.setEnabled(true);

    expect(digestService.enabled()).toBe(true);
    expect(writer.written).toEqual([aDigestConfig({ enabled: true })]);
    expect(digestService.saveFailed()).toBe(false);
  });

  it('writes the full config for each field, not just the one that changed', () => {
    const digestService = service();

    digestService.setEnabled(true);
    digestService.setCadence('weekly');
    digestService.setSendHour(20);
    digestService.setWeekday(5);
    digestService.setFormat('text');

    expect(writer.written).toEqual([
      aDigestConfig({ enabled: true }),
      aDigestConfig({ enabled: true, cadence: 'weekly' }),
      aDigestConfig({ enabled: true, cadence: 'weekly', sendHour: 20 }),
      aDigestConfig({ enabled: true, cadence: 'weekly', sendHour: 20, weekday: 5 }),
      aDigestConfig({ enabled: true, cadence: 'weekly', sendHour: 20, weekday: 5, format: 'text' }),
    ]);
  });

  it('writes the full config when only the format changes', () => {
    const digestService = service();

    digestService.setFormat('text');

    expect(digestService.format()).toBe('text');
    expect(writer.written).toEqual([aDigestConfig({ format: 'text' })]);
  });

  it('writes the full config when only the image delivery changes', () => {
    const digestService = service();

    digestService.setImageDelivery('linked');

    expect(digestService.imageDelivery()).toBe('linked');
    expect(writer.written).toEqual([aDigestConfig({ imageDelivery: 'linked' })]);
  });

  it('writes the full config when only the image address changes', () => {
    const digestService = service();

    digestService.setImageBaseUrl('https://images.example.com');

    expect(digestService.imageBaseUrl()).toBe('https://images.example.com');
    expect(writer.written).toEqual([aDigestConfig({ imageBaseUrl: 'https://images.example.com' })]);
  });

  it('adopts where the images come from without writing it back', () => {
    const digestService = service();

    digestService.adopt(
      user(aDigestConfig({ imageDelivery: 'linked', imageBaseUrl: 'https://images.example.com' })),
    );

    expect(digestService.imageDelivery()).toBe('linked');
    expect(digestService.imageBaseUrl()).toBe('https://images.example.com');
    expect(digestService.imageBaseUrlDefault()).toBe('https://reader.example.com');
    expect(writer.written).toEqual([]);
  });

  it('adopts embedded images when the account does not say where they come from', () => {
    const digestService = service();
    const older: Partial<DigestConfig> = aDigestConfig();
    delete older.imageDelivery;
    delete older.imageBaseUrl;
    digestService.setImageDelivery('linked');
    digestService.setImageBaseUrl('https://images.example.com');

    digestService.adopt(user(older as DigestConfig));

    expect(digestService.imageDelivery()).toBe('embedded');
    expect(digestService.imageBaseUrl()).toBeNull();
  });

  it('flags a failed write without reverting the local value', () => {
    writer.result = false;
    const digestService = service();

    digestService.setEnabled(true);

    expect(digestService.enabled()).toBe(true);
    expect(digestService.saveFailed()).toBe(true);
  });

  it('adopts the account values without writing them back', () => {
    const digestService = service();

    digestService.adopt(user(WEEKLY_TEXT, 'Europe/Berlin'));

    expect(digestService.enabled()).toBe(true);
    expect(digestService.cadence()).toBe('weekly');
    expect(digestService.sendHour()).toBe(20);
    expect(digestService.weekday()).toBe(5);
    expect(digestService.timezone()).toBe('Europe/Berlin');
    expect(digestService.format()).toBe('text');
    expect(writer.written).toEqual([]);
  });

  it('adopts defaults without throwing when preferences.digest is missing', () => {
    const digestService = service();
    const malformedUser = {
      ...user(WEEKLY_TEXT, 'Europe/Berlin'),
      preferences: { scrapeFallbackEnabled: false } as unknown as CurrentUser['preferences'],
    };

    expect(() => digestService.adopt(malformedUser)).not.toThrow();

    expect(digestService.enabled()).toBe(false);
    expect(digestService.cadence()).toBe('daily');
    expect(digestService.sendHour()).toBe(8);
    expect(digestService.weekday()).toBe(1);
    expect(digestService.timezone()).toBe('UTC');
    expect(digestService.format()).toBe('html');
    expect(writer.written).toEqual([]);
  });

  it('resets to defaults', () => {
    const digestService = service();
    digestService.adopt(
      user(
        { ...WEEKLY_TEXT, imageDelivery: 'linked', imageBaseUrl: 'https://images.example.com' },
        'Europe/Berlin',
      ),
    );

    digestService.reset();

    expect(digestService.enabled()).toBe(false);
    expect(digestService.cadence()).toBe('daily');
    expect(digestService.sendHour()).toBe(8);
    expect(digestService.weekday()).toBe(1);
    expect(digestService.timezone()).toBe('UTC');
    expect(digestService.format()).toBe('html');
    expect(digestService.imageDelivery()).toBe('embedded');
    expect(digestService.imageBaseUrl()).toBeNull();
    expect(digestService.imageBaseUrlDefault()).toBe('');
    expect(digestService.saveFailed()).toBe(false);
  });

  it('forwards sendTest to the writer with the requested days', () => {
    writer.testMailResult = 'empty';
    const digestService = service();

    let result: DigestTestMailResult | undefined;
    digestService.sendTest(14).subscribe((mailResult) => (result = mailResult));

    expect(writer.testMailDaysRequested).toEqual([14]);
    expect(result).toBe('empty');
  });
});
