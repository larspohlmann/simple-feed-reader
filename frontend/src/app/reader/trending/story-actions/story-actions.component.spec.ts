import { signal } from '@angular/core';
import { of } from 'rxjs';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { aFollowedStoryWire, aStory } from '../../../../testing/entry-testing';
import { DigestAvailabilityService } from '../../../core/preferences/digest-availability.service';
import { PreferencesService } from '../../../core/preferences/preferences.service';
import { StoryDigest } from '../story-digest';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { TrendingApi } from '../trending-api';
import { StoryRef, TrendingStoryDto } from '../trending.models';
import { STORY_ACTIONS, StoryActions } from './story-actions';
import { StoryActionsComponent } from './story-actions.component';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

describe('StoryActionsComponent (#2128)', () => {
  const follow = jest.fn();
  const hide = jest.fn();
  const isFollowed = (story: TrendingStoryDto) => story.followed;
  const digestInclusion = jest.fn<boolean | null, [StoryRef]>();
  const toggleDigest = jest.fn();
  const actions: StoryActions = { follow, hide, isFollowed, digestInclusion, toggleDigest };
  const provided = signal<StoryActions | null>(actions);

  const mount = (story: TrendingStoryDto) => {
    TestBed.configureTestingModule({
      imports: [StoryActionsComponent, provideTranslocoTesting()],
      providers: [...provideConnectivityForTest(), { provide: STORY_ACTIONS, useValue: provided }],
    });
    return render(story);
  };
  const render = (story: TrendingStoryDto) => {
    const fixture = TestBed.createComponent(StoryActionsComponent);
    fixture.componentRef.setInput('story', story);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  };
  const card = (followed = false) => aStory({ id: 12, followed });
  const buttons = (element: HTMLElement) => [...element.querySelectorAll('button')];
  const labels = (element: HTMLElement) =>
    buttons(element).map((button) => button.getAttribute('aria-label'));
  const glyph = (button: HTMLButtonElement) => button.querySelector('app-icon')!;

  beforeEach(() => {
    follow.mockReset();
    hide.mockReset();
    digestInclusion.mockReset().mockReturnValue(null);
    toggleDigest.mockReset();
    provided.set(actions);
  });

  it('groups Hide before Follow under the story', () => {
    const element = mount(card());

    expect(element.querySelector('.story-actions')!.getAttribute('aria-label')).toBe('Story');
    expect(labels(element)).toEqual(['Hide story', 'Follow story']);
  });

  it('offers to follow an unfollowed story with an empty bell, not pressed', () => {
    const [, toggle] = buttons(mount(card(false)));

    expect(toggle.getAttribute('aria-pressed')).toBe('false');
    expect(toggle.getAttribute('title')).toBe(
      'Follow this story — what joins it shows in the sidebar',
    );
    expect(glyph(toggle).textContent!.trim()).toBe('notification_add');
    expect(glyph(toggle).classList.contains('filled')).toBe(false);
  });

  it('shows a followed story pressed, with a filled ringing bell that unfollows', () => {
    const [, toggle] = buttons(mount(card(true)));

    expect(toggle.getAttribute('aria-label')).toBe('Unfollow story');
    expect(toggle.getAttribute('aria-pressed')).toBe('true');
    expect(toggle.getAttribute('title')).toBe('Stop following this story');
    expect(glyph(toggle).textContent!.trim()).toBe('notifications_active');
    expect(glyph(toggle).classList.contains('filled')).toBe(true);
  });

  it('unfollowing from the sidebar unfollows the card', () => {
    TestBed.configureTestingModule({
      providers: [
        ...provideConnectivityForTest(),
        {
          provide: TrendingApi,
          useValue: {
            followed: () => of({ stories: [] }),
            unfollow: () => of(undefined),
          },
        },
      ],
    });
    const followedStories = () => TestBed.inject(FollowedStoriesStore);
    provided.set({ ...actions, isFollowed: (story) => followedStories().isFollowed(story) });
    const element = mount(card(true));

    followedStories().unfollow(12);
    TestBed.tick();

    const [, toggle] = buttons(element);
    expect(toggle.getAttribute('aria-pressed')).toBe('false');
    expect(glyph(toggle).textContent!.trim()).toBe('notification_add');
  });

  it("follows the sidebar's digest switch while mounted (#3275)", () => {
    TestBed.configureTestingModule({
      imports: [StoryActionsComponent, provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(),
        { provide: STORY_ACTIONS, useValue: provided },
        {
          provide: TrendingApi,
          useValue: {
            followed: () => of({ stories: [aFollowedStoryWire({ id: 12 })] }),
            setStoryInDigest: () => of(undefined),
          },
        },
        { provide: PreferencesService, useValue: { trendingEnabled: signal(true) } },
        { provide: DigestAvailabilityService, useValue: { digestOn: signal(true) } },
      ],
    });
    const followedStories = TestBed.inject(FollowedStoriesStore);
    const storyDigest = TestBed.inject(StoryDigest);
    provided.set({ ...actions, digestInclusion: (story) => storyDigest.inclusion(story) });
    followedStories.load();
    const [, , envelope] = buttons(render(card(true)));
    expect(envelope.getAttribute('aria-pressed')).toBe('false');

    followedStories.setIncludeInDigest(12, true);
    TestBed.tick();

    expect(envelope.getAttribute('aria-pressed')).toBe('true');
  });

  it('leaves Hide unmarked, since it is no toggle', () => {
    const [hideButton] = buttons(mount(card()));

    expect(hideButton.hasAttribute('aria-pressed')).toBe(false);
    expect(hideButton.getAttribute('title')).toBe(
      'Hide this story from Trending — it stays hidden as it grows',
    );
  });

  it('offers no digest switch while the story has none', () => {
    expect(labels(mount(card(true)))).toEqual(['Hide story', 'Unfollow story']);
  });

  it('puts the digest switch third, after Hide and the bell', () => {
    digestInclusion.mockReturnValue(false);

    expect(labels(mount(card(true)))).toEqual([
      'Hide story',
      'Unfollow story',
      'Include in digest',
    ]);
  });

  it('shows a story outside the digest with an unpressed envelope', () => {
    digestInclusion.mockReturnValue(false);

    const [, , envelope] = buttons(mount(card(true)));

    expect(glyph(envelope).textContent!.trim()).toBe('mail');
    expect(glyph(envelope).classList.contains('filled')).toBe(false);
    expect(envelope.getAttribute('aria-pressed')).toBe('false');
    expect(envelope.getAttribute('title')).toBe('Include in digest');
  });

  it('shows a story in the digest with a pressed envelope, still outlined', () => {
    digestInclusion.mockReturnValue(true);

    const [, , envelope] = buttons(mount(card(true)));

    expect(glyph(envelope).textContent!.trim()).toBe('mail');
    expect(glyph(envelope).classList.contains('filled')).toBe(false);
    expect(envelope.getAttribute('aria-pressed')).toBe('true');
    expect(envelope.classList.contains('on')).toBe(true);
    expect(envelope.getAttribute('title')).toBe('In the digest');
    expect(envelope.getAttribute('aria-label')).toBe('Include in digest');
  });

  it('runs each action on its card without the click reaching the card', () => {
    digestInclusion.mockReturnValue(false);
    const story = card(true);
    const element = mount(story);
    const cardClicks = jest.fn();
    element.addEventListener('click', cardClicks);

    buttons(element).forEach((button) => button.click());

    expect(follow).toHaveBeenCalledWith(story);
    expect(hide).toHaveBeenCalledWith(story);
    expect(toggleDigest).toHaveBeenCalledWith(story);
    expect(cardClicks).not.toHaveBeenCalled();
  });

  it('offers nothing while the list provides no story actions', () => {
    provided.set(null);

    expect(mount(card()).querySelector('.story-actions')).toBeNull();
  });

  it('offers nothing on a card rendered outside the reader shell', () => {
    TestBed.configureTestingModule({
      providers: provideConnectivityForTest(),
      imports: [StoryActionsComponent, provideTranslocoTesting()],
    });
    const fixture = TestBed.createComponent(StoryActionsComponent);
    fixture.componentRef.setInput('story', card());
    fixture.detectChanges();

    expect((fixture.nativeElement as HTMLElement).querySelector('.story-actions')).toBeNull();
  });
});
