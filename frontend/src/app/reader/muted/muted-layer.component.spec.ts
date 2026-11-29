import { Component, input, signal } from '@angular/core';
import { ComponentFixture, TestBed, fakeAsync, tick } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { API_BASE_URL } from '../../core/api';
import { TokenStore } from '../../core/auth/token.store';
import { provideTranslocoTesting } from '../../../testing/transloco-testing';
import { anEntry } from '../../../testing/entry-testing';
import { EntryRowComponent } from '../list/entry-row/entry-row.component';
import { EntryDto } from '../models';
import { Selection } from '../query/query';
import { ListCover } from '../shell/list-cover';
import { ListHeading } from '../shell/list-heading.service';
import { MutedOverlay } from '../shell/muted-overlay.service';
import { ArticleGestures } from '../article/article-layer/article-gestures.service';
import { MutedLayerComponent } from './muted-layer.component';

const touch = (x: number, y: number) =>
  ({
    touches: [{ clientX: x, clientY: y }],
    preventDefault() {
      /* test stub */
    },
  }) as unknown as TouchEvent;

@Component({ selector: 'app-entry-row', template: '{{ entry().title }}' })
class EntryRowStubComponent {
  readonly entry = input.required<EntryDto>();
  readonly tags = input<unknown>();
}

