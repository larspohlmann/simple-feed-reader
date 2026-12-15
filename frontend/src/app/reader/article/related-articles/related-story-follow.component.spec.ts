import { signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { FollowedStoriesStore } from '../../state/followed-stories.store';
import { TrendingFollowAction } from '../../trending/trending-follow-action';
import { StoryRef } from '../../trending/trending.models';
import { RelatedStoryFollowComponent } from './related-story-follow.component';

describe('RelatedStoryFollowComponent (#2975)', () => {
  const toggle = jest.fn();
  let following: ReturnType<typeof signal<boolean>>;

  function mount(story: StoryRef, offline = false) {
    toggle.mockReset();
    following = signal(story.followed);
    TestBed.configureTestingModule({
      imports: [RelatedStoryFollowComponent, provideTranslocoTesting()],
      providers: [
        { provide: FollowedStoriesStore, useValue: { isFollowed: () => following() } },
        provideConnectivityForTest(signal(offline)),
      ],
    });
    TestBed.overrideComponent(RelatedStoryFollowComponent, {
      set: { providers: [{ provide: TrendingFollowAction, useValue: { toggle } }] },
    });
    const fixture = TestBed.createComponent(RelatedStoryFollowComponent);
    fixture.componentRef.setInput('story', story);
    fixture.detectChanges();
    const button = (fixture.nativeElement as HTMLElement).querySelector('button')!;
    return { fixture, button };
  }

  const icon = (button: HTMLElement) => button.querySelector('app-icon')!.textContent!.trim();

  it('offers to follow an unfollowed story', () => {
    const { button } = mount({ id: 12, followed: false });

    expect(button.textContent).toContain('Follow story');
    expect(button.getAttribute('aria-label')).toBe('Follow story');
    expect(icon(button)).toBe('notification_add');
  });

  it('offers to unfollow a followed story', () => {
    const { button } = mount({ id: 12, followed: true });

    expect(button.textContent).toContain('Unfollow story');
    expect(button.getAttribute('aria-label')).toBe('Unfollow story');
    expect(icon(button)).toBe('notifications_active');
  });

  it('follows the followed stories, not the answer it was given', () => {
    const { fixture, button } = mount({ id: 12, followed: true });

    following.set(false);
    fixture.detectChanges();

    expect(button.getAttribute('aria-label')).toBe('Follow story');
    expect(icon(button)).toBe('notification_add');
  });

  it('toggles the story once per click', () => {
    const { button } = mount({ id: 12, followed: false });

    button.click();

    expect(toggle).toHaveBeenCalledTimes(1);
    expect(toggle).toHaveBeenCalledWith({ id: 12, followed: false });
  });

  it('waits for the server while offline', () => {
    const { button } = mount({ id: 12, followed: false }, true);

    expect(button.disabled).toBe(true);
  });
});
