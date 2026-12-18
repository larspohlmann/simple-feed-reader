import { CdkScrollable } from '@angular/cdk/scrolling';
import { Dialog, DialogRef } from '@angular/cdk/dialog';
import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject } from 'rxjs';
import {
  installMockIntersectionObserver,
  MockIntersectionObserver,
  restoreIntersectionObserver,
} from '../../../../../testing/intersection-observer-testing';
import { PlaybackVideoSlotDirective } from './playback-video-slot.directive';

@Component({
  imports: [PlaybackVideoSlotDirective, CdkScrollable],
  template: `<div cdkScrollable class="scroller">
    <div class="slot" appPlaybackVideoSlot [ready]="ready()"></div>
  </div>`,
})
class HostComponent {
  readonly ready = signal(true);
}

class OtherRef {
  readonly closed = new Subject<void>();
}

function mount(before: unknown[] = [], alreadyOpen = false) {
  const own = {};
  const openDialogs: unknown[] = [...before];
  if (alreadyOpen) openDialogs.push(own);
  const afterOpened = new Subject<unknown>();
  TestBed.configureTestingModule({
    providers: [
      { provide: DialogRef, useValue: own },
      { provide: Dialog, useValue: { openDialogs, afterOpened } },
    ],
  });
  const fixture = TestBed.createComponent(HostComponent);
  fixture.detectChanges();
  const root: HTMLElement = fixture.nativeElement.querySelector('.scroller');
  const slot: HTMLElement = fixture.nativeElement.querySelector('.slot');
  const shown = () => !!document.body.querySelector('.hidden-playback.shown');
  const open = () => {
    openDialogs.push(own);
    afterOpened.next(own);
    fixture.detectChanges();
  };
  return { fixture, root, slot, shown, openDialogs, afterOpened, open };
}

describe('PlaybackVideoSlotDirective', () => {
  beforeEach(() => installMockIntersectionObserver());
  afterEach(() => {
    restoreIntersectionObserver();
    document.body.querySelector('.hidden-playback')?.remove();
  });

  it('shows the host once ready and fully visible', () => {
    const { fixture, root, slot, shown, open } = mount();
    open();
    expect(shown()).toBe(false);

    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();

    expect(shown()).toBe(true);
    expect(MockIntersectionObserver.instances[0].options).toEqual({ root, threshold: 0.99 });
  });

  it('keeps the host hidden until ready', () => {
    const { fixture, slot, shown, open } = mount();
    open();
    fixture.componentInstance.ready.set(false);
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();

    expect(shown()).toBe(false);
  });

  it('steps back while the slot is partly scrolled out', () => {
    const { fixture, slot, shown, open } = mount();
    open();
    MockIntersectionObserver.report(slot, 0.6);
    fixture.detectChanges();
    expect(shown()).toBe(false);

    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();
    expect(shown()).toBe(true);
  });

  it.each([
    [0.9986, true],
    [0.98, false],
  ])('treats a ratio of %s as fully visible: %s', (ratio, visible) => {
    const { fixture, slot, shown, open } = mount();
    open();
    MockIntersectionObserver.report(slot, ratio);
    fixture.detectChanges();

    expect(shown()).toBe(visible);
  });

  it('steps back while a later dialog is open', () => {
    const { fixture, slot, shown, openDialogs, afterOpened, open } = mount();
    open();
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();
    const later = new OtherRef();

    openDialogs.push(later);
    afterOpened.next(later);
    fixture.detectChanges();
    expect(shown()).toBe(false);

    openDialogs.pop();
    later.closed.next();
    fixture.detectChanges();
    expect(shown()).toBe(true);
  });

  it('waits for its own dialog to be announced before it counts as on top', () => {
    const { fixture, slot, shown, open } = mount();
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();
    expect(shown()).toBe(false);

    open();

    expect(shown()).toBe(true);
  });

  it('shows when its dialog is already on top at creation, as after Show video', () => {
    const { fixture, slot, shown } = mount([], true);
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();

    expect(shown()).toBe(true);
  });

  it('shows over a player that opened on top of an earlier dialog', () => {
    const { fixture, slot, shown, open } = mount([new OtherRef()]);
    open();
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();

    expect(shown()).toBe(true);
  });

  it('hides the host when destroyed and lets go of the observer', () => {
    const { fixture, slot, shown, open } = mount();
    open();
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();
    expect(shown()).toBe(true);

    fixture.destroy();

    expect(shown()).toBe(false);
    expect(MockIntersectionObserver.observes(slot)).toBe(false);
  });
});