describe('MutedLayerComponent (#2649)', () => {
  const ENTRIES_URL = 'https://api.test/api/entries';
  let ctrl: HttpTestingController;
  let close: jest.Mock;

  function mount(
    selection: Selection,
    term: number | null = null,
  ): ComponentFixture<MutedLayerComponent> {
    close = jest.fn();
    TestBed.configureTestingModule({
      imports: [MutedLayerComponent, provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        ListCover,
        {
          provide: MutedOverlay,
          useValue: { open: signal(true), selection: signal(selection), term: signal(term), close },
        },
      ],
    });
    TestBed.overrideComponent(MutedLayerComponent, {
      remove: { imports: [EntryRowComponent] },
      add: { imports: [EntryRowStubComponent] },
    });
    TestBed.overrideProvider(ListHeading, { useValue: { title: signal('Tech') } });
    TestBed.inject(TokenStore).set('account-a.jwt');
    ctrl = TestBed.inject(HttpTestingController);
    const fixture = TestBed.createComponent(MutedLayerComponent);
    fixture.detectChanges();
    return fixture;
  }

  function flushMuted(entries: EntryDto[]): void {
    ctrl.expectOne((request) => request.url === ENTRIES_URL).flush({ entries, nextCursor: null });
  }

  afterEach(() => {
    ctrl.verify();
    TestBed.resetTestingModule();
  });

  it('requests every muted post, read or not, as Settings counts them', () => {
    mount({ kind: 'all', unread: true });

    const request = ctrl.expectOne((pending) => pending.url === ENTRIES_URL);
    expect(request.request.params.get('muted')).toBe('1');
    expect(request.request.params.get('view')).toBe('all');
    request.flush({ entries: [], nextCursor: null });
  });

  it('asks for the newest first whatever order the list beneath keeps', () => {
    mount({ kind: 'all', unread: false, order: 'oldest' });

    const request = ctrl.expectOne((pending) => pending.url === ENTRIES_URL);
    expect(request.request.params.get('order')).toBeNull();
    request.flush({ entries: [], nextCursor: null });
  });

  it('renders one plain row per entry, each with the term that hides it', () => {
    const fixture = mount({ kind: 'all', unread: false });
    flushMuted([
      anEntry({ id: 1, title: 'Bitcoin', mutedBy: { kind: 'words', term: 'crypto' } }),
      anEntry({ id: 2, title: 'Toot', mutedBy: { kind: 'account', term: 'alice@example.social' } }),
    ]);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelectorAll('app-entry-row')).toHaveLength(2);
    const reasons = [...element.querySelectorAll('.muted-reason')].map((reason) =>
      reason.textContent?.trim(),
    );
    expect(reasons).toEqual(['Muted for “crypto”', 'Muted account alice@example.social']);
    expect(element.querySelector('app-magazine')).toBeNull();
  });

  it('narrows to one term, headed by that term instead of every row repeating it', () => {
    const fixture = mount({ kind: 'all', unread: false }, 7);
    const request = ctrl.expectOne((pending) => pending.url === ENTRIES_URL);
    expect(request.request.params.get('mutedTerm')).toBe('7');
    expect(request.request.params.get('muted')).toBe('1');
    request.flush({
      entries: [anEntry({ id: 1, mutedBy: { kind: 'words', term: 'crypto' } })],
      nextCursor: null,
      mutedTerm: { kind: 'words', term: 'crypto' },
    });
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('h2')?.textContent?.trim()).toBe('Muted for “crypto”');
    expect(element.querySelector('.muted-reason')).toBeNull();
  });

  it('never heads a term while it loads as All items', () => {
    const fixture = mount({ kind: 'all', unread: false }, 7);
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('h2')?.textContent?.trim()).toBe(
      'Loading…',
    );
    flushMuted([]);
  });

  it('heads a term that hides nothing any more by the name the page gives', () => {
    const fixture = mount({ kind: 'all', unread: false }, 7);
    ctrl
      .expectOne((pending) => pending.url === ENTRIES_URL)
      .flush({
        entries: [],
        nextCursor: null,
        mutedTerm: { kind: 'account', term: 'alice@example.social' },
      });
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('h2')?.textContent?.trim()).toBe(
      'Muted account alice@example.social',
    );
  });

  it('sends no term when the layer lists every term', () => {
    mount({ kind: 'all', unread: false });

    const request = ctrl.expectOne((pending) => pending.url === ENTRIES_URL);
    expect(request.request.params.has('mutedTerm')).toBe(false);
    request.flush({ entries: [], nextCursor: null });
  });

  it("is headed by the list's own title", () => {
    const fixture = mount({ kind: 'all', unread: false });
    flushMuted([]);
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('h2')?.textContent?.trim()).toBe(
      'Muted in Tech',
    );
  });

  it('says so when nothing is muted any more, and links to the muted terms', () => {
    const fixture = mount({ kind: 'all', unread: false });
    flushMuted([]);
    fixture.detectChanges();
    const element = fixture.nativeElement as HTMLElement;

    expect(element.querySelector('.muted-empty')?.textContent?.trim()).toBe(
      'Nothing is muted here any more.',
    );
    expect(element.querySelector('a.muted-manage')?.getAttribute('href')).toBe(
      '/settings/muted-terms',
    );
  });

  it('goes back to the list beneath', () => {
    const fixture = mount({ kind: 'all', unread: false });
    flushMuted([]);
    fixture.detectChanges();

    (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('.muted-back')!.click();

    expect(close).toHaveBeenCalled();
  });

  it('marks the row whose article is open', () => {
    const fixture = mount({ kind: 'all', unread: false });
    flushMuted([anEntry({ id: 1 }), anEntry({ id: 2 })]);
    fixture.componentRef.setInput('openEntryId', 2);
    fixture.detectChanges();

    const rows = (fixture.nativeElement as HTMLElement).querySelectorAll('app-entry-row');
    expect([...rows].map((row) => row.classList.contains('open'))).toEqual([false, true]);
  });

  it('is swiped off full screen, back onto the list beneath', fakeAsync(() => {
    const fixture = mount({ kind: 'all', unread: false });
    flushMuted([]);
    fixture.componentRef.setInput('fullscreen', true);
    fixture.detectChanges();
    const gestures = fixture.debugElement.injector.get(ArticleGestures);

    gestures.onTouchStart(touch(0, 0));
    gestures.onTouchMove(touch(40, 4));
    fixture.detectChanges();
    expect((fixture.nativeElement as HTMLElement).style.transform).toBe(
      'translate3d(40px, 0px, 0)',
    );
    gestures.onTouchMove(touch(130, 6));
    gestures.onTouchEnd();
    fixture.detectChanges();
    tick(220);

    expect(close).toHaveBeenCalledTimes(1);
  }));

  it('takes the app bar: a tap scrolls the layer back to its top', () => {
    const fixture = mount({ kind: 'all', unread: false });
    flushMuted([]);
    const scrollTo = jest.spyOn(window, 'scrollTo').mockImplementation(() => undefined);

    fixture.componentInstance.scrollToTop();

    expect(scrollTo).toHaveBeenCalledWith(expect.objectContaining({ top: 0 }));
    expect(fixture.componentInstance.collapsed()).toBe(false);
    scrollTo.mockRestore();
  });
});
