import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { signal } from '@angular/core';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import { API_BASE_URL } from '../../../core/api';
import { SummaryAvailabilityService } from '../../../core/summary-availability.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { EntryBodyService } from '../content/entry-body.service';
import { ReaderContentService } from '../content/reader-content.service';
import { ArticleSummaryActions } from './article-summary-actions';
import { SummaryLinkComponent } from './summary-link.component';
import { SummaryStream, SummaryStreams } from './summary-streams';
import { SavedSummary, SummaryTarget } from './summary.models';

const TARGET: SummaryTarget = { kind: 'entry', entryId: 7, source: 'reader' };
const SAVED: SavedSummary = {
  text: 'The saved summary.',
  source: 'reader',
  model: 'Mistral Small',
  createdAt: '2026-12-12T10:00:00Z',
};

function wordsOf(count: number): string {
  return Array.from({ length: count }, (_, index) => `word${index}`).join(' ');
}

describe('SummaryLinkComponent', () => {
  let fixture: ComponentFixture<SummaryLinkComponent>;
  let source: StubArticlePageSource;
  let generate: jest.Mock;
  let streamState: SummaryStream | null;
  const offline = signal(false);

  beforeEach(() => {
    offline.set(false);
    streamState = null;
    generate = jest.fn();
    source = new StubArticlePageSource();
    source.summaryText.set(wordsOf(250));
    source.summaryTarget.set(TARGET);
    TestBed.configureTestingModule({
      imports: [SummaryLinkComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(offline),
        { provide: ARTICLE_PAGE_SOURCE, useValue: source },
        { provide: SummaryStreams, useValue: { state: () => streamState, generate } },
        ArticleSummaryActions,
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: EntryBodyService, useValue: { keepSummary: jest.fn() } },
        { provide: ReaderContentService, useValue: { keepSummary: jest.fn() } },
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

  function mount(): HTMLElement {
    fixture = TestBed.createComponent(SummaryLinkComponent);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  const link = (element: HTMLElement) => element.querySelector<HTMLButtonElement>('.summary-link');

  it('offers the link when a summary can be written and none exists', () => {
    const element = mount();

    expect(link(element)!.textContent).toContain('Summary');
    expect(link(element)!.textContent).not.toContain('Mistral');
  });

  it('writes a summary on a tap', () => {
    link(mount())!.click();

    expect(generate).toHaveBeenCalledTimes(1);
    expect(generate).toHaveBeenCalledWith(TARGET, source.summaryText(), expect.any(Function));
  });

  it('hides the link with a saved summary', () => {
    source.savedSummary.set(SAVED);

    expect(link(mount())).toBeNull();
  });

  it('hides the link while a summary is being written', () => {
    streamState = { kind: 'writing', text: '' };

    expect(link(mount())).toBeNull();
  });

  it('hides the link after a failed write', () => {
    streamState = { kind: 'failed', problem: null };

    expect(link(mount())).toBeNull();
  });

  it('hides the link offline', () => {
    offline.set(true);

    expect(link(mount())).toBeNull();
  });

  it('hides the link with summaries switched off', () => {
    summariesAvailable(false);

    expect(link(mount())).toBeNull();
  });

  it('hides the link under 200 words', () => {
    source.summaryText.set(wordsOf(150));

    expect(link(mount())).toBeNull();
  });
});
