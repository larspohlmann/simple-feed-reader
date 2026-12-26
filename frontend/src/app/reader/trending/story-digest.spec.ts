import { WritableSignal, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { Subject, of } from 'rxjs';
import { aFollowedStoryWire } from '../../../testing/entry-testing';
import { DigestAvailabilityService } from '../../core/preferences/digest-availability.service';
import { PreferencesService } from '../../core/preferences/preferences.service';
import { FollowedStoriesStore } from '../state/followed-stories.store';
import { StoryDigest } from './story-digest';
import { TrendingApi } from './trending-api';
import { FollowedStoryWire } from './trending.models';

describe('StoryDigest (#3275)', () => {
  const followed = { id: 3, followed: true };
  let digestOn: WritableSignal<boolean>;
  let setStoryInDigest: jest.Mock;
  let unfollowAnswer: Subject<void>;
  let followAnswer: Subject<void>;
  let followedRows: jest.Mock;

  function setup(row: Partial<FollowedStoryWire> = {}): StoryDigest {
    TestBed.configureTestingModule({
      providers: [
        {
          provide: TrendingApi,
          useValue: {
            followed: followedRows.mockReturnValue(
              of({ stories: [aFollowedStoryWire({ id: 3, ...row })] }),
            ),
            follow: () => followAnswer,
            unfollow: () => unfollowAnswer,
            setStoryInDigest,
          },
        },
        { provide: PreferencesService, useValue: { trendingEnabled: signal(true) } },
        { provide: DigestAvailabilityService, useValue: { digestOn } },
      ],
    });
    return TestBed.inject(StoryDigest);
  }

  function loaded(row: Partial<FollowedStoryWire> = {}): StoryDigest {
    const storyDigest = setup(row);
    TestBed.inject(FollowedStoriesStore).load();
    return storyDigest;
  }

  beforeEach(() => {
    digestOn = signal(true);
    setStoryInDigest = jest.fn(() => of(undefined));
    unfollowAnswer = new Subject<void>();
    followAnswer = new Subject<void>();
    followedRows = jest.fn();
  });
  afterEach(() => localStorage.clear());

  it('has no switch on a story the reader does not follow', () => {
    expect(loaded().inclusion({ id: 9, followed: false })).toBeNull();
  });

  it('has no switch while the digest is off, and gets it back with the digest', () => {
    const storyDigest = loaded();

    digestOn.set(false);
    expect(storyDigest.inclusion(followed)).toBeNull();

    digestOn.set(true);
    expect(storyDigest.inclusion(followed)).toBe(false);
  });

  it.each([false, true])(
    'says whether a followed story is in the digest: %s',
    (includeInDigest) => {
      expect(loaded({ includeInDigest }).inclusion(followed)).toBe(includeInDigest);
    },
  );

  it('has no switch until the followed row has arrived', () => {
    const storyDigest = setup();

    expect(storyDigest.inclusion(followed)).toBeNull();

    TestBed.inject(FollowedStoriesStore).load();
    expect(storyDigest.inclusion(followed)).toBe(false);
  });

  describe('on a story just followed (#3277)', () => {
    const story = { id: 3, followed: false };
    let reload: Subject<{ stories: FollowedStoryWire[] }>;

    function follow(): StoryDigest {
      const storyDigest = setup();
      reload = new Subject();
      followedRows.mockReturnValueOnce(of({ stories: [] })).mockReturnValueOnce(reload);
      const followedStories = TestBed.inject(FollowedStoriesStore);
      followedStories.load();
      followedStories.setFollowing(3, true).subscribe({ error: () => undefined });
      return storyDigest;
    }

    it('has the switch at once, off, and still once its row is there', () => {
      const storyDigest = follow();
      expect(storyDigest.inclusion(story)).toBe(false);

      followAnswer.next();
      expect(storyDigest.inclusion(story)).toBe(false);

      reload.next({ stories: [aFollowedStoryWire({ id: 3 })] });
      expect(storyDigest.inclusion(story)).toBe(false);
      expect(setStoryInDigest).not.toHaveBeenCalled();
    });

    it.each(['before the follow is saved', 'before its row is there'])(
      'shows a choice made %s throughout, and sends it once',
      (moment) => {
        setStoryInDigest.mockReturnValue(new Subject());
        const storyDigest = follow();
        if (moment === 'before its row is there') followAnswer.next();

        storyDigest.toggle(story);
        expect(storyDigest.inclusion(story)).toBe(true);
        expect(setStoryInDigest).not.toHaveBeenCalled();

        if (moment === 'before the follow is saved') followAnswer.next();
        expect(storyDigest.inclusion(story)).toBe(true);

        reload.next({ stories: [aFollowedStoryWire({ id: 3 })] });
        expect(storyDigest.inclusion(story)).toBe(true);
        expect(setStoryInDigest.mock.calls).toEqual([[3, true]]);
      },
    );

    it('sends nothing for a choice taken back before its row is there', () => {
      const storyDigest = follow();
      storyDigest.toggle(story);
      expect(storyDigest.inclusion(story)).toBe(true);
      storyDigest.toggle(story);

      followAnswer.next();
      reload.next({ stories: [aFollowedStoryWire({ id: 3 })] });

      expect(storyDigest.inclusion(story)).toBe(false);
      expect(setStoryInDigest).not.toHaveBeenCalled();
    });

    it('hands a choice to the row a poll brings while the follow is still out', () => {
      const saved = new Subject<void>();
      setStoryInDigest.mockReturnValue(saved);
      const storyDigest = follow();
      const followedStories = TestBed.inject(FollowedStoriesStore);
      const shownInSidebar = () => followedStories.byId(3)?.includeInDigest;
      storyDigest.toggle(story);

      followedStories.load();
      reload.next({ stories: [aFollowedStoryWire({ id: 3 })] });
      expect([storyDigest.inclusion(story), shownInSidebar()]).toEqual([true, true]);

      followedStories.setIncludeInDigest(3, false);
      expect([storyDigest.inclusion(story), shownInSidebar()]).toEqual([false, false]);

      saved.next();
      expect(setStoryInDigest.mock.calls).toEqual([
        [3, true],
        [3, false],
      ]);
    });

    it('sends a choice with the next load when the one after the follow fails', () => {
      const storyDigest = follow();
      storyDigest.toggle(story);
      followAnswer.next();
      reload.error(new Error('down'));
      expect(storyDigest.inclusion(story)).toBe(true);

      TestBed.inject(FollowedStoriesStore).load();

      expect(storyDigest.inclusion(story)).toBe(true);
      expect(setStoryInDigest.mock.calls).toEqual([[3, true]]);
    });

    it('loses the switch and the choice when the follow fails', () => {
      const storyDigest = follow();
      storyDigest.toggle(story);

      followAnswer.error(new Error('down'));
      expect(storyDigest.inclusion(story)).toBeNull();

      followAnswer = new Subject<void>();
      TestBed.inject(FollowedStoriesStore).setFollowing(3, true).subscribe();
      expect(storyDigest.inclusion(story)).toBe(false);
      expect(setStoryInDigest).not.toHaveBeenCalled();
    });
  });

  it('loses the switch as soon as the story is unfollowed', () => {
    const storyDigest = loaded();

    TestBed.inject(FollowedStoriesStore).unfollow(3);

    expect(storyDigest.inclusion(followed)).toBeNull();
  });

  it('switches the story in and out', () => {
    const answer = new Subject<void>();
    setStoryInDigest.mockReturnValueOnce(answer);
    const storyDigest = loaded();

    storyDigest.toggle(followed);
    expect(setStoryInDigest).toHaveBeenLastCalledWith(3, true);
    expect(storyDigest.inclusion(followed)).toBe(true);

    answer.next();
    answer.complete();
    storyDigest.toggle(followed);
    expect(setStoryInDigest).toHaveBeenLastCalledWith(3, false);
    expect(storyDigest.inclusion(followed)).toBe(false);
  });

  it('sends nothing for a story without a switch', () => {
    const storyDigest = loaded();
    digestOn.set(false);

    storyDigest.toggle(followed);

    expect(setStoryInDigest).not.toHaveBeenCalled();
  });
});
