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

  it('has no switch on a story just followed until the reload brings its row', () => {
    const storyDigest = setup();
    followedRows.mockReturnValueOnce(of({ stories: [] }));
    const followedStories = TestBed.inject(FollowedStoriesStore);
    followedStories.load();
    const story = { id: 3, followed: false };

    followedStories.setFollowing(3, true).subscribe();
    expect(followedStories.isFollowed(story)).toBe(true);
    expect(storyDigest.inclusion(story)).toBeNull();

    followAnswer.next();
    followAnswer.complete();
    expect(storyDigest.inclusion(story)).toBe(false);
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
