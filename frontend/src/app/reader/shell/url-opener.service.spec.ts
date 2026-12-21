import { HttpErrorResponse } from '@angular/common/http';
import { Location } from '@angular/common';
import { Component, inject } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { RouterTestingHarness } from '@angular/router/testing';
import { Subject } from 'rxjs';
import { A_READER_TOKEN } from '../../../testing/entry-testing';
import { TokenStore } from '../../core/auth/token.store';
import { Problem } from '../../core/problem';
import { ToastService } from '../../shared/toast/toast.service';
import { OpenedUrl, OpenedPageApi } from '../opened-page-api';
import { RelatedTrail } from '../article/related-articles/related-trail';
import { UrlOpener } from './url-opener.service';

@Component({ template: '', providers: [RelatedTrail, UrlOpener] })
class ReaderStubComponent {
  readonly opener = inject(UrlOpener);
  readonly trail = inject(RelatedTrail);
}

@Component({ template: '' })
class OtherPageStubComponent {}

const PAGE_URL = 'https://example.com/a?id=7&x=a%20b#part';
const OTHER_URL = 'https://example.com/other';
const ENTRY_ANSWER: OpenedUrl = { entryId: 12, link: null };
const LINK_ANSWER: OpenedUrl = {
  entryId: null,
  link: { url: PAGE_URL, readerToken: A_READER_TOKEN },
};
const LINK_PARAM = `${A_READER_TOKEN}~${PAGE_URL}`;
const REFUSED: Problem = {
  type: 'validation_error',
  title: 'Validation failed',
  status: 422,
  errors: { url: ['This URL is not valid.'] },
};

const openAddress = (url: string): string => `/?open=${encodeURIComponent(url)}`;

