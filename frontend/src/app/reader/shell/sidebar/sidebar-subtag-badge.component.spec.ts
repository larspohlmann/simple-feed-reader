import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { SidebarSubtagBadgeComponent } from './sidebar-subtag-badge.component';

function mount(count: number): ComponentFixture<SidebarSubtagBadgeComponent> {
  const fixture = TestBed.createComponent(SidebarSubtagBadgeComponent);
  fixture.componentRef.setInput('count', count);
  fixture.detectChanges();
  return fixture;
}

const shown = (fixture: ComponentFixture<SidebarSubtagBadgeComponent>): string =>
  (fixture.nativeElement as HTMLElement).querySelector('[aria-hidden]')?.textContent?.trim() ?? '';

const announced = (fixture: ComponentFixture<SidebarSubtagBadgeComponent>): string =>
  (fixture.nativeElement as HTMLElement).querySelector('.sr-only')?.textContent?.trim() ?? '';

describe('SidebarSubtagBadgeComponent', () => {
  beforeEach(() => TestBed.configureTestingModule({ imports: [provideTranslocoTesting()] }));

  it('shows the subtag count up to nine', () => {
    expect(shown(mount(9))).toBe('9');
  });

  it('shows 9+ past nine subtags but announces the exact count', () => {
    const fixture = mount(12);

    expect(shown(fixture)).toBe('9+');
    expect(announced(fixture)).toBe('12 subtags');
  });

  it('hides itself when there are no subtags', () => {
    expect((mount(0).nativeElement as HTMLElement).hidden).toBe(true);
    expect((mount(3).nativeElement as HTMLElement).hidden).toBe(false);
  });

  it('announces a single subtag in the singular', () => {
    expect(announced(mount(1))).toBe('1 subtag');
  });
});
