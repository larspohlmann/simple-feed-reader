import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { aStory } from '../../../../testing/entry-testing';
import { TrendingStoryDto, TrendingWindow } from '../trending.models';
import { StorySourceCountComponent } from './story-source-count.component';

function mount(
  story: TrendingStoryDto,
  window: TrendingWindow | null = null,
  risingSources: number | null = null,
): HTMLElement {
  TestBed.configureTestingModule({
    imports: [StorySourceCountComponent, provideTranslocoTesting()],
  });
  const fixture = TestBed.createComponent(StorySourceCountComponent);
  fixture.componentRef.setInput('story', story);
  fixture.componentRef.setInput('window', window);
  fixture.componentRef.setInput('risingSources', risingSources);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

const storyWith = (shareCount: number): TrendingStoryDto =>
  aStory({ outletCount: 7, viewed: false, shareCount });

const wordsOf = (element: HTMLElement): string[] =>
  [...element.querySelectorAll('.words')].map((count) => count.textContent!.trim());

it('names how many feeds covered the story and how often it was shared', () => {
  const element = mount(storyWith(2));

  expect(wordsOf(element)).toEqual(['7 sources', '2 shares']);
  expect(element.querySelectorAll('.separator').length).toBe(1);
});

it('names a single share in the singular', () => {
  expect(wordsOf(mount(storyWith(1)))).toEqual(['7 sources', '1 share']);
});

it('names no shares, and no separator, on a story no post shares', () => {
  const element = mount(storyWith(0));

  expect(wordsOf(element)).toEqual(['7 sources']);
  expect(element.querySelector('.separator')).toBeNull();
});

it('shows one icon per count, ahead of its words', () => {
  const icons = [...mount(storyWith(2)).querySelectorAll('app-icon')].map((icon) => ({
    icon: icon.textContent!.trim(),
    hidden: icon.getAttribute('aria-hidden'),
    before: icon.nextElementSibling!.classList.contains('words'),
  }));

  expect(icons).toEqual([
    { icon: 'trending_up', hidden: 'true', before: true },
    { icon: 'share', hidden: 'true', before: true },
  ]);
});

it('carries each count as a number hidden from assistive tech, its words as the tooltip', () => {
  const numbers = [...mount(storyWith(2)).querySelectorAll('.number')].map((number) => ({
    count: number.textContent!.trim(),
    title: number.getAttribute('title'),
    hidden: number.getAttribute('aria-hidden'),
  }));

  expect(numbers).toEqual([
    { count: '7', title: '7 sources', hidden: 'true' },
    { count: '2', title: '2 shares', hidden: 'true' },
  ]);
});

describe('the new sources of a rising story (#3287)', () => {
  const partsOf = (element: HTMLElement): string[] =>
    [...element.querySelectorAll('.count')].map((count) =>
      count.querySelector('.words, .new-sources')!.textContent!.trim(),
    );

  it('stand right after the sources, ahead of the shares', () => {
    const element = mount(storyWith(2), 'day', 4);

    expect(partsOf(element)).toEqual(['7 sources', '+4 in 2 h', '2 shares']);
    expect(element.querySelectorAll('.separator')).toHaveLength(2);
  });

  it('close the line of a story no post shares', () => {
    const element = mount(storyWith(0), 'day', 4);

    expect(partsOf(element)).toEqual(['7 sources', '+4 in 2 h']);
    expect(element.querySelectorAll('.separator')).toHaveLength(1);
  });

  it('are named in full by the tooltip and for assistive tech', () => {
    const rising = mount(storyWith(2), 'day', 4).querySelector('.count.rising')!;
    const shortText = rising.querySelector('.new-sources')!;

    expect(shortText.getAttribute('aria-hidden')).toBe('true');
    expect(shortText.getAttribute('title')).toBe('4 new sources in the last 2 hours');
    expect(rising.querySelector('.sr-only')!.textContent!.trim()).toBe(
      '4 new sources in the last 2 hours',
    );
  });

  it('are left out on a story that is not rising', () => {
    const element = mount(storyWith(2), 'day');

    expect(element.querySelector('.rising')).toBeNull();
    expect(partsOf(element)).toEqual(['7 sources', '2 shares']);
  });
});

describe('the window the counts cover (#3104)', () => {
  const windowLabel = (element: HTMLElement) =>
    element.querySelector('.window')?.textContent?.trim() ?? null;

  it('leads with the last 24 hours on the day tab', () => {
    expect(windowLabel(mount(storyWith(2), 'day'))).toBe('Last 24 h:');
  });

  it('leads with the last 7 days on the week tab', () => {
    expect(windowLabel(mount(storyWith(2), 'week'))).toBe('Last 7 days:');
  });

  it.each([
    ['day', '24h'],
    ['week', '7 days'],
  ] as const)(
    'carries a short label for the %s, hidden from assistive tech (#3279)',
    (window, text) => {
      const shortLabel = mount(storyWith(2), window).querySelector('.window-short')!;

      expect(shortLabel.textContent!.trim()).toBe(text);
      expect(shortLabel.getAttribute('aria-hidden')).toBe('true');
    },
  );

  it('names no window for counts over the whole story', () => {
    expect(windowLabel(mount(storyWith(2)))).toBeNull();
  });
});
