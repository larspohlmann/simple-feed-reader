import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { PillDirective, PillSize, PillTone } from './pill.directive';

const classesOf = (template: string): string[] => {
  @Component({ imports: [PillDirective], template })
  class Host {}

  const fixture = TestBed.createComponent(Host);
  fixture.detectChanges();
  const pill = (fixture.nativeElement as HTMLElement).firstElementChild!;
  return [...pill.classList].sort((left, right) => left.localeCompare(right));
};

@Component({
  imports: [PillDirective],
  template: `<button [appPill]="size()" [tone]="tone()" [pressed]="pressed()">News</button>`,
})
class ChangingHost {
  readonly size = signal<PillSize>('chip');
  readonly tone = signal<PillTone>('neutral');
  readonly pressed = signal(false);
}

describe('PillDirective', () => {
  it('stamps the size and the default tone', () => {
    expect(classesOf('<span appPill="badge">3</span>')).toEqual([
      'app-pill',
      'app-pill-badge',
      'app-pill-neutral',
    ]);
  });

  it('stamps the named tone', () => {
    const classes = classesOf('<span appPill="badge" tone="warning">Slow</span>');
    expect(classes).toContain('app-pill-warning');
    expect(classes).not.toContain('app-pill-neutral');
  });

  it('swaps its classes when size, tone or pressed change', () => {
    const fixture = TestBed.createComponent(ChangingHost);
    fixture.detectChanges();
    const pill = (fixture.nativeElement as HTMLElement).querySelector('button')!;
    expect(pill.className).toBe('app-pill app-pill-chip app-pill-neutral');

    fixture.componentInstance.size.set('compact');
    fixture.componentInstance.tone.set('danger');
    fixture.componentInstance.pressed.set(true);
    fixture.detectChanges();

    expect([...pill.classList]).toEqual(
      expect.arrayContaining(['app-pill', 'app-pill-compact', 'app-pill-danger', 'is-pressed']),
    );
    expect(pill.classList).not.toContain('app-pill-chip');
    expect(pill.classList).not.toContain('app-pill-neutral');

    fixture.componentInstance.pressed.set(false);
    fixture.detectChanges();
    expect(pill.classList).not.toContain('is-pressed');
  });

  it('keeps the classes the host already has', () => {
    expect(classesOf('<a class="pill feed" appPill="compact">Heise</a>')).toEqual(
      expect.arrayContaining(['pill', 'feed', 'app-pill', 'app-pill-compact']),
    );
  });
});