describe('UrlOpener', () => {
  let answers: Subject<OpenedUrl>[];
  let openUrl: jest.Mock;
  let showProblem: jest.Mock;
  let navigate: jest.SpyInstance;
  let harness: RouterTestingHarness;

  const readParams = (): Record<string, string> =>
    TestBed.inject(Router).parseUrl(TestBed.inject(Location).path()).queryParams;

  const visit = (url: string): Promise<unknown> => harness.navigateByUrl(url);

  /** The route effect belongs to the reader component, so it runs with its change detection. */
  const settle = async (): Promise<void> => {
    await harness.fixture.whenStable();
    harness.detectChanges();
    await harness.fixture.whenStable();
  };

  const mergeParams = async (queryParams: Record<string, string | null>): Promise<void> => {
    await TestBed.inject(Router).navigate([], { queryParams, queryParamsHandling: 'merge' });
    await settle();
    navigate.mockClear();
  };

  const answer = async (index: number, opened: OpenedUrl): Promise<void> => {
    answers[index].next(opened);
    answers[index].complete();
    await settle();
  };

  const refuse = async (index: number, status = 422): Promise<void> => {
    answers[index].error(new HttpErrorResponse({ status, error: { ...REFUSED, status } }));
    await settle();
  };

  const goBack = async (): Promise<void> => {
    TestBed.inject(Location).back();
    await settle();
  };

  beforeEach(async () => {
    localStorage.setItem('sfr.jwt', 'signed.in.token');
    answers = [];
    openUrl = jest.fn(() => {
      const pending = new Subject<OpenedUrl>();
      answers.push(pending);
      return pending;
    });
    showProblem = jest.fn();
    TestBed.configureTestingModule({
      providers: [
        provideRouter([
          { path: '', component: ReaderStubComponent },
          { path: 'settings', component: OtherPageStubComponent },
        ]),
        { provide: OpenedPageApi, useValue: { openUrl } },
        { provide: ToastService, useValue: { showProblem } },
      ],
    });
    TestBed.inject(Router).initialNavigation();
    navigate = jest.spyOn(TestBed.inject(Router), 'navigate');
    harness = await RouterTestingHarness.create();
  });

  afterEach(() => localStorage.clear());

  describe('open()', () => {
    const openFromList = async (): Promise<{ completed: jest.Mock; failed: jest.Mock }> => {
      const reader = await harness.navigateByUrl('/?tag=3', ReaderStubComponent);
      const outcome = { completed: jest.fn(), failed: jest.fn() };
      reader.opener
        .open(PAGE_URL)
        .subscribe({ complete: outcome.completed, error: outcome.failed });
      return outcome;
    };

    it('opens an own entry over the list and completes', async () => {
      const { completed } = await openFromList();
      await answer(0, ENTRY_ANSWER);

      expect(openUrl).toHaveBeenCalledWith(PAGE_URL);
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({
          queryParams: { entry: '12', link: null, open: null },
          queryParamsHandling: 'merge',
        }),
      );
      expect(readParams()).toEqual({ tag: '3', entry: '12' });
      expect(completed).toHaveBeenCalled();
    });

    it('opens any other page in the link reader, with back returning to the list', async () => {
      await openFromList();
      await answer(0, LINK_ANSWER);

      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { link: LINK_PARAM, entry: null, open: null } }),
      );
      expect(readParams()).toEqual({ tag: '3', link: LINK_PARAM });

      await goBack();

      expect(readParams()).toEqual({ tag: '3' });
    });

    it('hands a refusal to the caller and shows nothing itself', async () => {
      const { failed } = await openFromList();
      await refuse(0);

      expect(failed).toHaveBeenCalledWith(expect.objectContaining(REFUSED));
      expect(showProblem).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
    });

    it.each<[string, () => Promise<void>]>([
      ['answer', () => answer(0, ENTRY_ANSWER)],
      ['refusal', () => refuse(0, 401)],
    ])('only completes when the %s comes after signing out', async (_outcome, arrive) => {
      const { completed, failed } = await openFromList();
      TestBed.inject(TokenStore).clear();
      await arrive();

      expect(navigate).not.toHaveBeenCalled();
      expect(failed).not.toHaveBeenCalled();
      expect(completed).toHaveBeenCalled();
    });

    it('drops the page the address is still asking for', async () => {
      const reader = await harness.navigateByUrl(openAddress(OTHER_URL), ReaderStubComponent);
      reader.opener.open(PAGE_URL).subscribe();
      await answer(1, LINK_ANSWER);
      await answer(0, ENTRY_ANSWER);

      expect(openUrl.mock.calls).toEqual([[OTHER_URL], [PAGE_URL]]);
      expect(navigate).toHaveBeenCalledTimes(1);
      expect(readParams()).toEqual({ link: LINK_PARAM });
    });
  });

  describe('openFromArticle()', () => {
    const OWN_LINK_PARAM = `${A_READER_TOKEN}~${OTHER_URL}`;

    const openFrom = async (
      url: string,
    ): Promise<{ reader: ReaderStubComponent; completed: jest.Mock; failed: jest.Mock }> => {
      const reader = await harness.navigateByUrl(url, ReaderStubComponent);
      await settle();
      const outcome = { completed: jest.fn(), failed: jest.fn() };
      reader.opener
        .openFromArticle(PAGE_URL)
        .subscribe({ complete: outcome.completed, error: outcome.failed });
      return { reader, ...outcome };
    };

    it('lays a page over the open article', async () => {
      const { reader } = await openFrom('/?entry=5');
      await answer(0, LINK_ANSWER);

      expect(readParams()).toEqual({ entry: '5', link: LINK_PARAM });
      expect(reader.trail.chain()).toHaveLength(1);
    });

    it("opens the user's own article as the next stop", async () => {
      const { reader } = await openFrom('/?entry=5');
      await answer(0, ENTRY_ANSWER);

      expect(readParams()).toEqual({ entry: '12' });
      expect(reader.trail.chain()).toEqual([
        { entry: '5', link: null },
        { entry: '12', link: null },
      ]);
    });

    it('follows a link page onward and steps back to it', async () => {
      const { reader } = await openFrom(`/?entry=5&link=${encodeURIComponent(OWN_LINK_PARAM)}`);
      await answer(0, LINK_ANSWER);

      expect(readParams()).toEqual({ link: LINK_PARAM });
      expect(reader.trail.chain()).toEqual([
        { entry: '5', link: OWN_LINK_PARAM },
        { entry: null, link: LINK_PARAM },
      ]);

      reader.trail.stepBack();
      await settle();

      expect(readParams()).toEqual({ entry: '5', link: OWN_LINK_PARAM });
    });

    it.each(['/?entry=6', '/'])('opens nothing once the page on top changed to %s', async (url) => {
      const { completed } = await openFrom('/?entry=5');
      await visit(url);
      await answer(0, LINK_ANSWER);

      expect(readParams()).toEqual(url === '/' ? {} : { entry: '6' });
      expect(completed).toHaveBeenCalled();
    });

    it('shows a refused address as a toast and completes', async () => {
      const { completed, failed } = await openFrom('/?entry=5');
      await refuse(0);

      expect(showProblem).toHaveBeenCalledWith(expect.objectContaining(REFUSED));
      expect(completed).toHaveBeenCalled();
      expect(failed).not.toHaveBeenCalled();
      expect(readParams()).toEqual({ entry: '5' });
    });

    it('stays silent once signed out', async () => {
      const { completed, failed } = await openFrom('/?entry=5');
      TestBed.inject(TokenStore).clear();
      await answer(0, ENTRY_ANSWER);

      expect(showProblem).not.toHaveBeenCalled();
      expect(failed).not.toHaveBeenCalled();
      expect(completed).toHaveBeenCalled();
      expect(readParams()).toEqual({ entry: '5' });
    });

    it('shows nothing of a refusal once another page is on top', async () => {
      const { completed } = await openFrom('/?entry=5');
      await visit('/?entry=6');
      await refuse(0);

      expect(showProblem).not.toHaveBeenCalled();
      expect(completed).toHaveBeenCalled();
    });

    it.each<[string, () => Promise<void>]>([
      ['answer', () => answer(0, ENTRY_ANSWER)],
      ['refusal', () => refuse(0)],
    ])('leaves settings alone when the %s comes after leaving the reader', async (_o, arrive) => {
      const { completed } = await openFrom('/?entry=5');
      await visit('/settings');
      await arrive();

      expect(TestBed.inject(Router).url).toBe('/settings');
      expect(showProblem).not.toHaveBeenCalled();
      expect(completed).toHaveBeenCalled();
    });

    it.each([
      ['itself', PAGE_URL],
      ['a section of itself', PAGE_URL.replace('#part', '#other')],
      ['itself without a section', PAGE_URL.replace('#part', '')],
    ])('opens nothing new for a link page that links to %s', async (_, url) => {
      const { reader, completed } = await openFrom(
        `/?entry=5&link=${encodeURIComponent(LINK_PARAM)}`,
      );
      await answer(0, { entryId: null, link: { url, readerToken: A_READER_TOKEN } });

      expect(navigate).not.toHaveBeenCalled();
      expect(completed).toHaveBeenCalled();
      expect(readParams()).toEqual({ entry: '5', link: LINK_PARAM });
      expect(reader.trail.chain()).toEqual([{ entry: '5', link: LINK_PARAM }]);
    });

    it('opens a page that differs from the open one only in its query', async () => {
      const { reader } = await openFrom(`/?entry=5&link=${encodeURIComponent(LINK_PARAM)}`);
      const url = PAGE_URL.replace('id=7', 'id=8');
      await answer(0, { entryId: null, link: { url, readerToken: A_READER_TOKEN } });

      expect(readParams()).toEqual({ link: `${A_READER_TOKEN}~${url}` });
      expect(reader.trail.chain()).toHaveLength(2);
    });

    it('opens nothing new for a link to the article already open', async () => {
      const { reader } = await openFrom('/?entry=12-some-title');
      await answer(0, ENTRY_ANSWER);

      expect(readParams()).toEqual({ entry: '12-some-title' });
      expect(reader.trail.chain()).toEqual([{ entry: '12-some-title', link: null }]);
    });

    it('closes the page over the article a link names', async () => {
      const { reader } = await openFrom(
        `/?entry=12-some-title&link=${encodeURIComponent(OWN_LINK_PARAM)}`,
      );
      await answer(0, ENTRY_ANSWER);

      expect(readParams()).toEqual({ entry: '12-some-title' });
      expect(reader.trail.chain()).toEqual([{ entry: '12-some-title', link: null }]);
    });
  });

  describe('the ?open= address', () => {
    it('asks for exactly the named URL, once, and replaces the address', async () => {
      await visit('/?tag=3');
      await visit(`${openAddress(PAGE_URL)}&tag=5`);
      await answer(0, LINK_ANSWER);

      expect(openUrl.mock.calls).toEqual([[PAGE_URL]]);
      expect(navigate).toHaveBeenCalledTimes(1);
      expect(navigate).toHaveBeenCalledWith([], expect.objectContaining({ replaceUrl: true }));
      expect(readParams()).toEqual({ tag: '5', link: LINK_PARAM });

      await goBack();

      expect(readParams()).toEqual({ tag: '3' });
      expect(openUrl).toHaveBeenCalledTimes(1);
    });

    it('takes the place of an article the same address names', async () => {
      await visit(`${openAddress(PAGE_URL)}&entry=5`);
      await answer(0, LINK_ANSWER);

      expect(readParams()).toEqual({ link: LINK_PARAM });
    });

    it('shows why an address was refused and leaves the list', async () => {
      await visit(`${openAddress(PAGE_URL)}&tag=5`);
      await refuse(0);

      expect(showProblem).toHaveBeenCalledWith(expect.objectContaining(REFUSED));
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { open: null }, replaceUrl: true }),
      );
      expect(readParams()).toEqual({ tag: '5' });
      expect(openUrl).toHaveBeenCalledTimes(1);
    });

    it.each<[string, () => Promise<void>]>([
      ['answer', () => answer(0, ENTRY_ANSWER)],
      ['refusal', () => refuse(0, 401)],
    ])('leaves the way to the login alone when the %s comes late', async (_outcome, arrive) => {
      await visit(openAddress(PAGE_URL));
      TestBed.inject(TokenStore).clear();
      await arrive();

      expect(showProblem).not.toHaveBeenCalled();
      expect(navigate).not.toHaveBeenCalled();
    });

    it.each([
      ['entry', '42-chosen'],
      ['link', `${A_READER_TOKEN}~${OTHER_URL}`],
    ])('keeps the %s opened while the answer was pending', async (param, value) => {
      await visit(openAddress(PAGE_URL));
      await mergeParams({ [param]: value });
      await answer(0, ENTRY_ANSWER);

      expect(navigate).toHaveBeenCalledTimes(1);
      expect(navigate).toHaveBeenCalledWith(
        [],
        expect.objectContaining({ queryParams: { open: null }, replaceUrl: true }),
      );
      expect(readParams()).toEqual({ [param]: value });
    });

    it('drops a late refusal once the reader opened an article', async () => {
      await visit(openAddress(PAGE_URL));
      await mergeParams({ entry: '42-chosen' });
      await refuse(0);

      expect(showProblem).not.toHaveBeenCalled();
      expect(readParams()).toEqual({ entry: '42-chosen' });
    });

    it('opens only the second of two addresses', async () => {
      await visit(openAddress(OTHER_URL));
      await visit(openAddress(PAGE_URL));
      await answer(0, ENTRY_ANSWER);
      expect(navigate).not.toHaveBeenCalled();

      await answer(1, LINK_ANSWER);

      expect(openUrl.mock.calls).toEqual([[OTHER_URL], [PAGE_URL]]);
      expect(readParams()).toEqual({ link: LINK_PARAM });
    });

    it.each(['/?tag=3', '/settings'])('drops the answer after a move to %s', async (url) => {
      await visit(openAddress(PAGE_URL));
      await visit(url);
      await answer(0, ENTRY_ANSWER);

      expect(navigate).not.toHaveBeenCalled();
      expect(TestBed.inject(Router).url).toBe(url);
    });

    it('clears an empty address without asking', async () => {
      await visit('/?open=&tag=5');
      await settle();

      expect(openUrl).not.toHaveBeenCalled();
      expect(navigate).toHaveBeenCalledWith([], expect.objectContaining({ replaceUrl: true }));
      expect(readParams()).toEqual({ tag: '5' });
    });

    it('is requesting while the address names a page to open', async () => {
      const reader = await harness.navigateByUrl(openAddress(PAGE_URL), ReaderStubComponent);
      await settle();

      expect(reader.opener.requesting()).toBe(true);
    });

    it('is not requesting for an empty open', async () => {
      const reader = await harness.navigateByUrl('/?open=', ReaderStubComponent);
      await settle();

      expect(reader.opener.requesting()).toBe(false);
    });

    it('drops the request from the address and stops its fetch', async () => {
      const reader = await harness.navigateByUrl(
        `${openAddress(PAGE_URL)}&tag=5`,
        ReaderStubComponent,
      );
      await settle();

      reader.opener.dropRequest();
      await settle();
      expect(readParams()).toEqual({ tag: '5' });
      expect(reader.opener.requesting()).toBe(false);

      await answer(0, LINK_ANSWER);
      expect(readParams()).toEqual({ tag: '5' });
    });
  });
});
