import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, Params, Router, convertToParamMap } from '@angular/router';
import { BehaviorSubject } from 'rxjs';
import { RelatedTrail } from './related-trail';

describe('RelatedTrail', () => {
  let queryParams: BehaviorSubject<ReturnType<typeof convertToParamMap>>;
  let navigate: jest.Mock;
  let trail: RelatedTrail;

  function routeTo(params: Params): void {
    queryParams.next(convertToParamMap(params));
    TestBed.tick();
  }

  function setUp(initial: Params): void {
    queryParams = new BehaviorSubject(convertToParamMap(initial));
    navigate = jest.fn(() => Promise.resolve(true));
    TestBed.configureTestingModule({
      providers: [
        RelatedTrail,
        { provide: ActivatedRoute, useValue: { queryParamMap: queryParams.asObservable() } },
        { provide: Router, useValue: { navigate } },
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

  it('returns to the article a jump left, and otherwise where the caller says', () => {
    setUp({ entry: 'A' });
    expect(trail.returnsTo('list')).toBe('list');
    expect(trail.returnsTo('article')).toBe('article');

    trail.record();
    routeTo({ entry: 'B' });

    expect(trail.returnsTo('list')).toBe('article');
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
    routeTo({ entry: 'A', link: 'M' });
    trail.stepBack();
    routeTo({ entry: 'A', link: 'L' });

    routeTo({ entry: 'A' });
    routeTo({ entry: 'A', link: 'L' });

    expect(trail.takeReturn()).toBe(false);
  });

  it('forgets the trail when the article closes to the list', () => {
    setUp({ entry: 'A' });
    trail.record();
    routeTo({ entry: 'B' });

    routeTo({});

    expect(trail.depth()).toBe(0);
  });
});
