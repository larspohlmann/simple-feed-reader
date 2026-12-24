import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideRouteListForTest } from '../../../../testing/list-context-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { ConnectivityService } from '../../../offline/connectivity.service';
import { CatalogAvailability } from '../../feeds/catalog/catalog-availability';
import { SubscriptionDto } from '../../models';
import { Selection } from '../../query/query';
import { ListHeading } from '../../shell/list-heading.service';
import { SubscriptionsStore } from '../../state/subscriptions.store';
import { ListEmptyStateComponent } from './list-empty-state.component';

describe('ListEmptyStateComponent', () => {
  const OFFLINE_COPY = "This list isn't available offline.";
  const offline = signal(false);

  const render = (selection: Selection): string => {
    TestBed.configureTestingModule({
      imports: [ListEmptyStateComponent, provideTranslocoTesting()],
      providers: [
        provideRouter([]),
        { provide: ConnectivityService, useValue: { offline } },
        { provide: CatalogAvailability, useValue: { knownEmpty: signal(false) } },
        {
          provide: SubscriptionsStore,
          useValue: { resolved: signal(true), subscriptions: signal<SubscriptionDto[]>([]) },
        },
        { provide: ListHeading, useValue: { titleCount: signal({ value: 0, counts: 'items' }) } },
        ...provideRouteListForTest({ loading: signal(false), reload: jest.fn() }),
      ],
    });
    const fixture = TestBed.createComponent(ListEmptyStateComponent);
    fixture.componentRef.setInput('selection', selection);
    fixture.detectChanges();
    return (fixture.nativeElement as HTMLElement).textContent?.trim() ?? '';
  };

  beforeEach(() => offline.set(false));

  it('says a list is not available offline', () => {
    offline.set(true);
    expect(render({ kind: 'all', unread: true })).toBe(OFFLINE_COPY);
  });

  it('keeps the usual message online', () => {
    expect(render({ kind: 'all', unread: false })).toContain('Nothing here yet.');
  });

  it('says a label without unread posts is read to its end, as every unread list (#3228)', () => {
    const everyList = render({ kind: 'all', unread: true });
    TestBed.resetTestingModule();

    expect(everyList).toContain("You're all caught up.");
    expect(render({ kind: 'labeled', unread: true, label: 3 })).toBe(everyList);
  });

  it('keeps the usual message for Kept, which is stored for offline', () => {
    offline.set(true);
    expect(render({ kind: 'kept' })).not.toContain(OFFLINE_COPY);
  });
});
