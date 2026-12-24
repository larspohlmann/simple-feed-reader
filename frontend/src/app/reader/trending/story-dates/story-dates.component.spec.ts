import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { formatLongDateTime } from '../../format';
import { StoryDatesComponent } from './story-dates.component';

const now = new Date('2026-11-21T12:00:00Z');
const twoDaysAgo = '2026-11-19T12:00:00+00:00';
const threeHoursAgo = '2026-11-21T09:00:00+00:00';

function mount(createdAt: string, lastAddedAt: string, postCount?: number): HTMLElement {
  TestBed.configureTestingModule({
    imports: [StoryDatesComponent, provideTranslocoTesting()],
  });
  const fixture = TestBed.createComponent(StoryDatesComponent);
  fixture.componentRef.setInput('story', { createdAt, lastAddedAt });
  fixture.componentRef.setInput('postCount', postCount);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

const textOf = (element: HTMLElement) => element.textContent!.replace(/\s+/g, ' ').trim();

beforeEach(() => {
  jest.useFakeTimers();
  jest.setSystemTime(now);
});

afterEach(() => jest.useRealTimers());

it('shows created and last article', () => {
  const element = mount(twoDaysAgo, threeHoursAgo);

  expect(element.textContent!.replace(/\s+/g, ' ')).toMatch(/created .+ ago · last article .+ ago/);
  expect(element.querySelector('.created')!.getAttribute('title')).toBe(
    formatLongDateTime(twoDaysAgo),
  );
  expect(element.querySelector('.last-added')!.getAttribute('title')).toBe(
    formatLongDateTime(threeHoursAgo),
  );
});

it('shows only created when the story never grew', () => {
  const element = mount(twoDaysAgo, twoDaysAgo);

  expect(element.textContent).toContain('created');
  expect(element.textContent).not.toContain('last article');
  expect(element.querySelector('.separator')).toBeNull();
});

it('starts with the number of posts in the story', () => {
  expect(textOf(mount(twoDaysAgo, threeHoursAgo, 24))).toMatch(
    /^24 posts · created .+ ago · last article .+ ago$/,
  );
});

it('counts a single post in the singular', () => {
  expect(textOf(mount(twoDaysAgo, twoDaysAgo, 1))).toMatch(/^1 post · created .+ ago$/);
});

it.each([undefined, 0])('names no total for %s', (postCount) => {
  const element = mount(twoDaysAgo, twoDaysAgo, postCount);

  expect(element.querySelector('.total')).toBeNull();
  expect(element.querySelector('.separator')).toBeNull();
});
