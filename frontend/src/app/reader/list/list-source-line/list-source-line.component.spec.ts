import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { LanguageService } from '../../../core/i18n/language.service';
import { ListDebug } from '../../state/list-debug';
import { ListSourceLineComponent } from './list-source-line.component';

const NOON_TODAY = new Date(2026, 11, 8, 12, 0);
const TODAY_0841 = new Date(2026, 11, 8, 8, 41).toISOString();
const TODAY_0842 = new Date(2026, 11, 8, 8, 42).toISOString();
const YESTERDAY_2105 = new Date(2026, 11, 7, 21, 5).toISOString();

const debug = (over: Partial<ListDebug> = {}): ListDebug => ({
  source: 'cache',
  builtAt: TODAY_0841,
  writtenAt: TODAY_0842,
  serverMs: 6,
  totalMs: 31,
  ...over,
});

function render(listDebug: ListDebug, language?: 'de'): string {
  TestBed.resetTestingModule();
  TestBed.configureTestingModule({
    imports: [ListSourceLineComponent, provideTranslocoTesting()],
  });
  if (language) TestBed.inject(LanguageService).adopt(language);
  const fixture = TestBed.createComponent(ListSourceLineComponent);
  fixture.componentRef.setInput('debug', listDebug);
  fixture.detectChanges();
  return (fixture.nativeElement as HTMLElement).textContent!.replace(/\s+/g, ' ').trim();
}

describe('ListSourceLineComponent', () => {
  beforeEach(() => {
    localStorage.clear();
    jest.useFakeTimers({ now: NOON_TODAY });
  });

  afterEach(() => jest.useRealTimers());

  it.each([
    ['cache', 'cache · built 08:41 · last written 08:42 · 6 ms server · 31 ms total'],
    ['database-cached', 'database · cached now · 6 ms server · 31 ms total'],
    ['database-not-stored', 'database · not cached this time · 6 ms server · 31 ms total'],
    ['database-uncached', "database · this list isn't cached · 6 ms server · 31 ms total"],
    ['database-cache-off', 'database · cache off · 6 ms server · 31 ms total'],
  ] as const)('says where a %s list came from and how long it took', (source, line) => {
    expect(render(debug({ source }))).toBe(line);
  });

  it('dates a time from another day', () => {
    expect(render(debug({ builtAt: YESTERDAY_2105 }))).toBe(
      'cache · built Dec 7, 21:05 · last written 08:42 · 6 ms server · 31 ms total',
    );
  });

  it('dashes a built time the cache does not know', () => {
    expect(render(debug({ builtAt: null }))).toBe(
      'cache · built — · last written 08:42 · 6 ms server · 31 ms total',
    );
  });

  it('dashes a server time the response did not carry', () => {
    expect(render(debug({ source: 'database-cache-off', serverMs: null }))).toBe(
      'database · cache off · — ms server · 31 ms total',
    );
  });

  it("formats in the reader's language", () => {
    expect(render(debug({ builtAt: YESTERDAY_2105, totalMs: 1204 }), 'de')).toBe(
      'Cache · erstellt 7. Dez., 21:05 · zuletzt geschrieben 08:42 · 6 ms Server · 1.204 ms gesamt',
    );
  });
});
