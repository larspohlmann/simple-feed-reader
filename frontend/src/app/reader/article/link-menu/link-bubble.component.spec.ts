import { Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { StubArticlePageSource } from '../../../../testing/article-page-source-testing';
import { provideInertUrlOpener } from '../../../../testing/article-page-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { dispatchPointer } from '../../../../testing/pointer-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { ARTICLE_PAGE_SOURCE } from '../article-page/article-page-source';
import { rewriteLinks } from '../decorators/own-instance-body-links';
import { PageLayer } from '../../../shared/scroll-host/page-layer';
import { ArticleSelection } from '../selection-share/article-selection.service';
import { SelectionOffer } from '../selection-share/selection-offer';
import { ArticleLinkMenu } from './article-link-menu.service';
import { BUBBLE_HIDE_MS, BUBBLE_SHOW_MS } from './bubble-lifetime';
import { LinkBubbleComponent } from './link-bubble.component';
import { LinkRegionDirective } from './link-region.directive';

const HREF = 'https://a.test/x';

@Component({
  imports: [LinkBubbleComponent, LinkRegionDirective],
  providers: [ArticleLinkMenu],
  template: `
    <div appLinkRegion>
      <a class="story" href="${HREF}">text</a> <a class="tag" href="https://a.test/t">#rust</a>
    </div>
    <button class="elsewhere">elsewhere</button>
    <app-link-bubble />
  `,
})
class HostComponent {}

describe('LinkBubbleComponent', () => {
  const LINE = { x: 0, y: 0, left: 0, top: 0, right: 80, bottom: 16, width: 80, height: 16 };
  const offer = signal<SelectionOffer | null>(null);
  const offline = signal(false);
  let layer: PageLayer;
  let fixture: ComponentFixture<HostComponent>;
  let menu: ArticleLinkMenu;
  let link: HTMLAnchorElement;
  let keysOnDocument: jest.Mock;
  let keysOnBody: jest.Mock;

  beforeEach(() => {
    jest.useFakeTimers();
    offer.set(null);
    offline.set(false);
    layer = new PageLayer(document.createElement('div'));
    TestBed.configureTestingModule({
      imports: [HostComponent, provideTranslocoTesting()],
      providers: [
        { provide: ARTICLE_PAGE_SOURCE, useValue: new StubArticlePageSource() },
        { provide: ArticleSelection, useValue: { offer } },
        { provide: PageLayer, useValue: layer },
        { provide: PreferencesService, useValue: { articleLinkMenu: signal(true) } },
        ...provideConnectivityForTest(offline),
        provideInertUrlOpener(),
      ],
    });
    fixture = TestBed.createComponent(HostComponent);
    document.body.append(fixture.nativeElement as HTMLElement);
    fixture.detectChanges();
    menu = fixture.debugElement.injector.get(ArticleLinkMenu);
    link = find('.story');
    keysOnDocument = jest.fn();
    keysOnBody = jest.fn();
    document.addEventListener('keydown', keysOnDocument);
    document.body.addEventListener('keydown', keysOnBody);
  });

  afterEach(() => {
    document.removeEventListener('keydown', keysOnDocument);
    document.body.removeEventListener('keydown', keysOnBody);
    fixture.destroy();
    jest.useRealTimers();
    jest.restoreAllMocks();
  });

  function find<Found extends HTMLElement>(selector: string): Found {
    return (fixture.nativeElement as HTMLElement).querySelector<Found>(selector)!;
  }

  const bubble = () => document.querySelector<HTMLElement>('.link-bubble');
  const button = () => bubble()!.querySelector('button')!;

  function wait(milliseconds: number): void {
    jest.advanceTimersByTime(milliseconds);
    fixture.detectChanges();
  }

  function pointAt(target: HTMLAnchorElement): void {
    target.getClientRects = () => [LINE] as unknown as DOMRectList;
    dispatchPointer(target, 'pointerover', { pointerType: 'mouse' });
    wait(BUBBLE_SHOW_MS);
  }

  function press(target: Element, key: string, init: KeyboardEventInit = {}): KeyboardEvent {
    const event = new KeyboardEvent('keydown', { key, bubbles: true, cancelable: true, ...init });
    target.dispatchEvent(event);
    fixture.detectChanges();
    return event;
  }

  function expectHandled(event: KeyboardEvent): void {
    expect(event.defaultPrevented).toBe(true);
    expect(keysOnBody).not.toHaveBeenCalled();
    expect(keysOnDocument).not.toHaveBeenCalled();
  }

  function expectUntouched(event: KeyboardEvent): void {
    expect(event.defaultPrevented).toBe(false);
    expect(keysOnBody).toHaveBeenCalledWith(event);
    expect(keysOnDocument).toHaveBeenCalledWith(event);
  }

  it('shows nothing until a link is pointed at', () => {
    expect(bubble()).toBeNull();
  });

  it('offers the reader beside a pointed link', () => {
    pointAt(link);

    expect(bubble()!.querySelectorAll('button')).toHaveLength(1);
    expect(button().textContent).toContain('Open in reader');
    expect(button().querySelector('app-icon')!.textContent).toContain('chrome_reader_mode');
  });

  it("names the host of the article's own address, not of the user's instance (#3196)", () => {
    rewriteLinks(link.parentElement!, () => 'https://home.example/authorize_interaction?uri=x');
    pointAt(link);

    expect(button().querySelector('.host')!.textContent).toBe('a.test');
  });

  it('stays away from a hashtag', () => {
    pointAt(find('.tag'));

    expect(bubble()).toBeNull();
  });

  it("opens the article's own address and goes", () => {
    const open = jest.spyOn(menu, 'openInReader');
    rewriteLinks(link.parentElement!, () => 'https://home.example/authorize_interaction?uri=x');
    pointAt(link);
    button().click();
    fixture.detectChanges();

    expect(open).toHaveBeenCalledWith(HREF);
    expect(bubble()).toBeNull();
  });

  it('keeps the page selection when pressed', () => {
    pointAt(link);
    const press = new MouseEvent('mousedown', { bubbles: true, cancelable: true });
    button().dispatchEvent(press);

    expect(press.defaultPrevented).toBe(true);
  });

  it('stays while the mouse is on it, and goes once it has left', () => {
    pointAt(link);
    dispatchPointer(link, 'pointerout', { pointerType: 'mouse' });
    dispatchPointer(bubble()!, 'pointerenter', { pointerType: 'mouse' });
    wait(BUBBLE_HIDE_MS);
    expect(bubble()).not.toBeNull();

    dispatchPointer(bubble()!, 'pointerleave', { pointerType: 'mouse' });
    wait(BUBBLE_HIDE_MS);
    expect(bubble()).toBeNull();
  });

  describe('with the keyboard', () => {
    it.each([
      ['Tab', {}],
      ["Safari's Option+Tab", { altKey: true }],
    ])('moves from the link into the bubble on %s, and stays there', (_, init) => {
      pointAt(link);
      link.focus();
      expectHandled(press(link, 'Tab', init));
      wait(BUBBLE_HIDE_MS);

      expect(document.activeElement).toBe(button());
    });

    it.each([
      ['Tab', {}],
      ['Tab', { shiftKey: true }],
      ['Escape', {}],
    ])('returns to the link on %s %o and goes for good', (key, init) => {
      pointAt(link);
      link.focus();
      press(link, 'Tab');
      link.matches = ((selector: string): boolean =>
        selector === ':focus-visible') as Element['matches'];
      expectHandled(press(button(), key, init));

      expect(document.activeElement).toBe(link);
      expect(bubble()).toBeNull();
      wait(BUBBLE_SHOW_MS * 2);
      expect(bubble()).toBeNull();
    });

    it('returns to the link when the keyboard opens the page', () => {
      pointAt(link);
      link.focus();
      press(link, 'Tab');
      button().click();

      expect(document.activeElement).toBe(link);
    });

    it('goes when the focus leaves it', () => {
      pointAt(link);
      link.focus();
      press(link, 'Tab');
      find('.elsewhere').focus();
      wait(BUBBLE_HIDE_MS);

      expect(bubble()).toBeNull();
    });

    it('goes on Escape on the link', () => {
      pointAt(link);
      link.focus();
      expectHandled(press(link, 'Escape'));

      expect(bubble()).toBeNull();
      expect(document.activeElement).toBe(link);
    });

    it('goes on an Escape meant for something else, and lets it through', () => {
      pointAt(link);
      find('.elsewhere').focus();
      expectUntouched(press(find('.elsewhere'), 'Escape'));

      expect(bubble()).toBeNull();
      expect(document.activeElement).toBe(find('.elsewhere'));
    });

    it.each([
      ['Shift+Tab', 'Tab', { shiftKey: true }],
      ['Ctrl+Tab', 'Tab', { ctrlKey: true }],
      ['Enter', 'Enter', {}],
    ])('leaves %s on the link alone', (_, key, init) => {
      pointAt(link);
      link.focus();

      expectUntouched(press(link, key, init));
      expect(bubble()).not.toBeNull();
    });

    it('leaves Tab elsewhere alone', () => {
      pointAt(link);

      expectUntouched(press(find('.elsewhere'), 'Tab'));
    });

    it.each(['Tab', 'Escape'])('leaves %s alone while no bubble is open', (key) => {
      expectUntouched(press(link, key));
    });

    it.each(['Tab', 'Escape'])('leaves %s alone once the bubble has gone', (key) => {
      pointAt(link);
      menu.bubble.dismiss();

      expectUntouched(press(link, key));
    });
  });

  describe('while its button has the focus', () => {
    beforeEach(() => {
      link.matches = ((selector: string): boolean =>
        selector === ':focus-visible') as Element['matches'];
      pointAt(link);
      link.focus();
      press(link, 'Tab');
      expect(document.activeElement).toBe(button());
    });

    it.each([
      ['scrolls', () => document.body.dispatchEvent(new Event('scroll'))],
      ['goes offline', () => offline.set(true)],
      ['offers a selection', () => offer.set({ quote: null, search: null })],
    ])('gives the focus back when the page %s, and does not come back', (_, change) => {
      const focus = jest.spyOn(link, 'focus');
      change();
      fixture.detectChanges();

      expect(bubble()).toBeNull();
      expect(document.activeElement).toBe(link);
      expect(focus).toHaveBeenCalledWith({ preventScroll: true });
      offline.set(false);
      offer.set(null);
      wait(BUBBLE_SHOW_MS * 2);
      expect(bubble()).toBeNull();
    });

    it('stays when the mouse leaves it', () => {
      dispatchPointer(bubble()!, 'pointerenter', { pointerType: 'mouse' });
      dispatchPointer(bubble()!, 'pointerleave', { pointerType: 'mouse' });
      wait(BUBBLE_HIDE_MS);

      expect(document.activeElement).toBe(button());
    });

    it('stays when the mouse crosses the links of the page', () => {
      const other = link.cloneNode(true) as HTMLAnchorElement;
      link.after(other);
      pointAt(other);
      dispatchPointer(other, 'pointerout', { pointerType: 'mouse' });
      wait(BUBBLE_HIDE_MS);

      expect(menu.bubble.pointed()?.link).toBe(link);
      expect(document.activeElement).toBe(button());
    });

    it('stays when only the focus leaves it, until the mouse does too', () => {
      const element = bubble()!;
      element.matches = ((selector: string): boolean =>
        selector === ':hover') as Element['matches'];
      find('.elsewhere').focus();
      wait(BUBBLE_HIDE_MS);
      expect(bubble()).not.toBeNull();

      dispatchPointer(element, 'pointerleave', { pointerType: 'mouse' });
      wait(BUBBLE_HIDE_MS);
      expect(bubble()).toBeNull();
      expect(document.activeElement).toBe(find('.elsewhere'));
    });

    it('leaves the focus with the layer that covers the page', () => {
      find('.elsewhere').focus();
      layer.pinAt(0);
      fixture.detectChanges();

      expect(bubble()).toBeNull();
      expect(document.activeElement).toBe(find('.elsewhere'));
    });

    it('goes quietly when its link has left the page', () => {
      link.remove();
      document.body.dispatchEvent(new Event('scroll'));
      fixture.detectChanges();

      expect(bubble()).toBeNull();
      expect(document.activeElement).toBe(document.body);
    });
  });
});
