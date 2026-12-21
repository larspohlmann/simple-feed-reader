import { Component, Provider, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { dispatchPointer } from '../../../../testing/pointer-testing';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { SelectionOffer } from '../selection-share/selection-offer';
import { ArticleLinkMenu } from './article-link-menu.service';
import { PointedLink } from './bubble-lifetime';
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
  const pointed = signal<PointedLink | null>(null);
  const menu = {
    enabled,
    pointed,
    openSheet: jest.fn(),
    point: jest.fn(),
    leave: jest.fn(),
    stay: jest.fn(),
  };
  let fixture: ComponentFixture<HostComponent>;
  let region: HTMLElement;

  beforeEach(() => {
    jest.useFakeTimers();
    enabled.set(false);
    offer.set(null);
    pointed.set(null);
    jest.clearAllMocks();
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

  describe('pointing at a link', () => {
    const FIRST_LINE = { left: 200, right: 300, top: 100, bottom: 116 } as DOMRect;
    const LAST_LINE = { left: 0, right: 80, top: 120, bottom: 136 } as DOMRect;
    const OVER_FIRST = { pointerType: 'mouse', clientX: 250, clientY: 108 };
    const OVER_LAST = { pointerType: 'mouse', clientX: 40, clientY: 128 };
    let link: HTMLAnchorElement;
    let focusVisible: boolean;

    beforeEach(() => {
      focusVisible = true;
      mount();
      prefer(true);
      region.innerHTML =
        '<a href="https://a.test/x">a <em>wrapped</em> link</a> <a href="#jump">jump</a>';
      link = region.querySelector('a')!;
      link.getClientRects = () => [FIRST_LINE, LAST_LINE] as unknown as DOMRectList;
      link.matches = ((selector: string): boolean =>
        selector === ':focus-visible' &&
        focusVisible &&
        document.activeElement === link) as Element['matches'];
    });

    function focusLink(): void {
      link.focus();
      jest.runOnlyPendingTimers();
    }

    it.each([
      ['first', OVER_FIRST, FIRST_LINE],
      ['last', OVER_LAST, LAST_LINE],
    ])('points a mouse at the %s line of a wrapped link', (_, over, line) => {
      dispatchPointer(link, 'pointerover', over);

      expect(menu.point).toHaveBeenCalledWith(link, line);
    });

    it('takes the last line when the mouse is on none', () => {
      dispatchPointer(link, 'pointerover', { pointerType: 'mouse', clientX: 500, clientY: 500 });

      expect(menu.point).toHaveBeenCalledWith(link, LAST_LINE);
    });

    it('ignores a finger', () => {
      dispatchPointer(link, 'pointerover', { ...OVER_LAST, pointerType: 'touch' });
      dispatchPointer(link, 'pointerout', { ...OVER_LAST, pointerType: 'touch' });

      expect(menu.point).not.toHaveBeenCalled();
      expect(menu.leave).not.toHaveBeenCalled();
    });

    it('ignores a link without a menu', () => {
      dispatchPointer(region.querySelectorAll('a')[1], 'pointerover', OVER_LAST);

      expect(menu.point).not.toHaveBeenCalled();
    });

    it('leaves with the mouse', () => {
      dispatchPointer(link, 'pointerout', { pointerType: 'mouse', relatedTarget: region });

      expect(menu.leave).toHaveBeenCalledTimes(1);
    });

    it('ignores a mouse that moves within the link', () => {
      const word = link.querySelector('em')!;
      dispatchPointer(link, 'pointerout', { ...OVER_FIRST, relatedTarget: word });
      dispatchPointer(word, 'pointerover', { ...OVER_FIRST, relatedTarget: link });

      expect(menu.leave).not.toHaveBeenCalled();
      expect(menu.point).not.toHaveBeenCalled();
    });

    it('points at the last line of a link the keyboard reaches', () => {
      focusLink();

      expect(menu.point).toHaveBeenCalledWith(link, LAST_LINE);
    });

    it('measures a focused link after the browser has scrolled it into view', () => {
      link.focus();
      const scrolledTo = { left: 0, right: 80, top: 40, bottom: 56 } as DOMRect;
      link.getClientRects = () => [scrolledTo] as unknown as DOMRectList;
      jest.runOnlyPendingTimers();

      expect(menu.point).toHaveBeenCalledWith(link, scrolledTo);
    });

    it('ignores a link focused by a click', () => {
      focusVisible = false;
      focusLink();

      expect(menu.point).not.toHaveBeenCalled();
    });

    it('leaves with the focus', () => {
      focusLink();
      link.blur();

      expect(menu.leave).toHaveBeenCalledTimes(1);
    });

    it('does not point at a link the focus has left at once', () => {
      link.focus();
      link.blur();
      jest.runOnlyPendingTimers();

      expect(menu.point).not.toHaveBeenCalled();
    });

    it('keeps the bubble of a link the focus comes back to, without pointing anew', () => {
      pointed.set({ link, line: LAST_LINE });
      focusLink();

      expect(menu.stay).toHaveBeenCalledTimes(1);
      expect(menu.point).not.toHaveBeenCalled();
    });

    it.each([
      ['the preference is switched off', () => prefer(false)],
      ['its host is destroyed', () => fixture.destroy()],
    ])('stops when %s', (_, stop) => {
      link.focus();
      stop();
      jest.runOnlyPendingTimers();
      dispatchPointer(link, 'pointerover', OVER_LAST);
      dispatchPointer(link, 'pointerout', { pointerType: 'mouse' });

      expect(menu.point).not.toHaveBeenCalled();
      expect(menu.leave).not.toHaveBeenCalled();
    });
  });
});
