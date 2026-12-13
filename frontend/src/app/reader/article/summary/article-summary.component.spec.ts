import { ComponentFixture, TestBed } from '@angular/core/testing';
import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { Clipboard } from '@angular/cdk/clipboard';
import { Subject } from 'rxjs';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import { LiveAnnouncer } from '@angular/cdk/a11y';
import { API_BASE_URL } from '../../../core/api';
import { SummaryAvailabilityService } from '../../../core/summary-availability.service';
import { ToastService } from '../../../shared/toast/toast.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { EntryBodyService } from '../content/entry-body.service';
import { ReaderContentService } from '../content/reader-content.service';
import { ArticleSummaryActions } from './article-summary-actions';
import { ArticleSummaryApi } from './article-summary-api';
import { ArticleSummaryComponent, WORDED_SUMMARY_PROBLEMS } from './article-summary.component';
import { hasTranslation } from '../../../../testing/translation-keys';
import { SavedSummary, SummaryStreamEvent, SummaryTarget } from './summary.models';

const ENTRY_TARGET: SummaryTarget = { kind: 'entry', entryId: 7, source: 'reader' };
const LINK_TARGET: SummaryTarget = { kind: 'link', url: 'https://news.test/a', token: 'tok' };

const SAVED: SavedSummary = {
  text: 'The saved summary.',
  source: 'reader',
  model: 'Mistral Small',
  createdAt: '2026-12-12T10:00:00Z',
};

function wordsOf(count: number): string {
  return Array.from({ length: count }, (_, index) => `word${index}`).join(' ');
}

