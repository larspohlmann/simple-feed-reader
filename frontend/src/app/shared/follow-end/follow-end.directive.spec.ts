import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { FollowEndDirective } from './follow-end.directive';

@Component({
  imports: [FollowEndDirective],
  template: `<pre [appFollowEnd]="log()">{{ log() }}</pre>`,
  changeDetection: ChangeDetectionStrategy.OnPush,
})
class HostComponent {
  readonly log = signal('one');
}

describe('FollowEndDirective', () => {
  let fixture: ComponentFixture<HostComponent>;
  let box: HTMLElement;

  function growTo(scrollHeight: number): void {
    Object.defineProperty(box, 'scrollHeight', { configurable: true, value: scrollHeight });
    fixture.componentInstance.log.update((log) => `${log}\nnext`);
    TestBed.tick();
  }

  function scrollTo(scrollTop: number): void {
    box.scrollTop = scrollTop;
    box.dispatchEvent(new Event('scroll'));
  }

  beforeEach(() => {
    fixture = TestBed.createComponent(HostComponent);
    fixture.autoDetectChanges();
    box = fixture.nativeElement.querySelector('pre');
    Object.defineProperty(box, 'clientHeight', { configurable: true, value: 100 });
  });

  it('scrolls to the end as the text grows', () => {
    growTo(300);
    expect(box.scrollTop).toBe(300);

    growTo(500);
    expect(box.scrollTop).toBe(500);
  });

  it('stays where the reader scrolled up to, and follows again from the end', () => {
    growTo(300);
    scrollTo(50);
    growTo(500);
    expect(box.scrollTop).toBe(50);

    scrollTo(400);
    growTo(700);
    expect(box.scrollTop).toBe(700);
  });
});
