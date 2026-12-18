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

function mount() {
  const own = {};
  const openDialogs: unknown[] = [own];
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
  return { fixture, root, slot, shown, openDialogs, afterOpened };
}

describe('PlaybackVideoSlotDirective', () => {
  beforeEach(() => installMockIntersectionObserver());
  afterEach(() => {
    restoreIntersectionObserver();
    document.body.querySelector('.hidden-playback')?.remove();
  });

  it('shows the host once ready and fully visible', () => {
    const { fixture, root, slot, shown } = mount();
    expect(shown()).toBe(false);

    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();

    expect(shown()).toBe(true);
    expect(MockIntersectionObserver.instances[0].options).toEqual({ root, threshold: 1 });
  });

  it('keeps the host hidden until ready', () => {
    const { fixture, slot, shown } = mount();
    fixture.componentInstance.ready.set(false);
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();

    expect(shown()).toBe(false);
  });

  it('steps back while the slot is partly scrolled out', () => {
    const { fixture, slot, shown } = mount();
    MockIntersectionObserver.report(slot, 0.6);
    fixture.detectChanges();
    expect(shown()).toBe(false);

    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();
    expect(shown()).toBe(true);
  });

  it('steps back while a later dialog is open', () => {
    const { fixture, slot, shown, openDialogs, afterOpened } = mount();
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

  it('hides the host when destroyed and lets go of the observer', () => {
    const { fixture, slot, shown } = mount();
    MockIntersectionObserver.report(slot, 1);
    fixture.detectChanges();
    expect(shown()).toBe(true);

    fixture.destroy();

    expect(shown()).toBe(false);
    expect(MockIntersectionObserver.observes(slot)).toBe(false);
  });
});
