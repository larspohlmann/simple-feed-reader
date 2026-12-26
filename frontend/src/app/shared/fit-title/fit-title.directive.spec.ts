import { ChangeDetectionStrategy, Component, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import {
  fireResizeOf,
  installMockResizeObserver,
  MockResizeObserver,
} from '../../../testing/resize-observer-testing';
import { ThemeNameService } from '../../core/preferences/theme-name.service';
import { FitTitleDirective } from './fit-title.directive';

const LINE_HEIGHT = 30;

@Component({
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FitTitleDirective],
  template: `
    <div #card>
      <h3
        class="title"
        [appFitTitle]="smallerSizes()"
        [appFitTitleText]="title()"
        [appFitTitleWithin]="isNarrowerThanCard() ? card : null"
      >
        {{ title() }}
      </h3>
    </div>
  `,
})
class CardComponent {
  readonly title = signal('A long event headline');
  readonly smallerSizes = signal(3);
  readonly isNarrowerThanCard = signal(false);
}

/** The lines the title would take at each step. */
let linesAtStep: readonly number[];
let columnWidth: number;
let lineHeight: string;
let heightReads: jest.SpyInstance;
let fixture: ComponentFixture<CardComponent>;
let fonts: EventTarget;

const heading = () => (fixture.nativeElement as HTMLElement).querySelector('h3')!;
const stepClasses = () => [...heading().classList].filter((name) => name.startsWith('step-'));

function stepWornBy(element: Element): number {
  return [1, 2, 3].find((step) => element.classList.contains(`step-${step}`)) ?? 0;
}

function mount(lines: readonly number[], setUp?: (card: CardComponent) => void): void {
  linesAtStep = lines;
  fixture = TestBed.createComponent(CardComponent);
  setUp?.(fixture.componentInstance);
  TestBed.tick();
}

function retitle(title: string, lines: readonly number[]): void {
  linesAtStep = lines;
  fixture.componentInstance.title.set(title);
  TestBed.tick();
}

function resize(): void {
  fireResizeOf(heading());
  TestBed.tick();
}

function loadFont(): void {
  fonts.dispatchEvent(new Event('loadingdone'));
}

beforeEach(() => {
  columnWidth = 345;
  lineHeight = `${LINE_HEIGHT}px`;
  installMockResizeObserver();
  localStorage.clear();
  fonts = new EventTarget();
  Object.defineProperty(document, 'fonts', { configurable: true, value: fonts });
  jest
    .spyOn(window, 'getComputedStyle')
    .mockImplementation(() => ({ lineHeight }) as CSSStyleDeclaration);
  jest.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => columnWidth);
  heightReads = jest.spyOn(Element.prototype, 'clientHeight', 'get').mockImplementation(function (
    this: Element,
  ) {
    return linesAtStep[stepWornBy(this)] * LINE_HEIGHT;
  });
});

afterEach(() => {
  jest.restoreAllMocks();
  Reflect.deleteProperty(document, 'fonts');
});

