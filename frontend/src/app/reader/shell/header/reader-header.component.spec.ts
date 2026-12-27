import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { API_BASE_URL } from '../../../core/api';
import { AuthService } from '../../../core/auth/auth.service';
import { NewPostsWatch } from '../new-posts-watch.service';
import { ReaderHeaderComponent } from './reader-header.component';
import { SearchFieldComponent } from '../search-field/search-field.component';
import { signal } from '@angular/core';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { LayoutService } from '../../layout.service';
import { notificationCountsFrom } from '../../state/notification-counts';
import {
  provideFeatureCountStubs,
  stubNotificationCount,
} from '../../../../testing/feature-count-testing';
import { NotificationCountStore } from '../../notifications/notification-count.store';
import { ConnectivityService } from '../../../offline/connectivity.service';

describe('ReaderHeaderComponent', () => {
  const auth = { user: signal({ email: 'a@b.c' }), logout: jest.fn(), isAdmin: () => false };
  const layout = { isWide: signal(false), isNarrow: signal(true) } satisfies Pick<
    LayoutService,
    'isWide' | 'isNarrow'
  >;
  beforeEach(() => {
    layout.isNarrow.set(true);
    layout.isWide.set(false);
    localStorage.clear();
    TestBed.configureTestingModule({
      imports: [ReaderHeaderComponent, provideTranslocoTesting()],
      providers: [
        provideHttpClient(),
        provideHttpClientTesting(),
        provideRouter([]),
        { provide: API_BASE_URL, useValue: 'https://api.test' },
        { provide: AuthService, useValue: auth },
        { provide: LayoutService, useValue: layout },
        provideFeatureCountStubs(),
        { provide: NewPostsWatch, useValue: { pending: signal(null) } },
      ],
    });
  });

  function create() {
    const fixture = TestBed.createComponent(ReaderHeaderComponent);
    fixture.detectChanges();
    return fixture;
  }

  it('shows the app brand linking to all items and emits toggleSidebar', () => {
    const fixture = create();
    const element = fixture.nativeElement as HTMLElement;
    expect(element.querySelector('.brand')!.textContent).toContain('simple feed reader');
    const toggle = jest.fn();
    fixture.componentInstance.toggleSidebar.subscribe(toggle);
    (element.querySelector('[aria-label="Toggle sidebar"]') as HTMLButtonElement).click();
    expect(toggle).toHaveBeenCalledTimes(1);
  });

  it('no longer hosts the layout/theme controls (moved to the sidebar)', () => {
    const element = create().nativeElement as HTMLElement;
    expect(element.querySelector('[aria-label="Reading layout"]')).toBeNull();
    expect(element.querySelector('[aria-label="Appearance"]')).toBeNull();
  });

  // No article mode: the full-screen article rides an overlay above this bar
  // and brings its own toolbar (#128), so the bar is list chrome, always.
  it('hosts no article controls', () => {
    const element = create().nativeElement as HTMLElement;
    expect(element.querySelector('[aria-label="Previous"]')).toBeNull();
    expect(element.querySelector('[aria-label="Next"]')).toBeNull();
    expect(element.querySelector('.mode')).toBeNull();
  });

  it('renders a chip per tag with the tag-filter link and marks the active tag', () => {
    const fixture = create();
    fixture.componentRef.setInput('tags', [
      { id: 1, name: 'News', color: null, icon: null, position: 0 },
      { id: 2, name: 'Tech', color: null, icon: null, position: 1 },
    ]);
    fixture.componentRef.setInput('activeTagId', 2);
    fixture.detectChanges();
    const chips = (fixture.nativeElement as HTMLElement).querySelectorAll(
      '.tagrow .chip:not(.all)',
    );
    expect(chips.length).toBe(2);
    expect(chips[0].getAttribute('href')).toContain('tag=1');
    expect(chips[0].textContent).toContain('News');
    expect(chips[0].classList).not.toContain('is-pressed');
    expect(chips[1].classList).toContain('is-pressed');
  });

  describe('offline (#2830)', () => {
    const offline = signal(false);

    function createOffline() {
      offline.set(true);
      TestBed.overrideProvider(ConnectivityService, { useValue: { offline } });
      return create();
    }

    it('shows no pill online', () => {
      TestBed.overrideProvider(ConnectivityService, { useValue: { offline: signal(false) } });
      const element = create().nativeElement as HTMLElement;
      expect(element.querySelector('app-offline-pill .pill')).toBeNull();
    });

    it('puts the pill after the search button on a narrow layout', () => {
      const element = createOffline().nativeElement as HTMLElement;
      const pill = element.querySelector('.left > app-offline-pill')!;
      expect(pill.querySelector('.label')?.textContent?.trim()).toBe('Offline');
      expect(pill.previousElementSibling?.classList).toContain('search-btn');
    });

    it('puts the pill after the name on a wide layout', () => {
      layout.isNarrow.set(false);
      layout.isWide.set(true);
      const element = createOffline().nativeElement as HTMLElement;
      const pill = element.querySelector('.left > app-offline-pill')!;
      expect(pill.querySelector('.label')?.textContent?.trim()).toBe('Offline');
      expect(pill.previousElementSibling?.classList).toContain('brand');
    });

    it('greys out the phone search button offline', () => {
      const element = createOffline().nativeElement as HTMLElement;
      expect(element.querySelector<HTMLButtonElement>('.search-btn')!.disabled).toBe(true);
    });

    it('makes the tag row inert offline', () => {
      const fixture = createOffline();
      fixture.componentRef.setInput('tags', [
        { id: 1, name: 'News', color: null, icon: null, position: 0 },
      ]);
      fixture.detectChanges();
      const row = (fixture.nativeElement as HTMLElement).querySelector('.tagrow')!;
      expect(row.hasAttribute('inert')).toBe(true);
      expect(row.classList).toContain('offline');

      offline.set(false);
      fixture.detectChanges();
      expect(row.hasAttribute('inert')).toBe(false);
    });
  });

  describe('the account button and menu (#2240)', () => {
    type Unseen = { network: 'bluesky' | 'mastodon' | 'lemmy'; unseenCount: number }[];

    function createWith(unseen: Unseen, admin = false) {
      auth.isAdmin = () => admin;
      const notifications = stubNotificationCount();
      notifications.counts.set(notificationCountsFrom(unseen));
      TestBed.overrideProvider(NotificationCountStore, { useValue: notifications });
      return create();
    }

    function accountButton(fixture: ReturnType<typeof create>): HTMLButtonElement {
      return (fixture.nativeElement as HTMLElement).querySelector(
        '.account > button',
      ) as HTMLButtonElement;
    }

    function openMenu(fixture: ReturnType<typeof create>): HTMLElement {
      accountButton(fixture).click();
      fixture.detectChanges();
      return (fixture.nativeElement as HTMLElement).querySelector('.menu') as HTMLElement;
    }

    afterEach(() => {
      auth.isAdmin = () => false;
    });

    it('badges the avatar with the unseen total', () => {
      const fixture = createWith([
        { network: 'bluesky', unseenCount: 4 },
        { network: 'mastodon', unseenCount: 2 },
      ]);
      const badge = accountButton(fixture).querySelector('.badge') as HTMLElement;
      expect(badge.textContent?.trim()).toBe('6');
      expect(badge.getAttribute('aria-hidden')).toBe('true');
      expect(accountButton(fixture).getAttribute('aria-label')).toBe(
        'Account, 6 unseen notifications',
      );
    });

    it('says "1 unseen notification" in the singular', () => {
      const fixture = createWith([{ network: 'bluesky', unseenCount: 1 }]);
      expect(accountButton(fixture).getAttribute('aria-label')).toBe(
        'Account, 1 unseen notification',
      );
    });

    it('shows no badge without unseen notifications', () => {
      const fixture = createWith([]);
      expect(accountButton(fixture).querySelector('.badge')).toBeNull();
      expect(accountButton(fixture).getAttribute('aria-label')).toBe('Account');
    });

    it('caps the badge at 99+', () => {
      const fixture = createWith([{ network: 'bluesky', unseenCount: 140 }]);
      expect(accountButton(fixture).querySelector('.badge')?.textContent?.trim()).toBe('99+');
      expect(accountButton(fixture).getAttribute('aria-label')).toBe(
        'Account, 140 unseen notifications',
      );
    });

    it('heads the menu with the signed-in account', () => {
      const menu = openMenu(createWith([]));
      expect(menu.querySelector('.who-email')?.textContent?.trim()).toBe('a@b.c');
      expect(menu.querySelector('.who-sub')?.textContent?.trim()).toBe('Signed in');
    });

    it('lists the networks with unseen notifications', () => {
      const fixture = createWith([
        { network: 'bluesky', unseenCount: 4 },
        { network: 'mastodon', unseenCount: 2 },
      ]);
      const menu = openMenu(fixture);
      const group = menu.querySelector('[role=group]') as HTMLElement;
      expect(group.getAttribute('aria-label')).toBe('Notifications');
      expect(group.querySelector('.head')?.textContent?.trim()).toBe('Notifications');
      const rows = Array.from(group.querySelectorAll('a[role=menuitem]'));
      expect(rows).toHaveLength(2);
      expect(rows.map((row) => row.querySelector('.label')?.textContent?.trim())).toEqual([
        'Bluesky',
        'Mastodon',
      ]);
      expect(rows.map((row) => row.querySelector('.unseen-count')?.textContent?.trim())).toEqual([
        '4',
        '2',
      ]);
      expect(rows.every((row) => row.querySelector('app-network-logo') !== null)).toBe(true);
      expect(rows[0].getAttribute('href')).toContain('view=notifications');
      expect(rows[0].getAttribute('href')).toContain('network=bluesky');
      expect(rows[1].getAttribute('href')).toContain('network=mastodon');

      (rows[0] as HTMLAnchorElement).click();
      fixture.detectChanges();
      expect(fixture.componentInstance.menuOpen()).toBe(false);
    });

    it('leaves the notifications out when nothing is unseen', () => {
      const menu = openMenu(createWith([]));
      expect(menu.querySelector('[role=group]')).toBeNull();
      expect(menu.querySelector('.head')).toBeNull();
    });

    it('keeps settings and sign out, and no admin item even for an admin (#2529)', () => {
      const menu = openMenu(createWith([], true));
      expect(menu.getAttribute('role')).toBe('menu');
      const icons = Array.from(menu.querySelectorAll('[role=menuitem] app-icon')).map((icon) =>
        icon.getAttribute('name'),
      );
      expect(icons).toEqual(['settings', 'logout']);
      expect(menu.querySelectorAll('[role=menuitem]')).toHaveLength(2);
      expect(menu.querySelector('button[role=menuitem]')?.classList).toContain('signout');
    });
  });

  describe('the All Items pill that leads the mobile tag row', () => {
    function withTags() {
      const fixture = create();
      fixture.componentRef.setInput('tags', [
        { id: 1, name: 'News', color: null, icon: null, position: 0 },
      ]);
      fixture.detectChanges();
      return fixture;
    }

    it('comes first and links to the list with every filter cleared', () => {
      const chips = (withTags().nativeElement as HTMLElement).querySelectorAll('.tagrow .chip');
      expect(chips[0].classList).toContain('all');
      expect(chips[0].textContent).toContain('All items');
      expect(chips[0].getAttribute('href')).not.toContain('tag=');
    });

    // activeTagId alone cannot drive this: it is null for Favorites, Kept and a
    // single feed too, none of which is the All Items list.
    it('is marked active only when the shell reports the All Items selection', () => {
      const fixture = withTags();
      const pill = () => (fixture.nativeElement as HTMLElement).querySelector('.tagrow .chip.all')!;
      expect(pill().classList).not.toContain('is-pressed');

      fixture.componentRef.setInput('allItemsActive', true);
      fixture.detectChanges();
      expect(pill().classList).toContain('is-pressed');
    });

    it('does not bring the row back when the user has no tags', () => {
      const element = create().nativeElement as HTMLElement;
      expect(element.querySelector('.tagrow')).toBeNull();
    });
  });

  it('shows a Settings link and no Admin link', () => {
    const fixture = create();
    const element = fixture.nativeElement as HTMLElement;
    (element.querySelector('[aria-haspopup="menu"]') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element.querySelector('a[routerLink="/settings"]')).not.toBeNull();
    expect(element.querySelector('a[routerLink="/admin/users"]')).toBeNull();
  });

  it('closes the account menu when the pointer goes down elsewhere', () => {
    const fixture = create();
    const element = fixture.nativeElement as HTMLElement;
    (element.querySelector('[aria-haspopup="menu"]') as HTMLButtonElement).click();
    fixture.detectChanges();
    expect(element.querySelector('.menu')).not.toBeNull();

    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }));
    fixture.detectChanges();

    expect(element.querySelector('.menu')).toBeNull();
  });

  describe('tap the empty middle to scroll the list to the top', () => {
    it('emits scrollTop when the middle of the bar is tapped on mobile', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;
      const fired = jest.fn();
      fixture.componentInstance.scrollTop.subscribe(fired);

      const spacer = element.querySelector('.tap-to-top') as HTMLButtonElement;
      expect(spacer).not.toBeNull();
      expect(spacer.getAttribute('aria-hidden')).toBe('true');
      expect(spacer.getAttribute('tabindex')).toBe('-1');
      spacer.click();
      expect(fired).toHaveBeenCalledTimes(1);
    });

    it('does not fire when the controls beside it are tapped', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;
      const fired = jest.fn();
      fixture.componentInstance.scrollTop.subscribe(fired);

      (element.querySelector('.menu-btn') as HTMLButtonElement).click();
      (element.querySelector('[aria-haspopup="menu"]') as HTMLButtonElement).click();
      expect(fired).not.toHaveBeenCalled();
    });

    it('is absent on a wide layout', () => {
      layout.isNarrow.set(false);
      const element = create().nativeElement as HTMLElement;
      expect(element.querySelector('.tap-to-top')).toBeNull();
    });
  });

  describe('the mobile search bar', () => {
    it('shows the trigger, labelled, only on a narrow layout', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;
      const trigger = element.querySelector('[aria-label="Search"]');
      expect(trigger).not.toBeNull();

      layout.isNarrow.set(false);
      fixture.detectChanges();
      expect(element.querySelector('[aria-label="Search"]')).toBeNull();
    });

    // #408: growing past NARROW_QUERY mid-search closes the mobile bar, whose
    // own `/` listener would otherwise stay mounted beside the sidebar's.
    it('closes the bar when the layout stops being narrow', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(fixture.componentInstance.searchOpen()).toBe(true);

      layout.isNarrow.set(false);
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(false);
      expect(element.querySelector('app-search-field')).toBeNull();
    });

    it('does not reopen on its own when the layout narrows again', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      layout.isNarrow.set(false);
      fixture.detectChanges();
      layout.isNarrow.set(true);
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(false);
    });

    // The field is mounted twice — here and in the sidebar — wired by hand each
    // time. The sidebar's carried `[term]`; this one did not, so a narrow layout
    // showed results for `?q=` above an empty box after a reload or Back.
    it('opens the bar showing the term the route already carries', () => {
      const fixture = create();
      fixture.componentRef.setInput('searchTerm', 'daft punk');
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect((element.querySelector('app-search-field input') as HTMLInputElement).value).toBe(
        'daft punk',
      );
    });

    // #3068: a search that arrives without the trigger tap (a selection search,
    // a reload, Back, an opened link) left its results under a closed bar.
    it('opens on its own, without taking focus, when the route carries a search', () => {
      const fixture = create();
      fixture.componentRef.setInput('searchTerm', 'lock ');
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;

      const input = element.querySelector('app-search-field input') as HTMLInputElement | null;
      expect(fixture.componentInstance.searchOpen()).toBe(true);
      expect(input?.value).toBe('lock ');
      expect(document.activeElement).not.toBe(input);
    });

    it('closes again once the route drops the search', () => {
      const fixture = create();
      fixture.componentRef.setInput('searchTerm', 'lock ');
      fixture.detectChanges();

      fixture.componentRef.setInput('searchTerm', '');
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(false);
      const element = fixture.nativeElement as HTMLElement;
      expect(element.querySelector('[aria-label="Search"]')).not.toBeNull();
    });

    it('leaves focus where it is when the route drops the search from elsewhere', () => {
      const fixture = create();
      fixture.componentRef.setInput('searchTerm', 'lock ');
      fixture.detectChanges();
      const outside = document.body.appendChild(document.createElement('button'));
      outside.focus();

      fixture.componentRef.setInput('searchTerm', '');
      fixture.detectChanges();

      expect(document.activeElement).toBe(outside);
      outside.remove();
    });

    it('hands focus to the trigger when a route-opened bar it held closes', () => {
      const fixture = create();
      fixture.componentRef.setInput('searchTerm', 'lock ');
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;
      (element.querySelector('app-search-field input') as HTMLInputElement).focus();

      fixture.componentRef.setInput('searchTerm', '');
      fixture.detectChanges();

      expect(document.activeElement).toBe(element.querySelector('[aria-label="Search"]'));
    });

    it('leaves a route search to the sidebar on a wide layout', () => {
      layout.isNarrow.set(false);
      const fixture = create();
      fixture.componentRef.setInput('searchTerm', 'lock ');
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(false);
    });

    it('covers the header with the field on click, hiding the brand and account', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(true);
      expect(element.querySelector('.brand')).toBeNull();
      expect(element.querySelector('[aria-haspopup="menu"]')).toBeNull();
      expect(element.querySelector('app-search-field')).not.toBeNull();
    });

    it('hides the tag row while the bar is open (#486)', () => {
      const fixture = create();
      fixture.componentRef.setInput('tags', [
        { id: 1, name: 'News', color: null, icon: null, position: 0 },
      ]);
      fixture.detectChanges();
      const element = fixture.nativeElement as HTMLElement;
      // The row is there before the search opens…
      expect(element.querySelector('.tagrow')).not.toBeNull();

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      // …and gone once it does: the pinned search bar stands alone rather than
      // sharing the top with a tag-filter row that duplicates a different axis.
      expect(element.querySelector('.tagrow')).toBeNull();
    });

    it('forwards the settled term from the field as its own search output', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;
      const fired: string[] = [];
      fixture.componentInstance.search.subscribe((term) => fired.push(term));

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();
      // The search-field component owns the debounce and the length floor; this
      // header only forwards whatever it settles on.
      const field = fixture.debugElement.query(By.directive(SearchFieldComponent))
        .componentInstance as SearchFieldComponent;
      field.search.emit('angular');
      expect(fired).toEqual(['angular']);
    });

    it('forwards searchLoading to the mobile bar field', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;
      fixture.componentRef.setInput('searchLoading', true);

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      const field = fixture.debugElement.query(By.directive(SearchFieldComponent))
        .componentInstance as SearchFieldComponent;
      expect(field.loading()).toBe(true);
    });

    it('restores the brand and account when the close control is clicked', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();
      (element.querySelector('[aria-label="Close search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(false);
      expect(element.querySelector('.brand')).not.toBeNull();
      expect(element.querySelector('[aria-haspopup="menu"]')).not.toBeNull();
    });

    it("carries a single ✕: the field's own, with none beside it (#550)", () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      // The open bar replaces the whole header, so every button in it belongs
      // to the search. Exactly one, and it is the field's own.
      const buttons = Array.from(element.querySelectorAll('header button'));
      expect(buttons).toHaveLength(1);
      expect(buttons[0].closest('app-search-field')).not.toBeNull();
    });

    it('stays open on a pointerdown outside the bar, so scrolling the results does not dismiss it (#486)', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();
      expect(fixture.componentInstance.searchOpen()).toBe(true);

      // On a phone the results list is "outside" the bar; a scroll touch on it
      // fires pointerdown. The bar must survive that — it closes only on its own
      // ✕ or on the two-step Escape (both covered below).
      document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }));
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(true);
    });

    it('clears without closing on a first Escape over a non-empty field', () => {
      // The two-step contract end to end: the first Escape only clears the
      // text (proven at the field level already), and here specifically it
      // must NOT also close the bar at the header level.
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      const input = element.querySelector('app-search-field input') as HTMLInputElement;
      input.value = 'cats';
      input.dispatchEvent(new Event('input'));
      fixture.detectChanges();

      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      fixture.detectChanges();

      expect(input.value).toBe('');
      expect(fixture.componentInstance.searchOpen()).toBe(true);
    });

    it('closes when the field reports Escape on an already-empty field', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      (element.querySelector('[aria-label="Search"]') as HTMLButtonElement).click();
      fixture.detectChanges();

      const input = element.querySelector('app-search-field input') as HTMLInputElement;
      input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
      fixture.detectChanges();

      expect(fixture.componentInstance.searchOpen()).toBe(false);
    });

    it('moves focus into the field on open and back to the trigger on close, twice over', () => {
      const fixture = create();
      const element = fixture.nativeElement as HTMLElement;

      function trigger(): HTMLButtonElement {
        return element.querySelector('[aria-label="Search"]') as HTMLButtonElement;
      }
      function fieldInput(): HTMLInputElement {
        return element.querySelector('app-search-field input') as HTMLInputElement;
      }
      function closeButton(): HTMLButtonElement {
        return element.querySelector('[aria-label="Close search"]') as HTMLButtonElement;
      }

      trigger().click();
      fixture.detectChanges();
      expect(document.activeElement).toBe(fieldInput());

      closeButton().click();
      fixture.detectChanges();
      expect(document.activeElement).toBe(trigger());

      trigger().click();
      fixture.detectChanges();
      expect(document.activeElement).toBe(fieldInput());

      closeButton().click();
      fixture.detectChanges();
      expect(document.activeElement).toBe(trigger());
    });
  });
});
