import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ListHeaderComponent } from './list-header.component';
import { Selection } from '../../query/query';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

const offline = signal(false);

function mount(selection: Selection, title: string): HTMLElement {
  TestBed.configureTestingModule({
    imports: [ListHeaderComponent, provideTranslocoTesting()],
    providers: [provideRouter([]), ...provideConnectivityForTest(offline)],
  });
  const fixture = TestBed.createComponent(ListHeaderComponent);
  fixture.componentRef.setInput('selection', selection);
  fixture.componentRef.setInput('title', title);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

describe('ListHeaderComponent', () => {
  beforeEach(() => offline.set(false));

  it('greys out refresh offline (#2830)', () => {
    offline.set(true);
    const element = mount({ kind: 'all', unread: true }, 'All items');

    expect(element.querySelector<HTMLButtonElement>('.refresh')?.disabled).toBe(true);
  });

  it('leads with the network logo and offers only refresh', () => {
    const element = mount({ kind: 'notifications', network: 'bluesky' }, 'Notifications');

    expect(element.querySelector('h2 app-network-logo')).not.toBeNull();
    expect(element.querySelector('.refresh')).not.toBeNull();
    expect(element.querySelector('.list-order')).toBeNull();
    expect(element.querySelector('.unread-switch')).toBeNull();
    expect(element.querySelector('.mark-all')).toBeNull();
    expect(element.querySelector('.title-count')).toBeNull();
  });

  it('leads with the content handed to it in place of the glyph (#3132)', () => {
    @Component({
      imports: [ListHeaderComponent],
      template: `<ng-template #back><span class="back"></span></ng-template>
        <app-list-header [selection]="selection" title="" [titleLead]="back" />`,
    })
    class HostComponent {
      readonly selection: Selection = { kind: 'search', term: 'angular', unread: false };
    }
    TestBed.configureTestingModule({
      imports: [HostComponent, provideTranslocoTesting()],
      providers: provideConnectivityForTest(),
    });
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    const lead = (fixture.nativeElement as HTMLElement).querySelector('h2 > .lead');

    expect(lead?.querySelector('.back')).not.toBeNull();
    expect(lead?.querySelector('app-icon')).toBeNull();
  });

  describe('a label folder inside Kept or Favorites (#2652)', () => {
    afterEach(() => TestBed.resetTestingModule());

    it("leads with the label's glyph instead of the collection icon", () => {
      TestBed.configureTestingModule({
        imports: [ListHeaderComponent, provideTranslocoTesting()],
        providers: provideConnectivityForTest(),
      });
      const fixture = TestBed.createComponent(ListHeaderComponent);
      fixture.componentRef.setInput('selection', { kind: 'kept', label: 3 });
      fixture.componentRef.setInput('title', 'Work');
      fixture.componentRef.setInput('titleLabel', { icon: 'rocket', color: null });
      fixture.detectChanges();
      const heading = (fixture.nativeElement as HTMLElement).querySelector('h2');

      expect(heading?.querySelector('app-label-glyph')?.textContent).toContain('rocket');
      expect(heading?.textContent).not.toContain('bookmark');
    });

    it('keeps the collection icon for the whole collection', () => {
      const heading = mount({ kind: 'kept' }, 'Kept').querySelector('h2');

      expect(heading?.querySelector('app-label-glyph')).toBeNull();
      expect(heading?.textContent).toContain('bookmark');
    });

    it('leads the list of labelled articles with the label icon (#3215)', () => {
      const icon = mount({ kind: 'labeled', unread: false }, 'Labels').querySelector('h2 app-icon');

      expect(icon?.textContent?.trim()).toBe('label');
    });
  });

  describe('the unread switch over the collections (#3228)', () => {
    afterEach(() => TestBed.resetTestingModule());

    it.each<Selection>([
      { kind: 'labeled', unread: false },
      { kind: 'labeled', unread: false, label: 3 },
    ])('offers it over $kind $label', (selection) => {
      expect(mount(selection, 'Labels').querySelector('.unread-switch')).not.toBeNull();
    });

    it.each<Selection>([
      { kind: 'favorites' },
      { kind: 'favorites', label: 3 },
      { kind: 'kept' },
      { kind: 'kept', label: 'unlabeled' },
    ])('offers none over $kind $label', (selection) => {
      expect(mount(selection, 'Kept').querySelector('.unread-switch')).toBeNull();
    });
  });

  describe("a story's whole title in the collapsed phone bar (#2353)", () => {
    afterEach(() => TestBed.resetTestingModule());

    it("marks a Trending story's header, whose collapsed title wraps", () => {
      const element = mount({ kind: 'trending-story', id: 42, unread: false }, 'Harbour strike');

      expect(element.classList).toContain('is-story');
    });

    it("leaves every other list's header unmarked", () => {
      const element = mount({ kind: 'all', unread: false }, 'All items');

      expect(element.classList).not.toContain('is-story');
    });
  });

  it('carries no muted count: Settings is the way to muted posts (#2649)', () => {
    const element = mount({ kind: 'tag', id: 3, unread: false }, 'Tech');

    expect(element.querySelector('.muted-link, .muted-chip')).toBeNull();
  });
});
