import { HttpErrorResponse, HttpHeaders, HttpResponse } from '@angular/common/http';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { Subject } from 'rxjs';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { saveAs } from '../../core/download/save-as';
import { EpubExportDto, EpubExportsApi } from './epub-exports-api';
import { ListOrderService } from '../list/list-order.service';
import { EXPORT_FORMATS, ExportTarget } from './export-formats';
import { ExportDialogComponent } from './export-dialog.component';
import { ExportApi } from './export.api';

jest.mock('../../core/download/save-as', () => ({
  ...jest.requireActual('../../core/download/save-as'),
  saveAs: jest.fn(),
}));

describe('ExportDialogComponent', () => {
  const target: ExportTarget = { collection: 'kept', label: 12, title: 'Kept – Reading list' };
  let close: jest.Mock;
  let download: jest.Mock;
  let orderFor: jest.Mock;
  let queue: jest.Mock;

  function mount(data: ExportTarget = target) {
    close = jest.fn();
    orderFor = jest.fn(() => 'oldest');
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        { provide: DialogRef, useValue: { close } },
        { provide: DIALOG_DATA, useValue: data },
        { provide: ExportApi, useValue: { download } },
        { provide: EpubExportsApi, useValue: { queue } },
        provideRouter([{ path: '**', children: [] }]),
        { provide: ListOrderService, useValue: { orderFor } },
      ],
    });
    const fixture = TestBed.createComponent(ExportDialogComponent);
    fixture.detectChanges();
    return fixture;
  }

  function radios(fixture: ReturnType<typeof mount>): HTMLInputElement[] {
    return [...fixture.nativeElement.querySelectorAll('input[type="radio"]')];
  }

  function submit(fixture: ReturnType<typeof mount>): void {
    fixture.nativeElement.querySelector('button[type="submit"]').click();
    fixture.detectChanges();
  }

  beforeEach(() => jest.mocked(saveAs).mockClear());

  it('renders one radio per format with its name and description, the first checked', () => {
    download = jest.fn();
    const fixture = mount();

    const text: string = fixture.nativeElement.textContent;
    expect(radios(fixture)).toHaveLength(EXPORT_FORMATS.length);
    expect(radios(fixture).map((radio) => radio.checked)).toEqual([true, false, false]);
    expect(text).toContain('Bookmarks (HTML)');
    expect(text).toContain('Raindrop, Linkding, Wallabag or Pinboard');
    expect(text).toContain('Google Reader JSON');
    expect(text).toContain('FreshRSS subscribes');
  });

  it('marks the chosen card as selected and moves the mark when another is clicked', () => {
    download = jest.fn();
    const fixture = mount();
    const cards = (): HTMLLabelElement[] => [
      ...fixture.nativeElement.querySelectorAll('label.format'),
    ];
    const selected = () => cards().map((card) => card.querySelector('input')?.checked);

    expect(selected()).toEqual([true, false, false]);

    cards()[1].querySelector('input')?.click();
    fixture.detectChanges();

    expect(selected()).toEqual([false, true, false]);
  });

  it('names the target in the heading', () => {
    download = jest.fn();
    const fixture = mount();

    expect(fixture.nativeElement.querySelector('h2').textContent).toContain(
      'Export Kept – Reading list',
    );
  });

  it('downloads the chosen format in the list order, saves the named file and closes', () => {
    const answer = new Subject<HttpResponse<Blob>>();
    download = jest.fn(() => answer);
    const fixture = mount();
    const blob = new Blob(['{}']);

    radios(fixture)[1].click();
    fixture.detectChanges();
    submit(fixture);
    answer.next(
      new HttpResponse({
        body: blob,
        headers: new HttpHeaders({
          'Content-Disposition': 'attachment; filename="kept-starred.json"',
        }),
      }),
    );

    expect(orderFor).toHaveBeenCalledWith({ kind: 'kept', label: 12 });
    expect(download).toHaveBeenCalledWith(EXPORT_FORMATS[1], target, 'oldest');
    expect(saveAs).toHaveBeenCalledWith(blob, 'kept-starred.json');
    expect(close).toHaveBeenCalled();
  });

  it('falls back to the format file name without a Content-Disposition', () => {
    const answer = new Subject<HttpResponse<Blob>>();
    download = jest.fn(() => answer);
    const fixture = mount();

    submit(fixture);
    answer.next(new HttpResponse({ body: new Blob(['x']) }));

    expect(jest.mocked(saveAs).mock.calls[0][1]).toBe('bookmarks.html');
  });

  it('disables submit and refuses a second download while one runs', () => {
    download = jest.fn(() => new Subject<HttpResponse<Blob>>());
    const fixture = mount();

    submit(fixture);
    fixture.componentInstance.submit();

    expect(fixture.nativeElement.querySelector('button[type="submit"]').disabled).toBe(true);
    expect(download).toHaveBeenCalledTimes(1);
  });

  it('saves nothing when the dialog is destroyed mid-download', () => {
    const answer = new Subject<HttpResponse<Blob>>();
    download = jest.fn(() => answer);
    const fixture = mount();

    submit(fixture);
    fixture.destroy();
    answer.next(new HttpResponse({ body: new Blob(['x']) }));

    expect(saveAs).not.toHaveBeenCalled();
  });

  it('shows the detail of a problem blob and stays open', async () => {
    const answer = new Subject<HttpResponse<Blob>>();
    download = jest.fn(() => answer);
    const fixture = mount();
    const problem = new Blob([], { type: 'application/problem+json' });
    problem.text = jest.fn().mockResolvedValue(
      JSON.stringify({
        type: 'not_found',
        title: 'Not found',
        status: 404,
        detail: 'No such label.',
      }),
    );

    submit(fixture);
    answer.error(new HttpErrorResponse({ status: 404, error: problem }));
    await new Promise((resolve) => setTimeout(resolve));
    fixture.detectChanges();

    expect(fixture.nativeElement.textContent).toContain('No such label.');
    expect(fixture.nativeElement.textContent).not.toContain('[object Blob]');
    expect(close).not.toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('button[type="submit"]').disabled).toBe(false);
  });

  describe('EPUB', () => {
    type Answer = Subject<{ export: EpubExportDto }>;
    let answer: Answer;

    beforeEach(() => {
      download = jest.fn();
      answer = new Subject();
      queue = jest.fn(() => answer);
    });

    function pickEpub(fixture: ReturnType<typeof mount>): void {
      radios(fixture)[2].click();
      fixture.detectChanges();
    }

    function select(fixture: ReturnType<typeof mount>, id: string): HTMLSelectElement {
      return fixture.nativeElement.querySelector(`select#${id}`);
    }

    function choose(fixture: ReturnType<typeof mount>, id: string, value: string): void {
      const element = select(fixture, id);
      element.value = value;
      element.dispatchEvent(new Event('change'));
      fixture.detectChanges();
    }

    function shownOption(fixture: ReturnType<typeof mount>, id: string): string {
      return select(fixture, id).selectedOptions[0].textContent!.trim();
    }

    function optionTexts(fixture: ReturnType<typeof mount>, id: string): string[] {
      return [...select(fixture, id).options].map((option) => option.textContent!.trim());
    }

    function refuse(type: string, status: number, detail?: string): void {
      answer.error(
        new HttpErrorResponse({ status, error: { type, title: 'Refused', status, detail } }),
      );
    }

    async function settle(fixture: ReturnType<typeof mount>): Promise<void> {
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
    }

    it('offers the two choices only while EPUB is picked, outside the radio labels', () => {
      const fixture = mount();

      expect(fixture.nativeElement.querySelector('select')).toBeNull();
      pickEpub(fixture);

      expect(fixture.nativeElement.querySelectorAll('select')).toHaveLength(2);
      expect(fixture.nativeElement.querySelector('label.format select')).toBeNull();
      expect(select(fixture, 'export-max-age').labels?.[0].textContent).toContain(
        'Age of the articles',
      );
      expect(select(fixture, 'export-max-articles').labels?.[0].textContent).toContain('At most');
      expect(optionTexts(fixture, 'export-max-age')).toEqual([
        'last day',
        'last 7 days',
        'last 30 days',
        'any age',
      ]);
      expect(optionTexts(fixture, 'export-max-articles')).toEqual([
        '10 articles',
        '25 articles',
        '50 articles',
      ]);

      radios(fixture)[0].click();
      fixture.detectChanges();

      expect(fixture.nativeElement.querySelector('select')).toBeNull();
    });

    it('starts at 7 days and 25 articles, again after the dialog reopens', () => {
      const first = mount();
      pickEpub(first);

      expect(shownOption(first, 'export-max-age')).toBe('last 7 days');
      expect(shownOption(first, 'export-max-articles')).toBe('25 articles');

      choose(first, 'export-max-age', '30');
      choose(first, 'export-max-articles', '50');
      first.destroy();
      TestBed.resetTestingModule();
      const reopened = mount();
      pickEpub(reopened);

      expect(shownOption(reopened, 'export-max-age')).toBe('last 7 days');
      expect(shownOption(reopened, 'export-max-articles')).toBe('25 articles');
    });

    it('queues the preselected limits without downloading', () => {
      const fixture = mount();

      pickEpub(fixture);
      submit(fixture);

      expect(queue).toHaveBeenCalledWith(target, { maxAgeDays: 7, maxArticles: 25 });
      expect(download).not.toHaveBeenCalled();
    });

    it('queues null for any age and the chosen count', () => {
      const fixture = mount();

      pickEpub(fixture);
      choose(fixture, 'export-max-age', 'null');
      choose(fixture, 'export-max-articles', '10');
      submit(fixture);

      expect(queue).toHaveBeenCalledWith(target, { maxAgeDays: null, maxArticles: 10 });
    });

    it('shows the pending state and refuses a second request', () => {
      const fixture = mount();

      pickEpub(fixture);
      submit(fixture);
      fixture.componentInstance.submit();

      const button: HTMLButtonElement =
        fixture.nativeElement.querySelector('button[type="submit"]');
      expect(button.disabled).toBe(true);
      expect(button.querySelector('app-spinner')).not.toBeNull();
      expect(select(fixture, 'export-max-age').disabled).toBe(true);
      expect(select(fixture, 'export-max-articles').disabled).toBe(true);
      expect(queue).toHaveBeenCalledTimes(1);
    });

    it('replaces the formats by the focused message, the link and Close, saving nothing', () => {
      const fixture = mount();
      document.body.appendChild(fixture.nativeElement);

      pickEpub(fixture);
      submit(fixture);
      answer.next({ export: {} as EpubExportDto });
      fixture.detectChanges();

      const message: HTMLElement = fixture.nativeElement.querySelector('[role="status"]');
      expect(message.textContent).toContain('Your book is being prepared.');
      expect(document.activeElement).toBe(message);
      expect(radios(fixture)).toHaveLength(0);
      expect(fixture.nativeElement.querySelector('button[type="submit"]')).toBeNull();
      const link: HTMLAnchorElement = fixture.nativeElement.querySelector('a');
      expect(link.textContent).toContain('Open EPUB exports');
      expect(link.getAttribute('href')).toBe('/settings/epub-exports');
      expect(saveAs).not.toHaveBeenCalled();
      expect(close).not.toHaveBeenCalled();

      const buttons: HTMLButtonElement[] = [...fixture.nativeElement.querySelectorAll('button')];
      expect(buttons.map((button) => button.textContent!.trim())).toEqual(['Close']);
      buttons[0].click();
      expect(close).toHaveBeenCalledTimes(1);
      fixture.nativeElement.remove();
    });

    it('closes the dialog when the link is followed', () => {
      const fixture = mount();

      pickEpub(fixture);
      submit(fixture);
      answer.next({ export: {} as EpubExportDto });
      fixture.detectChanges();
      fixture.nativeElement.querySelector('a').click();

      expect(close).toHaveBeenCalled();
    });

    it.each([
      ['epub_export_empty', 422, 'No article in this list fits these limits.'],
      [
        'epub_exports_waiting',
        409,
        '25 exports are still waiting. Wait for one to finish, or delete one.',
      ],
    ])('explains %s in its own words and lets the user try again', async (type, status, text) => {
      const fixture = mount();

      pickEpub(fixture);
      submit(fixture);
      refuse(type, status, 'Server wording.');
      await settle(fixture);

      expect(fixture.nativeElement.textContent).toContain(text);
      expect(fixture.nativeElement.textContent).not.toContain('Server wording.');
      expect(fixture.nativeElement.querySelector('button[type="submit"]').disabled).toBe(false);
      expect(radios(fixture)).toHaveLength(EXPORT_FORMATS.length);
    });

    it('gives the focus back to the Export button after a refusal', async () => {
      const fixture = mount();
      document.body.appendChild(fixture.nativeElement);
      const button: HTMLButtonElement =
        fixture.nativeElement.querySelector('button[type="submit"]');

      pickEpub(fixture);
      submit(fixture);
      refuse('epub_export_empty', 422);
      await settle(fixture);

      expect(button.disabled).toBe(false);
      expect(document.activeElement).toBe(button);
      fixture.nativeElement.remove();
    });

    it('shows the detail of any other problem', async () => {
      const fixture = mount();

      pickEpub(fixture);
      submit(fixture);
      refuse('not_found', 404, 'No such label.');
      await settle(fixture);

      expect(fixture.nativeElement.textContent).toContain('No such label.');
    });

    it.each([
      ['the age', (fixture: ReturnType<typeof mount>) => choose(fixture, 'export-max-age', '30')],
      [
        'the count',
        (fixture: ReturnType<typeof mount>) => choose(fixture, 'export-max-articles', '10'),
      ],
      [
        'the format',
        (fixture: ReturnType<typeof mount>) => {
          radios(fixture)[0].click();
          fixture.detectChanges();
        },
      ],
    ])('drops the message when %s changes', async (_choice, change) => {
      const fixture = mount();

      pickEpub(fixture);
      submit(fixture);
      refuse('epub_export_empty', 422);
      await settle(fixture);
      expect(fixture.nativeElement.querySelector('[role="alert"]')).not.toBeNull();

      change(fixture);

      expect(fixture.nativeElement.querySelector('[role="alert"]')).toBeNull();
    });
  });
});
