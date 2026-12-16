import { TestBed } from '@angular/core/testing';
import {
  ActivatedRoute,
  NavigationCancel,
  NavigationCancellationCode,
  NavigationError,
  Params,
  Router,
  Event as RouterEvent,
  convertToParamMap,
  provideRouter,
} from '@angular/router';
import { BehaviorSubject, Subject } from 'rxjs';
import { RelatedTrail, TrailStop } from './related-trail';

function stop(entry: string, link: string | null = null): TrailStop {
  return { entry, link };
}

describe('RelatedTrail', () => {
  let queryParams: BehaviorSubject<ReturnType<typeof convertToParamMap>>;
  let navigate: jest.Mock;
  let routerEvents: Subject<RouterEvent>;
  let trail: RelatedTrail;

  function routeTo(params: Params): void {
    queryParams.next(convertToParamMap(params));
    TestBed.tick();
  }

  function setUp(initial: Params): void {
    queryParams = new BehaviorSubject(convertToParamMap(initial));
    navigate = jest.fn(() => Promise.resolve(true));
    routerEvents = new Subject();
    TestBed.configureTestingModule({
      providers: [
        RelatedTrail,
        { provide: ActivatedRoute, useValue: { queryParamMap: queryParams.asObservable() } },
        { provide: Router, useValue: { navigate, events: routerEvents } },
      ],
    });
    trail = TestBed.inject(RelatedTrail);
    TestBed.tick();
  }

  function navigatedTo(): Params {
    const [commands, extras] = navigate.mock.lastCall as [unknown[], { queryParams: Params }];
    expect(commands).toEqual([]);
    expect(extras).toEqual(expect.objectContaining({ queryParamsHandling: 'merge' }));
    return extras.queryParams;
  }

  it('steps back through every recorded jump, then has nothing left', () => {
    setUp({ entry: 'A' });

    trail.record();
    routeTo({ entry: 'B' });
    expect(trail.depth()).toBe(1);
    trail.record();
    routeTo({ entry: 'C' });
    expect(trail.depth()).toBe(2);

    expect(trail.stepBack()).toBe(true);
    expect(navigatedTo()).toEqual({ entry: 'B', link: null });
    routeTo({ entry: 'B' });
    expect(trail.depth()).toBe(1);

    expect(trail.stepBack()).toBe(true);
    expect(navigatedTo()).toEqual({ entry: 'A', link: null });
    routeTo({ entry: 'A' });
    expect(trail.depth()).toBe(0);

    navigate.mockClear();
    expect(trail.stepBack()).toBe(false);
    expect(navigate).not.toHaveBeenCalled();
  });

  it('steps back into the link reader a jump left', () => {
    setUp({ entry: 'A', link: 'L' });

    trail.record();
    routeTo({ entry: 'B' });

    expect(trail.stepBack()).toBe(true);
    expect(navigatedTo()).toEqual({ entry: 'A', link: 'L' });
  });

  it('forgets the trail when another article opens by any other way', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });

    routeTo({ entry: 'X' });

    expect(trail.depth()).toBe(0);
  });

  describe('replacing the topmost page', () => {
    const replacesUrl = () => (navigate.mock.lastCall as [unknown, { replaceUrl?: true }])[1];

    it('puts an article where a lone link was, with no step added', () => {
      setUp({ link: 'L' });

      trail.replaceTop({ entry: '9', link: null });
      expect(navigatedTo()).toEqual({ entry: '9', link: null });
      expect(replacesUrl().replaceUrl).toBe(true);
      routeTo({ entry: '9' });

      expect(trail.chain()).toEqual([stop('9')]);
    });

    it('leads back to the article the link was open over', () => {
      setUp({ entry: 'A', link: 'L' });

      trail.replaceTop({ entry: '9', link: null });
      routeTo({ entry: '9' });
      expect(trail.chain()).toEqual([stop('A'), stop('9')]);

      trail.stepBack();
      expect(navigatedTo()).toEqual({ entry: 'A', link: null });
    });

    it('puts a link back where its article was', () => {
      setUp({ entry: 'A' });
      trail.record();
      routeTo({ entry: 'B' });

      trail.replaceTop({ entry: null, link: 'L' });
      routeTo({ link: 'L' });

      expect(trail.chain()).toEqual([stop('A'), { entry: null, link: 'L' }]);
    });
  });

  it('records a double tap on a card once', () => {
    setUp({ entry: 'A' });

    trail.record();
    trail.record();
    routeTo({ entry: 'B' });

    expect(trail.depth()).toBe(1);
  });

  it('tells the article it stepped back to, once, that it was returned to (#2965)', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });
    expect(trail.takeReturn()).toBe(false);

    trail.stepBack();
    routeTo({ entry: 'A' });

    expect(trail.takeReturn()).toBe(true);
    expect(trail.takeReturn()).toBe(false);
  });

  it('tells a return the article takes before the route has settled (#2965)', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });

    trail.stepBack();
    queryParams.next(convertToParamMap({ entry: 'A' }));

    expect(trail.takeReturn()).toBe(true);
    TestBed.tick();
    expect(trail.takeReturn()).toBe(false);
  });

  it('forgets a return no article took once the reader moves on (#2965)', () => {
    setUp({ entry: 'A', link: 'L' });
    trail.record();
    routeTo({ entry: 'B' });
    trail.stepBack();
    routeTo({ entry: 'A', link: 'L' });

    routeTo({ entry: 'A' });
    routeTo({ entry: 'A', link: 'L' });

    expect(trail.takeReturn()).toBe(false);
  });

  it('keeps the chain until the route has changed', () => {
    setUp({ entry: 'A' });
    trail.record();
    expect(trail.chain()).toEqual([stop('A')]);
    routeTo({ entry: 'B' });
    expect(trail.chain()).toEqual([stop('A'), stop('B')]);

    trail.stepBack();
    expect(trail.chain()).toEqual([stop('A'), stop('B')]);
    routeTo({ entry: 'A' });

    expect(trail.chain()).toEqual([stop('A')]);
  });

  it('starts a new chain when the route changes any other way', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });

    routeTo({ entry: 'X' });

    expect(trail.chain()).toEqual([stop('X')]);
  });

  it('keeps the chain when a link opens or closes over the current article', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });

    routeTo({ entry: 'B', link: 'L' });
    expect(trail.chain()).toEqual([stop('A'), stop('B', 'L')]);

    routeTo({ entry: 'B' });
    expect(trail.chain()).toEqual([stop('A'), stop('B')]);
  });

  it('a jump that keeps the entry layers its link on the current stop', () => {
    setUp({ entry: 'A' });

    trail.record();
    routeTo({ entry: 'A', link: 'L' });

    expect(trail.chain()).toEqual([stop('A', 'L')]);
  });

  it('closes the link of a stop below the top', () => {
    setUp({ entry: 'A', link: 'L' });
    trail.record();
    routeTo({ entry: 'B' });

    trail.closeLinkAt(0);
    expect(navigatedTo()).toEqual({ entry: 'A', link: null });
    routeTo({ entry: 'A' });

    expect(trail.chain()).toEqual([stop('A')]);
  });

  it('steps back from a stop below the top', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });
    trail.record();
    routeTo({ entry: 'C' });

    expect(trail.stepBackFrom(1)).toBe(true);
    expect(navigatedTo()).toEqual({ entry: 'A', link: null });
    routeTo({ entry: 'A' });
    expect(trail.chain()).toEqual([stop('A')]);

    navigate.mockClear();
    expect(trail.stepBackFrom(0)).toBe(false);
    expect(navigate).not.toHaveBeenCalled();
  });

  it('cuts the chain to the article it is on when back finds it already open', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });
    trail.record();
    routeTo({ entry: 'A' });
    expect(trail.chain()).toEqual([stop('A'), stop('B'), stop('A')]);
    navigate.mockClear();

    expect(trail.stepBackFrom(1)).toBe(true);

    expect(navigate).not.toHaveBeenCalled();
    expect(trail.chain()).toEqual([stop('A')]);
  });

  it('steps back once for a double tap on back', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });
    trail.record();
    routeTo({ entry: 'C' });

    trail.stepBack();
    trail.stepBack();
    expect(navigate).toHaveBeenCalledTimes(2);
    expect(navigatedTo()).toEqual({ entry: 'B', link: null });
    routeTo({ entry: 'B' });

    expect(trail.chain()).toEqual([stop('A'), stop('B')]);
  });

  it('cuts the chain at once when closing a link that is not open', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });

    trail.closeLinkAt(1);
    expect(navigate).not.toHaveBeenCalled();
    expect(trail.chain()).toEqual([stop('A'), stop('B')]);
    routeTo({ entry: 'X' });

    expect(trail.chain()).toEqual([stop('X')]);
  });

  it('forgets a step back the route never made', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });
    trail.stepBack();

    routeTo({ entry: 'X' });
    routeTo({ entry: 'A' });

    expect(trail.chain()).toEqual([stop('A')]);
  });

  it('forgets the trail when the article closes to the list', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });

    routeTo({});

    expect(trail.depth()).toBe(0);
  });

  describe('when the browser goes back', () => {
    function openThree(): void {
      setUp({ entry: 'A' });
      trail.record();
      routeTo({ entry: 'B' });
      trail.record();
      routeTo({ entry: 'C' });
    }

    it('cuts the chain to the article it lands on', () => {
      openThree();

      routeTo({ entry: 'B' });
      expect(trail.chain()).toEqual([stop('A'), stop('B')]);

      routeTo({ entry: 'A' });
      expect(trail.chain()).toEqual([stop('A')]);
    });

    it('cuts the chain past several articles at once', () => {
      openThree();

      routeTo({ entry: 'A' });

      expect(trail.chain()).toEqual([stop('A')]);
    });

    it('cuts to the nearest of two stops at one article', () => {
      setUp({ entry: 'A' });
      for (const entry of ['B', 'A', 'C']) {
        trail.record();
        routeTo({ entry });
      }

      routeTo({ entry: 'A' });

      expect(trail.chain()).toEqual([stop('A'), stop('B'), stop('A')]);
    });
  });

  describe('a jump the router never makes', () => {
    const CLOSED: TrailStop = { entry: null, link: null };

    it.each([
      ['fails', () => new NavigationError(1, '/?entry=B', new Error('chunk'))],
      [
        'is cancelled',
        () => new NavigationCancel(1, '/?entry=B', '', NavigationCancellationCode.GuardRejected),
      ],
    ])('is forgotten when the navigation %s', (_outcome, event) => {
      setUp({ entry: 'A' });
      trail.record();

      routerEvents.next(event());
      routeTo({ entry: 'X' });

      expect(trail.chain()).toEqual([stop('X')]);
    });

    it('is still expected when a newer navigation supersedes it', () => {
      setUp({ entry: 'A' });
      trail.record();

      routerEvents.next(
        new NavigationCancel(
          1,
          '/?entry=B',
          '',
          NavigationCancellationCode.SupersededByNewNavigation,
        ),
      );
      routeTo({ entry: 'B' });

      expect(trail.chain()).toEqual([stop('A'), stop('B')]);
    });

    it('never puts the closed reader into a chain, above an article or beneath one', () => {
      setUp({ entry: 'A' });
      trail.record();
      routeTo({});
      expect(trail.chain()).toEqual([CLOSED]);

      trail.record();
      routeTo({ entry: 'X' });

      expect(trail.chain()).toEqual([stop('X')]);
    });
  });

  describe('on the real router', () => {
    let router: Router;

    beforeEach(async () => {
      TestBed.configureTestingModule({ providers: [RelatedTrail, provideRouter([])] });
      router = TestBed.inject(Router);
      await router.navigateByUrl('/?entry=A');
      trail = TestBed.inject(RelatedTrail);
      TestBed.tick();
    });

    const open = (entry: string) => router.navigate([], { queryParams: { entry } });

    function tapRelated(entry: string): Promise<boolean> {
      trail.record();
      return open(entry);
    }

    it('appends a double-tapped article once', async () => {
      const first = tapRelated('B');
      await Promise.all([first, tapRelated('B')]);
      TestBed.tick();

      expect(trail.chain()).toEqual([stop('A'), stop('B')]);
    });

    it('forgets a jump to the article already on its way', async () => {
      await tapRelated('B');
      TestBed.tick();
      await tapRelated('B');

      await open('X');
      TestBed.tick();

      expect(trail.chain()).toEqual([stop('X')]);
    });
  });
});
