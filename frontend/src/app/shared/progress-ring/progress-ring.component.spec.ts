import { TestBed } from '@angular/core/testing';
import { ProgressRingComponent } from './progress-ring.component';

describe('ProgressRingComponent', () => {
  const mount = (value: number) => {
    const fixture = TestBed.createComponent(ProgressRingComponent);
    fixture.componentRef.setInput('value', value);
    fixture.componentRef.setInput('ariaLabel', 'Matching');
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };
  const offset = (host: HTMLElement) =>
    host.querySelector('.arc')!.getAttribute('stroke-dashoffset');

  it('draws the arc as far as the value goes', () => {
    expect([0, 0.25, 1].map((value) => offset(mount(value)))).toEqual(['100', '75', '0']);
    const arc = mount(0).querySelector('.arc')!;
    expect(arc.getAttribute('stroke-dasharray')).toBe('100');
    expect(arc.getAttribute('pathLength')).toBe('100');
  });

  it('says the value to assistive tech as a percentage', () => {
    const host = mount(0.404);
    expect(host.getAttribute('role')).toBe('progressbar');
    expect(host.getAttribute('aria-valuenow')).toBe('40');
    expect(host.getAttribute('aria-valuemin')).toBe('0');
    expect(host.getAttribute('aria-valuemax')).toBe('100');
    expect(host.getAttribute('aria-label')).toBe('Matching');
  });

  it('draws an empty or a full ring for a value it cannot draw', () => {
    expect([-1, 1.4, Number.NaN].map((value) => offset(mount(value)))).toEqual(['100', '0', '100']);
  });
});
