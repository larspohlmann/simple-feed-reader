import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ListHeaderComponent } from './list-header.component';
import { Selection } from '../../query/query';

function mount(selection: Selection, title: string, mutedCount = 0): HTMLElement {
  TestBed.configureTestingModule({
    imports: [ListHeaderComponent, provideTranslocoTesting()],
    providers: [provideRouter([])],
  });
  const fixture = TestBed.createComponent(ListHeaderComponent);
  fixture.componentRef.setInput('selection', selection);
  fixture.componentRef.setInput('title', title);
  fixture.componentRef.setInput('mutedCount', mutedCount);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

describe('ListHeaderComponent', () => {
  it('leads with the network logo and offers only refresh', () => {
    const element = mount({ kind: 'notifications', network: 'bluesky' }, 'Notifications');

    expect(element.querySelector('h2 app-network-logo')).not.toBeNull();
    expect(element.querySelector('.refresh')).not.toBeNull();
    expect(element.querySelector('.list-order')).toBeNull();
    expect(element.querySelector('.unread-switch')).toBeNull();
    expect(element.querySelector('.mark-all')).toBeNull();
    expect(element.querySelector('.title-count')).toBeNull();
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

  describe('the muted chip (#2649)', () => {
    afterEach(() => TestBed.resetTestingModule());

    it('shows the muted chip on a tag list with mutes', () => {
      const element = mount({ kind: 'tag', id: 3, unread: false }, 'Tech', 2);

      const chip = element.querySelector<HTMLAnchorElement>('.muted-chip');
      expect(chip?.textContent?.trim()).toBe('2 muted');
      expect(chip?.getAttribute('href')).toContain('muted=1');
    });

    it('hides the chip at zero and on favorites', () => {
      expect(
        mount({ kind: 'tag', id: 3, unread: false }, 'Tech', 0).querySelector('.muted-chip'),
      ).toBeNull();
      TestBed.resetTestingModule();
      expect(mount({ kind: 'favorites' }, 'Favorites', 2).querySelector('.muted-chip')).toBeNull();
    });
  });
});