describe('FitTitleDirective (#3287)', () => {
  it('leaves a title of three lines as it is, for one read and no write', () => {
    const toggle = jest.spyOn(DOMTokenList.prototype, 'toggle');
    const add = jest.spyOn(DOMTokenList.prototype, 'add');
    const remove = jest.spyOn(DOMTokenList.prototype, 'remove');

    mount([3, 3, 3, 3]);

    expect(stepClasses()).toEqual([]);
    expect(heightReads).toHaveBeenCalledTimes(1);
    expect(toggle).not.toHaveBeenCalled();
    expect(add).not.toHaveBeenCalled();
    expect(remove).not.toHaveBeenCalled();
  });

  it('takes a title of four lines down to the step it fits', () => {
    mount([4, 3, 3, 3]);

    expect(stepClasses()).toEqual(['step-1']);
  });

  it('takes the smallest step for a title that only fits there', () => {
    mount([5, 4, 4, 3]);

    expect(stepClasses()).toEqual(['step-3']);
  });

  it('keeps the smallest step for a title that never fits', () => {
    mount([6, 5, 5, 4]);

    expect(stepClasses()).toEqual(['step-3']);
  });

  it('stops at the last of its smaller sizes', () => {
    mount([6, 5, 4, 3], (card) => card.smallerSizes.set(2));

    expect(stepClasses()).toEqual(['step-2']);
  });

  it('drops its step once its title has no smaller size', () => {
    mount([4, 3, 3, 3]);

    fixture.componentInstance.smallerSizes.set(0);
    TestBed.tick();

    expect(stepClasses()).toEqual([]);
  });

  it('goes back to no step for a new short title', () => {
    mount([4, 3, 3, 3]);

    retitle('Fire in Brazil', [1, 1, 1, 1]);

    expect(stepClasses()).toEqual([]);
  });

  it('is judged again after the title is resized, not within the callback', () => {
    mount([3, 3, 3, 3]);
    linesAtStep = [5, 4, 3, 3];

    fireResizeOf(heading());
    expect(stepClasses()).toEqual([]);

    TestBed.tick();
    expect(stepClasses()).toEqual(['step-2']);
  });

  it('watches the title alone where that is as wide as its card', () => {
    mount([3, 3, 3, 3]);

    const watched = MockResizeObserver.instances.flatMap((observer) => [...observer.targets]);
    expect(watched).toEqual([heading()]);
  });

  it('watches the element the title stays narrower than, too', () => {
    mount([3, 3, 3, 3], (card) => card.isNarrowerThanCard.set(true));

    const watched = MockResizeObserver.instances.flatMap((observer) => [...observer.targets]);
    expect(watched).toEqual([heading(), heading().parentElement]);
  });

  it('is judged again once a font has loaded, though the worn step looks the same', () => {
    mount([4, 3, 3, 3]);
    linesAtStep = [3, 3, 3, 3];

    loadFont();
    TestBed.tick();

    expect(stepClasses()).toEqual([]);
  });

  it('is judged again for another theme, though the worn step looks the same', () => {
    mount([4, 3, 3, 3]);
    linesAtStep = [3, 3, 3, 3];

    TestBed.inject(ThemeNameService).set('classic');
    TestBed.tick();

    expect(stepClasses()).toEqual([]);
  });

  it('judges once for several changes before a render', () => {
    mount([3, 3, 3, 3]);
    heightReads.mockClear();

    fireResizeOf(heading());
    fireResizeOf(heading());
    loadFont();
    TestBed.tick();

    expect(heightReads).toHaveBeenCalledTimes(1);
  });

  it('is judged no more once destroyed', () => {
    mount([3, 3, 3, 3]);
    const [observer] = MockResizeObserver.instances;
    fireResizeOf(heading());
    heightReads.mockClear();

    fixture.destroy();
    loadFont();
    TestBed.tick();

    expect(observer.targets.size).toBe(0);
    expect(heightReads).not.toHaveBeenCalled();
  });

  it('settles: the same size picks the same step again', () => {
    mount([5, 4, 3, 3]);

    resize();
    resize();

    expect(stepClasses()).toEqual(['step-2']);
  });

  it('keeps its step while hidden and without a width', () => {
    mount([4, 3, 3, 3]);
    columnWidth = 0;
    linesAtStep = [0, 0, 0, 0];

    resize();

    expect(stepClasses()).toEqual(['step-1']);
  });

  it('keeps its step where the line height is no length', () => {
    mount([4, 3, 3, 3]);
    lineHeight = 'normal';
    linesAtStep = [2, 2, 2, 2];

    resize();

    expect(stepClasses()).toEqual(['step-1']);
  });
});

describe('the titles of a list (#3287)', () => {
  it('are all counted before the first one is changed', () => {
    linesAtStep = [4, 3, 3, 3];
    const cards = [1, 2].map(() => TestBed.createComponent(CardComponent));
    const headings = cards.map((card) => (card.nativeElement as HTMLElement).querySelector('h3')!);
    const countedFirst = new Set<Element>();
    heightReads.mockImplementation(function (this: Element) {
      const isUntouched = headings.every((title) => stepWornBy(title) === 0);
      if (isUntouched) countedFirst.add(this);
      return linesAtStep[stepWornBy(this)] * LINE_HEIGHT;
    });

    TestBed.tick();

    expect([...countedFirst]).toEqual(headings);
    expect(headings.map(stepWornBy)).toEqual([1, 1]);
  });

  it('share one font listener', () => {
    const listen = jest.spyOn(fonts, 'addEventListener');

    mount([3, 3, 3, 3]);
    mount([3, 3, 3, 3]);

    expect(listen).toHaveBeenCalledTimes(1);
  });
});