describe('ArticleSummaryComponent', () => {
  let fixture: ComponentFixture<ArticleSummaryComponent>;
  let source: StubArticlePageSource;
  let streams: Subject<SummaryStreamEvent>[];
  let generate: jest.Mock;
  let copy: jest.Mock;
  let toast: jest.Mock;
  let announce: jest.Mock;
  let keepEntrySummary: jest.Mock;
  let keepLinkSummary: jest.Mock;
  const offline = signal(false);

  beforeEach(() => {
    offline.set(false);
    streams = [];
    generate = jest.fn(() => {
      const stream = new Subject<SummaryStreamEvent>();
      streams.push(stream);
      return stream;
    });
    copy = jest.fn(() => true);
    toast = jest.fn();
    announce = jest.fn().mockResolvedValue(undefined);
    keepEntrySummary = jest.fn((_entryId: number, summary: SavedSummary) =>
      source.savedSummary.set(summary),
    );
    keepLinkSummary = jest.fn().mockResolvedValue(undefined);
    source = new StubArticlePageSource();
    source.summaryText.set(wordsOf(250));
    source.key.set('entry:7');
    source.summaryTarget.set(ENTRY_TARGET);
    TestBed.configureTestingModule({
      imports: [ArticleSummaryComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(offline),
        { provide: ARTICLE_PAGE_SOURCE, useValue: source },
        ArticleSummaryActions,
        { provide: ArticleSummaryApi, useValue: { generate } },
        { provide: Clipboard, useValue: { copy } },
        { provide: ToastService, useValue: { show: toast } },
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: LiveAnnouncer, useValue: { announce } },
        { provide: EntryBodyService, useValue: { keepSummary: keepEntrySummary } },
        { provide: ReaderContentService, useValue: { keepSummary: keepLinkSummary } },
      ],
    });
    summariesAvailable(true);
  });

  function summariesAvailable(available: boolean): void {
    TestBed.inject(SummaryAvailabilityService).apply({
      available,
      model: available ? 'Mistral Small' : null,
    });
  }

  function openEntry(entryId: number): void {
    source.key.set(`entry:${entryId}`);
    source.summaryTarget.set({ kind: 'entry', entryId, source: 'reader' });
  }

  function mount(): HTMLElement {
    fixture = TestBed.createComponent(ArticleSummaryComponent);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  function render(): HTMLElement {
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  const begin = () => {
    TestBed.inject(ArticleSummaryActions).generate();
    render();
  };
  const header = (element: HTMLElement) => element.querySelector<HTMLButtonElement>('.card .head');
  const summaryText = (element: HTMLElement) => element.querySelector('.card .text');
  const footerAction = (element: HTMLElement, label: string) =>
    Array.from(element.querySelectorAll<HTMLButtonElement>('.foot button')).find(
      (button) => button.textContent?.trim() === label,
    );

  it('opens and announces a summary whose stream ended before the card could look', () => {
    const element = mount();

    TestBed.inject(ArticleSummaryActions).generate();
    streams[0].next({ type: 'delta', text: 'The saved' });
    streams[0].next({ type: 'done', summary: SAVED });
    render();

    expect(element.querySelector('.card')!.classList.contains('collapsed')).toBe(false);
    expect(announce).toHaveBeenCalledTimes(1);
    expect(announce).toHaveBeenCalledWith('The saved summary.', 'polite');
  });

  it('lets a reader collapse a summary just written, and leaving and returning does not reopen it', () => {
    const element = mount();
    TestBed.inject(ArticleSummaryActions).generate();
    streams[0].next({ type: 'done', summary: SAVED });
    render();

    header(element)!.click();
    render();
    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');

    openEntry(8);
    render();
    openEntry(7);
    render();
    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');
  });

  it('does not reopen a summary written in a card that was left before it ended', () => {
    const element = mount();
    TestBed.inject(ArticleSummaryActions).generate();
    openEntry(8);
    render();
    streams[0].next({ type: 'done', summary: SAVED });
    source.savedSummary.set(SAVED);
    openEntry(7);
    render();

    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');
  });

  it('shows nothing before a summary exists', () => {
    expect(mount().children.length).toBe(0);
  });

  it('opens a summary written from the link expanded', () => {
    const element = mount();

    begin();
    streams[0].next({ type: 'delta', text: 'The saved' });
    streams[0].next({ type: 'done', summary: SAVED });
    render();

    expect(element.querySelector('.card')!.classList.contains('collapsed')).toBe(false);
    expect(summaryText(element)!.textContent!.trim()).toBe('The saved summary.');
  });

  it('takes the focus the vanished link held to the card it starts writing', () => {
    const element = mount();
    document.body.append(element);

    begin();
    render();

    expect(document.activeElement).toBe(element.querySelector('.card[aria-busy="true"]'));
    element.remove();
  });

  it('leaves the focus alone for a summary still being written when the reader comes back', () => {
    const element = mount();
    document.body.append(element);
    begin();
    openEntry(8);
    render();
    const elsewhere = document.createElement('button');
    document.body.append(elsewhere);
    elsewhere.focus();

    openEntry(7);
    render();
    render();

    expect(element.querySelector('.card[aria-busy="true"]')).not.toBeNull();
    expect(document.activeElement).toBe(elsewhere);
    elsewhere.remove();
    element.remove();
  });

  it('posts the shown text and streams the summary in, ending expanded', () => {
    const element = mount();

    begin();

    expect(generate).toHaveBeenCalledWith(
      ENTRY_TARGET,
      expect.stringMatching(/^word0 word1 .* word249$/),
    );
    expect(element.querySelector('.card')!.textContent).toContain('Writing summary…');

    streams[0].next({ type: 'delta', text: 'The new' });
    render();
    expect(summaryText(element)!.textContent).toContain('The new');
    expect(element.querySelector('.card .text .caret')).not.toBeNull();

    streams[0].next({ type: 'delta', text: 'The new summary' });
    streams[0].next({ type: 'done', summary: { ...SAVED, text: 'The new summary.' } });
    render();

    expect(header(element)!.textContent).toContain('AI summary');
    expect(header(element)!.getAttribute('aria-expanded')).toBe('true');
    expect(summaryText(element)!.textContent!.trim()).toBe('The new summary.');
    expect(element.querySelector('.card .text .caret')).toBeNull();
    expect(element.querySelector('.foot .model')!.textContent!.trim()).toBe('Mistral Small');
  });

  it('regenerates from the footer and copies the text to the clipboard', () => {
    const element = mount();
    begin();
    streams[0].next({ type: 'done', summary: SAVED });
    render();

    footerAction(element, 'Copy')!.click();
    expect(copy).toHaveBeenCalledWith('The saved summary.');
    expect(toast).toHaveBeenCalledWith(expect.objectContaining({ message: 'Summary copied' }));

    footerAction(element, 'Regenerate')!.click();
    render();
    expect(generate).toHaveBeenCalledTimes(2);
    expect(element.querySelector('.card')!.textContent).toContain('Writing summary…');
  });

  it('opens a saved summary collapsed and toggles it from its header row', () => {
    source.savedSummary.set(SAVED);
    const element = mount();

    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');
    expect(header(element)!.textContent).toContain('Mistral Small');
    expect(summaryText(element)).toBeNull();

    header(element)!.click();
    render();
    expect(header(element)!.getAttribute('aria-expanded')).toBe('true');
    expect(summaryText(element)!.textContent!.trim()).toBe('The saved summary.');

    header(element)!.click();
    render();
    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');
    expect(summaryText(element)).toBeNull();
    expect(generate).not.toHaveBeenCalled();
  });

  it('starts collapsed again when the article is opened anew', () => {
    source.savedSummary.set(SAVED);
    const element = mount();
    header(element)!.click();
    render();

    openEntry(8);
    render();
    openEntry(7);
    render();

    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');
  });

  it('goes on writing when another article opens, keeping the summary with the one it is of', () => {
    const element = mount();
    begin();

    openEntry(8);
    render();

    expect(streams[0].observed).toBe(true);
    expect(element.querySelector('.card')).toBeNull();
    expect(element.querySelector('.card')).toBeNull();

    streams[0].next({ type: 'done', summary: SAVED });
    render();

    expect(keepEntrySummary).toHaveBeenCalledWith(7, SAVED);
  });

  it('shows the summary still being written when the reader comes back to it', () => {
    const element = mount();
    begin();
    openEntry(8);
    render();
    streams[0].next({ type: 'delta', text: 'Written while away' });

    openEntry(7);
    render();

    expect(element.querySelector('.card')!.textContent).toContain('Writing summary…');
    expect(summaryText(element)!.textContent).toContain('Written while away');

    streams[0].next({ type: 'done', summary: SAVED });
    render();
    expect(header(element)!.getAttribute('aria-expanded')).toBe('true');
    expect(generate).toHaveBeenCalledTimes(1);
  });

  it('shows the saved summary, collapsed and without writing again, to a reader who comes back after it was written', () => {
    const element = mount();
    begin();
    openEntry(8);
    render();
    streams[0].next({ type: 'done', summary: SAVED });
    source.savedSummary.set(null);
    render();

    source.savedSummary.set(SAVED);
    openEntry(7);
    render();

    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');
    expect(header(element)!.textContent).toContain('AI summary');
    expect(generate).toHaveBeenCalledTimes(1);
  });

  it('shows no failure to a reader who comes back after the summary failed', () => {
    const element = mount();
    begin();
    openEntry(8);
    render();
    streams[0].next({
      type: 'error',
      problem: { type: 'summary_empty', title: 'The model wrote no summary', status: 502 },
    });

    openEntry(7);
    render();

    expect(element.querySelector('app-error-banner')).toBeNull();
    expect(element.querySelector('.card')).toBeNull();
  });

  it('marks the card busy while it writes and reads out only the finished summary', () => {
    const element = mount();
    begin();
    streams[0].next({ type: 'delta', text: 'The new' });
    render();

    const card = element.querySelector('.card')!;
    expect(card.getAttribute('aria-busy')).toBe('true');
    expect(card.hasAttribute('aria-live')).toBe(false);
    expect(announce).not.toHaveBeenCalled();

    streams[0].next({ type: 'done', summary: SAVED });
    render();

    expect(announce).toHaveBeenCalledWith('The saved summary.', 'polite');
  });

  it('reads out no saved summary the article opens on', () => {
    source.savedSummary.set(SAVED);
    mount();

    expect(announce).not.toHaveBeenCalled();
  });

  it('shows a saved summary with summaries switched off, without Regenerate', () => {
    summariesAvailable(false);
    source.savedSummary.set(SAVED);
    const element = mount();

    header(element)!.click();
    render();

    expect(summaryText(element)!.textContent!.trim()).toBe('The saved summary.');
    expect(footerAction(element, 'Copy')).toBeDefined();
    expect(footerAction(element, 'Regenerate')).toBeUndefined();
  });

  it('hides Regenerate offline', () => {
    offline.set(true);
    source.savedSummary.set(SAVED);
    const element = mount();
    header(element)!.click();
    render();

    expect(footerAction(element, 'Regenerate')).toBeUndefined();
  });

  it('turns a stream error into the failure banner, whose Retry writes again', () => {
    const element = mount();
    begin();
    streams[0].next({
      type: 'error',
      problem: { type: 'summary_empty', title: 'The model wrote no summary', status: 502 },
    });
    render();

    const banner = element.querySelector('app-error-banner')!;
    expect(banner.textContent).toContain('The model wrote no summary.');

    element.querySelector<HTMLButtonElement>('app-error-banner .action')!.click();
    render();
    expect(generate).toHaveBeenCalledTimes(2);
  });

  it('turns a refusal before the stream into the failure banner with Retry', () => {
    const element = mount();
    begin();
    streams[0].error(
      new HttpErrorResponse({
        status: 409,
        error: { type: 'summaries_unavailable', title: 'Summaries are unavailable', status: 409 },
      }),
    );
    render();

    const banner = element.querySelector('app-error-banner')!;
    expect(banner.textContent).toContain(
      'Summaries are switched off, or no connection can write them.',
    );
    expect(banner.querySelector('.action')!.textContent!.trim()).toBe('Retry');
  });

  it('words a problem it does not know generically, never by its title', () => {
    const element = mount();
    begin();
    streams[0].next({
      type: 'error',
      problem: { type: 'about:blank', title: 'Malformed summary stream', status: 0 },
    });
    render();

    const banner = element.querySelector('app-error-banner')!;
    expect(banner.textContent).toContain('The summary could not be written.');
    expect(banner.textContent).not.toContain('Malformed');
  });

  it('has words for every problem it maps', () => {
    const missing = [...WORDED_SUMMARY_PROBLEMS].filter(
      (type) => !hasTranslation(`reader.summary.problem.${type}`),
    );

    expect(missing).toEqual([]);
  });

  it('takes summaries as unavailable when they cannot be written any more, so Retry is offered no longer', () => {
    const element = mount();
    begin();
    streams[0].error(
      new HttpErrorResponse({ status: 409, error: { type: 'summaries_unavailable' } }),
    );
    render();

    expect(element.querySelector<HTMLButtonElement>('app-error-banner .action')!.disabled).toBe(
      true,
    );
  });

  it('keeps the summary it had above a failed Regenerate', () => {
    source.savedSummary.set(SAVED);
    const element = mount();
    header(element)!.click();
    render();

    footerAction(element, 'Regenerate')!.click();
    streams[0].next({
      type: 'error',
      problem: { type: 'ai_provider_busy', title: 'The AI provider is busy', status: 503 },
    });
    render();

    const banner = element.querySelector('app-error-banner')!;
    expect(banner.textContent).toContain('The AI provider is busy. Try again shortly.');
    expect(banner.compareDocumentPosition(element.querySelector('.card')!)).toBe(
      Node.DOCUMENT_POSITION_FOLLOWING,
    );
    expect(summaryText(element)!.textContent!.trim()).toBe('The saved summary.');
  });

  it('keeps a written summary, so the article reopens on it collapsed without writing again', () => {
    const element = mount();
    begin();
    streams[0].next({ type: 'done', summary: SAVED });
    render();

    expect(keepEntrySummary).toHaveBeenCalledWith(7, SAVED);

    openEntry(8);
    render();
    openEntry(7);
    render();

    expect(header(element)!.getAttribute('aria-expanded')).toBe('false');
    expect(generate).toHaveBeenCalledTimes(1);
  });

  it('keeps a regenerated summary in place of the one before', () => {
    source.savedSummary.set(SAVED);
    const element = mount();
    header(element)!.click();
    render();
    footerAction(element, 'Regenerate')!.click();
    const fresh = { ...SAVED, text: 'The fresh summary.' };
    streams[0].next({ type: 'done', summary: fresh });

    openEntry(8);
    render();
    openEntry(7);
    render();
    header(element)!.click();
    render();

    expect(keepEntrySummary).toHaveBeenCalledWith(7, fresh);
    expect(summaryText(element)!.textContent!.trim()).toBe('The fresh summary.');
  });

  it('shows no card for an article under two hundred words', () => {
    source.summaryText.set(wordsOf(150));

    expect(mount().children.length).toBe(0);
  });

  it('renders nothing with summaries unavailable and nothing saved', () => {
    summariesAvailable(false);

    expect(mount().children.length).toBe(0);
  });

  it('shows no card offline', () => {
    offline.set(true);

    expect(mount().children.length).toBe(0);
  });

  it('posts a link reader page by its signed address', () => {
    source.summaryTarget.set(LINK_TARGET);
    mount();

    begin();

    expect(generate).toHaveBeenCalledWith(LINK_TARGET, expect.stringContaining('word0'));
  });

  it('keeps a link summary with the link it is of', () => {
    source.summaryTarget.set(LINK_TARGET);
    mount();
    begin();

    streams[0].next({ type: 'done', summary: SAVED });

    expect(keepLinkSummary).toHaveBeenCalledWith(
      { url: 'https://news.test/a', token: 'tok' },
      SAVED,
    );
    expect(keepEntrySummary).not.toHaveBeenCalled();
  });
});
