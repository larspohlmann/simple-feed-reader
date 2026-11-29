import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { Selection } from '../query/query';
import { MutedOverlay } from './muted-overlay.service';
import { ReaderRouteState } from './reader-route-state.service';

@Component({ template: '' })
class BlankComponent {}

describe('MutedOverlay (#2649)', () => {
  let mutedOpen: ReturnType<typeof signal<boolean>>;
  let storyId: ReturnType<typeof signal<number | null>>;
  let selection: ReturnType<typeof signal<Selection>>;

  function setup(): MutedOverlay {
    mutedOpen = signal(true);
    storyId = signal<number | null>(null);
    selection = signal<Selection>({ kind: 'tag', id: 3, unread: false });
    TestBed.configureTestingModule({
      providers: [
        provideRouter([{ path: '', component: BlankComponent }]),
        MutedOverlay,
        { provide: ReaderRouteState, useValue: { mutedOpen, storyId, selection } },
      ],
    });
    return TestBed.inject(MutedOverlay);
  }

  it('is open over a feed list whose URL carries muted=1', () => {
    expect(setup().open()).toBe(true);
  });

  it('stays shut without muted=1, over a list that offers no chip, and under a story', () => {
    const overlay = setup();

    mutedOpen.set(false);
    expect(overlay.open()).toBe(false);

    mutedOpen.set(true);
    selection.set({ kind: 'favorites' });
    expect(overlay.open()).toBe(false);

    selection.set({ kind: 'tag', id: 3, unread: false });
    storyId.set(42);
    expect(overlay.open()).toBe(false);
  });

  it('closes onto the list beneath: drops muted and keeps tag', async () => {
    const overlay = setup();
    const router = TestBed.inject(Router);
    await router.navigateByUrl('/?tag=3&muted=1');

    overlay.close();
    await new Promise((resolve) => setTimeout(resolve));

    expect(router.url).toBe('/?tag=3');
  });
});
