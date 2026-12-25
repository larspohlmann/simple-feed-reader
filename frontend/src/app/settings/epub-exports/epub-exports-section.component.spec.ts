import { HttpHeaders, provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { TranslocoService } from '@jsverse/transloco';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { API_BASE_URL } from '../../core/api';
import { saveAs } from '../../core/download/save-as';
import { LanguageService } from '../../core/i18n/language.service';
import { EpubExportDto } from '../../reader/export/epub-exports-api';
import { EpubExportsSectionComponent } from './epub-exports-section.component';

jest.mock('../../core/download/save-as', () => ({
  ...jest.requireActual('../../core/download/save-as'),
  saveAs: jest.fn(),
}));

const URL = '/api/exports/epub';

function anExport(over: Partial<EpubExportDto> = {}): EpubExportDto {
  return {
    id: 1,
    name: 'Tech',
    status: 'ready',
    articleCount: 25,
    preparedCount: 25,
    sizeBytes: 4_404_019,
    createdAt: new Date().toISOString(),
    ...over,
  };
}

describe('EpubExportsSectionComponent', () => {
  let http: HttpTestingController;
  let fixture: ComponentFixture<EpubExportsSectionComponent>;

  function mount(): void {
    fixture = TestBed.createComponent(EpubExportsSectionComponent);
    fixture.detectChanges();
  }

  function mountWith(exports: EpubExportDto[]): void {
    mount();
    http.expectOne(URL).flush({ exports });
    fixture.detectChanges();
  }

  const root = (): HTMLElement => fixture.nativeElement as HTMLElement;
  const rows = (): HTMLElement[] => [
    ...root().querySelectorAll<HTMLElement>('[data-testid="epub-export-row"]'),
  ];
  const textOf = (element: Element | null): string =>
    (element?.textContent ?? '').replace(/\s+/g, ' ').trim();
  const statusOf = (row: HTMLElement): string =>
    textOf(row.querySelector('[data-testid="epub-export-status"]'));
  const buttonsOf = (row: HTMLElement): string[] =>
    [...row.querySelectorAll('button')].map((button) => button.getAttribute('aria-label') ?? '');
  const button = (name: string): HTMLButtonElement =>
    root().querySelector<HTMLButtonElement>(`button[aria-label="${name}"]`)!;
  const press = (name: string): void => {
    button(name).click();
    fixture.detectChanges();
  };

  beforeEach(() => {
    jest.mocked(saveAs).mockClear();
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: '' },
      ],
    });
    http = TestBed.inject(HttpTestingController);
  });

  afterEach(() => {
    fixture.destroy();
    http.verify();
    localStorage.clear();
  });

  it.each([
    ['queued', 'Queued', ['Delete Tech']],
    ['preparing', 'Preparing 8 of 25', ['Delete Tech']],
    ['ready', '4.2 MB', ['Download Tech', 'Delete Tech']],
    ['failed', 'Failed', ['Retry Tech', 'Delete Tech']],
  ] as const)('shows a %s export as "%s" with its buttons', (status, text, buttons) => {
    mountWith([anExport({ status, preparedCount: 8 })]);

    expect(statusOf(rows()[0])).toBe(text);
    expect(buttonsOf(rows()[0])).toEqual(buttons);
  });

  it('names each export with its articles and date, in the order the server sent', () => {
    mountWith([anExport({ id: 2, name: 'Reading list', articleCount: 1 }), anExport()]);

    expect(rows().map((row) => textOf(row.querySelector('.row-title')))).toEqual([
      'Reading list',
      'Tech',
    ]);
    expect(textOf(rows()[0].querySelector('.row-desc'))).toMatch(/^1 article · today \d\d:\d\d$/);
    expect(textOf(rows()[1].querySelector('.row-desc'))).toMatch(/^25 articles · today /);
  });

  it('writes the size and the date in the language of the app', () => {
    mountWith([anExport()]);

    TestBed.inject(TranslocoService).setActiveLang('de');
    TestBed.inject(LanguageService).lang.set('de');
    fixture.detectChanges();

    expect(statusOf(rows()[0])).toBe('4,2 MB');
    expect(textOf(rows()[0].querySelector('.row-desc'))).toMatch(/^25 Artikel · heute /);
  });

  it('keeps status changes from being announced on every poll', () => {
    mountWith([anExport({ status: 'preparing' })]);

    expect(root().querySelector('[aria-live], [role="status"]')).toBeNull();
  });

  it('says where to start only once the list has loaded empty', () => {
    mount();
    expect(root().textContent).not.toContain('No exports yet.');

    http.expectOne(URL).flush({ exports: [] });
    fixture.detectChanges();

    expect(root().textContent).toContain(
      'No exports yet. Choose Export in the ⋯ menu of a label, Favorites or Kept.',
    );
  });

  it('shows a failed load and not the empty text', () => {
    mount();
    http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    expect(root().querySelector('app-error-banner')).not.toBeNull();
    expect(root().textContent).not.toContain('No exports yet.');
  });

  it('loads again from the banner of a failed load', () => {
    mount();
    http.expectOne(URL).flush(null, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    const retry = root().querySelector<HTMLButtonElement>('app-error-banner button')!;
    expect(textOf(retry)).toBe('Retry');
    retry.click();
    http.expectOne(URL).flush({ exports: [anExport()] });
    fixture.detectChanges();

    expect(root().querySelector('app-error-banner')).toBeNull();
    expect(rows()).toHaveLength(1);
  });

  it('offers no Retry for a refused action', () => {
    mountWith([anExport()]);

    press('Delete Tech');
    http
      .expectOne({ method: 'DELETE', url: `${URL}/1` })
      .flush(null, { status: 502, statusText: 'Bad Gateway' });
    fixture.detectChanges();

    expect(root().querySelector('app-error-banner button')).toBeNull();
  });

  describe('keeps the focus', () => {
    const pressFocused = (name: string): void => {
      button(name).focus();
      press(name);
    };

    beforeEach(() => {
      mountWith([
        anExport({ id: 3, name: 'New', status: 'failed' }),
        anExport({ id: 2, name: 'Middle' }),
        anExport({ id: 1, name: 'Old' }),
      ]);
      document.body.appendChild(root());
    });

    afterEach(() => {
      root().remove();
      http.match(() => true);
    });

    it('on the next row’s Delete button after a deletion', () => {
      pressFocused('Delete Middle');

      expect(document.activeElement).toBe(button('Delete Old'));
    });

    it('on the previous row’s after the last one, and on the group after the only one', () => {
      pressFocused('Delete Old');
      expect(document.activeElement).toBe(button('Delete Middle'));

      pressFocused('Delete Middle');
      expect(document.activeElement).toBe(button('Delete New'));

      pressFocused('Delete New');
      expect(document.activeElement).toBe(root().querySelector('app-settings-group'));
    });

    it('on the same row’s Delete button once a retry is accepted', () => {
      pressFocused('Retry New');
      expect(document.activeElement).not.toBe(button('Delete New'));

      http
        .expectOne({ method: 'POST', url: `${URL}/3/retry` })
        .flush({ export: anExport({ id: 3, name: 'New', status: 'queued' }) });
      fixture.detectChanges();

      expect(document.activeElement).toBe(button('Delete New'));
    });

    it('where the user took it while a retry was out', () => {
      pressFocused('Retry New');
      button('Download Old').focus();

      http
        .expectOne({ method: 'POST', url: `${URL}/3/retry` })
        .flush({ export: anExport({ id: 3, name: 'New', status: 'queued' }) });
      fixture.detectChanges();

      expect(document.activeElement).toBe(button('Download Old'));
    });
  });

  it('removes a row at once and brings it back with the message when refused', () => {
    mountWith([anExport()]);

    press('Delete Tech');
    expect(rows()).toHaveLength(0);
    http
      .expectOne({ method: 'DELETE', url: `${URL}/1` })
      .flush(
        { type: 'about:blank', title: 'Not now.' },
        { status: 500, statusText: 'Server Error' },
      );
    fixture.detectChanges();

    expect(rows()).toHaveLength(1);
    expect(textOf(root().querySelector('app-error-banner'))).toBe('Not now.');
  });

  it('retries from the row', () => {
    mountWith([anExport({ status: 'failed' })]);

    press('Retry Tech');
    http
      .expectOne({ method: 'POST', url: `${URL}/1/retry` })
      .flush({ export: anExport({ status: 'queued' }) });
    fixture.detectChanges();

    expect(statusOf(rows()[0])).toBe('Queued');
  });

  it('downloads one at a time per export, under the server’s file name', () => {
    mountWith([anExport(), anExport({ id: 2, name: 'Longreads' })]);

    press('Download Tech');
    press('Download Tech');

    expect(button('Download Tech').disabled).toBe(true);
    expect(button('Download Tech').querySelector('app-spinner')).not.toBeNull();
    expect(button('Download Longreads').disabled).toBe(false);
    const blob = new Blob(['book']);
    http.expectOne(`${URL}/1/file`).flush(blob, {
      headers: new HttpHeaders({
        'Content-Disposition': 'attachment; filename=Tech-2026-12-25.epub',
      }),
    });
    fixture.detectChanges();

    expect(saveAs).toHaveBeenCalledWith(blob, 'Tech-2026-12-25.epub');
    expect(button('Download Tech').disabled).toBe(false);
  });

  it('shows the server’s text for a missing book and loads the list again', async () => {
    mountWith([anExport()]);

    press('Download Tech');
    const problem = { type: 'about:blank', title: 'Not Found', detail: 'This book is gone.' };
    http
      .expectOne(`${URL}/1/file`)
      .flush(new Blob([JSON.stringify(problem)]), { status: 404, statusText: 'Not Found' });
    await new Promise((resolve) => setTimeout(resolve, 20));
    fixture.detectChanges();

    expect(textOf(root().querySelector('app-error-banner'))).toBe('This book is gone.');
    expect(rows()).toHaveLength(1);
    http.expectOne(URL).flush({ exports: [] });
  });
});
