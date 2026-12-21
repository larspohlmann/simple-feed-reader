import { Component, Provider, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { dispatchPointer } from '../../../../testing/pointer-testing';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { SelectionOffer } from '../selection-share/selection-offer';
import { ArticleLinkMenu } from './article-link-menu.service';
import { LINK_HOLD_MS } from './link-hold';
import { LinkRegionDirective } from './link-region.directive';

@Component({
  imports: [LinkRegionDirective],
  template: `<div appLinkRegion><a href="https://a.test/x">text</a></div>`,
})
class HostComponent {}

describe('LinkRegionDirective', () => {
  const enabled = signal(false);
  const offer = signal<SelectionOffer | null>(null);
  const menu = { enabled, openSheet: jest.fn() };
  let fixture: ComponentFixture<HostComponent>;
  let region: HTMLElement;

  beforeEach(() => {
    jest.useFakeTimers();
    enabled.set(false);
    offer.set(null);
    menu.openSheet.mockReset();
  });

  afterEach(() => {
    fixture.destroy();
    jest.useRealTimers();
  });

  function mount(
    providers: Provider[] = [
      { provide: ArticleLinkMenu, useValue: menu },
      { provide: ArticleSelection, useValue: { offer } },
    ],
  ): void {
    TestBed.configureTestingModule({ imports: [HostComponent], providers });
    fixture = TestBed.createComponent(HostComponent);
    document.body.append(fixture.nativeElement as HTMLElement);
    fixture.detectChanges();
    region = (fixture.nativeElement as HTMLElement).querySelector('div')!;
  }

  function prefer(on: boolean): void {
    enabled.set(on);
    fixture.detectChanges();
  }

  function press(): HTMLAnchorElement {
    const link = region.querySelector('a')!;
    dispatchPointer(link, 'pointerdown');
    return link;
  }

  function hold(): HTMLAnchorElement {
    const link = press();
    jest.advanceTimersByTime(LINK_HOLD_MS);
    dispatchPointer(link, 'pointerup');
    return link;
  }

  it('changes nothing while the preference is off', () => {
    mount();
    hold();

    expect(region.classList).not.toContain('link-region');
    expect(menu.openSheet).not.toHaveBeenCalled();
  });

  it('opens the sheet for a held link once the preference is on', () => {
    mount();
    prefer(true);
    const link = hold();

    expect(region.classList).toContain('link-region');
    expect(menu.openSheet).toHaveBeenCalledWith(link);
  });

  it('lets go when the preference is switched off', () => {
    mount();
    prefer(true);
    press();
    prefer(false);
    jest.advanceTimersByTime(LINK_HOLD_MS);
    hold();

    expect(region.classList).not.toContain('link-region');
    expect(menu.openSheet).not.toHaveBeenCalled();
  });

  it('works on links that replaced the first ones', () => {
    mount();
    prefer(true);
    region.innerHTML = '<a href="https://b.test/y">other</a>';
    const link = hold();

    expect(menu.openSheet).toHaveBeenCalledWith(link);
    expect(link.href).toBe('https://b.test/y');
  });

  it('lets go when its host is destroyed', () => {
    mount();
    prefer(true);
    press();
    fixture.destroy();
    jest.advanceTimersByTime(LINK_HOLD_MS);

    expect(menu.openSheet).not.toHaveBeenCalled();
  });

  it('marks its host while the page has a selection', () => {
    mount();
    prefer(true);
    expect(region.classList).not.toContain('selecting');

    offer.set({ quote: null, search: null });
    fixture.detectChanges();
    expect(region.classList).toContain('selecting');

    offer.set(null);
    fixture.detectChanges();
    expect(region.classList).not.toContain('selecting');
  });

  it('marks no selection while the preference is off', () => {
    mount();
    offer.set({ quote: null, search: null });
    fixture.detectChanges();

    expect(region.classList).not.toContain('selecting');
  });

  it('does nothing outside an article page', () => {
    mount([]);

    expect(() => hold()).not.toThrow();
    expect(region.classList).not.toContain('link-region');
  });
});
