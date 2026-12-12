import { TestBed } from '@angular/core/testing';
import { HttpErrorResponse } from '@angular/common/http';
import { Subject } from 'rxjs';
import { TokenStore } from '../../../core/auth/token.store';
import {
  NO_SUMMARY_AVAILABILITY,
  SummaryAvailabilityService,
} from '../../../core/summary-availability.service';
import { ArticleSummaryApi } from './article-summary-api';
import { SummaryStreams, summaryStreamKey } from './summary-streams';
import { SavedSummary, SummaryStreamEvent, SummaryTarget } from './summary.models';

const ENTRY: SummaryTarget = { kind: 'entry', entryId: 7, source: 'reader' };
const LINK: SummaryTarget = { kind: 'link', url: 'https://news.test/a', token: 'tok' };

const SAVED: SavedSummary = {
  text: 'The saved summary.',
  source: 'reader',
  model: 'Mistral Small',
  createdAt: '2026-12-12T10:00:00Z',
};

describe('SummaryStreams', () => {
  let streams: SummaryStreams;
  let answers: Subject<SummaryStreamEvent>[];
  let generate: jest.Mock;
  let apply: jest.Mock;
  let tokens: TokenStore;

  beforeEach(() => {
    answers = [];
    generate = jest.fn(() => {
      const answer = new Subject<SummaryStreamEvent>();
      answers.push(answer);
      return answer;
    });
    apply = jest.fn();
    TestBed.configureTestingModule({
      providers: [
        { provide: ArticleSummaryApi, useValue: { generate } },
        { provide: SummaryAvailabilityService, useValue: { apply } },
      ],
    });
    tokens = TestBed.inject(TokenStore);
    tokens.set('user-a.jwt');
    streams = TestBed.inject(SummaryStreams);
  });

  it('keys an entry by its id and a link by its address', () => {
    expect(summaryStreamKey(ENTRY)).toBe('entry-7');
    expect(summaryStreamKey({ ...ENTRY, source: 'original' })).toBe('entry-7');
    expect(summaryStreamKey(LINK)).toBe('link-https://news.test/a');
  });

  it('shows the text as it grows, then the summary, which it keeps through the target it began with', () => {
    const keep = jest.fn();
    streams.generate(ENTRY, 'The text.', keep);

    expect(generate).toHaveBeenCalledWith(ENTRY, 'The text.');
    expect(streams.state('entry-7')).toEqual({ kind: 'writing', text: '' });

    answers[0].next({ type: 'delta', text: 'The new' });
    expect(streams.state('entry-7')).toEqual({ kind: 'writing', text: 'The new' });

    answers[0].next({ type: 'done', summary: SAVED });
    expect(keep).toHaveBeenCalledWith(SAVED);
    expect(streams.state('entry-7')).toEqual({ kind: 'done', summary: SAVED });
    expect(answers[0].observed).toBe(false);
  });

  it('writes one summary per article at a time', () => {
    streams.generate(ENTRY, 'The text.', jest.fn());
    streams.generate({ ...ENTRY, source: 'original' }, 'Other text.', jest.fn());

    expect(generate).toHaveBeenCalledTimes(1);
  });

  it('writes summaries of different articles side by side', () => {
    streams.generate(ENTRY, 'The text.', jest.fn());
    streams.generate(LINK, 'The page.', jest.fn());

    expect(generate).toHaveBeenCalledTimes(2);
    expect(streams.state('link-https://news.test/a')).toEqual({ kind: 'writing', text: '' });
  });

  it('writes again once the last one ended', () => {
    streams.generate(ENTRY, 'The text.', jest.fn());
    answers[0].next({ type: 'done', summary: SAVED });

    streams.generate(ENTRY, 'The text.', jest.fn());

    expect(generate).toHaveBeenCalledTimes(2);
  });

  it('turns a stream error, a refusal and a stream that ends unfinished into a failure', () => {
    const problem = { type: 'summary_empty', title: 'The model wrote no summary', status: 502 };
    streams.generate(ENTRY, 'The text.', jest.fn());
    answers[0].next({ type: 'error', problem });
    expect(streams.state('entry-7')).toEqual({ kind: 'failed', problem });
    expect(answers[0].observed).toBe(false);

    streams.generate(ENTRY, 'The text.', jest.fn());
    answers[1].error(
      new HttpErrorResponse({
        status: 429,
        error: { type: 'rate_limited', title: 'Too many', status: 429 },
      }),
    );
    expect(streams.state('entry-7')).toEqual({
      kind: 'failed',
      problem: expect.objectContaining({ type: 'rate_limited' }),
    });

    streams.generate(ENTRY, 'The text.', jest.fn());
    answers[2].next({ type: 'delta', text: 'Half' });
    answers[2].complete();
    expect(streams.state('entry-7')).toEqual({ kind: 'failed', problem: null });
    expect(apply).not.toHaveBeenCalled();
  });

  it('takes summaries as unavailable when the server says they can no longer be written', () => {
    streams.generate(ENTRY, 'The text.', jest.fn());
    answers[0].error(
      new HttpErrorResponse({ status: 409, error: { type: 'summaries_unavailable', status: 409 } }),
    );

    expect(apply).toHaveBeenCalledWith(NO_SUMMARY_AVAILABILITY);
  });

  it('lets go of an ended stream but never of one still writing', () => {
    streams.generate(ENTRY, 'The text.', jest.fn());
    streams.release('entry-7');
    expect(streams.state('entry-7')).toEqual({ kind: 'writing', text: '' });

    answers[0].next({ type: 'done', summary: SAVED });
    streams.release('entry-7');
    expect(streams.state('entry-7')).toBeNull();
  });

  it('drops every stream when the signed-in identity changes, keeping nothing for the next account', () => {
    const keep = jest.fn();
    streams.generate(ENTRY, 'The text.', keep);

    tokens.set('user-b.jwt');
    TestBed.tick();

    expect(answers[0].observed).toBe(false);
    expect(streams.state('entry-7')).toBeNull();
    answers[0].next({ type: 'done', summary: SAVED });
    expect(keep).not.toHaveBeenCalled();
  });
});
