import { ComponentFixture, TestBed } from '@angular/core/testing';
import {
  installMockResizeObserver,
  MockResizeObserver,
} from '../../../../testing/resize-observer-testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { StoryHeadlineComponent } from './story-headline.component';

const LINE_HEIGHT = 30;

/** The lines the title would take at each step. */
let linesAtStep: readonly [number, number, number];
let columnWidth: number;
let lineHeight: string;
let fixture: ComponentFixture<StoryHeadlineComponent>;
let frames: FrameRequestCallback[];

const heading = () => (fixture.nativeElement as HTMLElement).querySelector('h3.title')!;
const stepClasses = () => [...heading().classList].filter((name) => name.startsWith('step-'));

function stepWornBy(element: Element): number {
  if (element.classList.contains('step-1')) return 1;
  return element.classList.contains('step-2') ? 2 : 0;
}

function mount(lines: readonly [number, number, number]): void {
  linesAtStep = lines;
  fixture = TestBed.createComponent(StoryHeadlineComponent);
  fixture.componentRef.setInput('storyId', 12);
  fixture.componentRef.setInput('title', 'A long event headline');
  fixture.detectChanges();
  TestBed.tick();
}

function retitle(title: string, lines: readonly [number, number, number]): void {
  linesAtStep = lines;
  fixture.componentRef.setInput('title', title);
  TestBed.tick();
}

function resize(): void {
  for (const observer of MockResizeObserver.instances) observer.fire();
  for (const frame of frames.splice(0)) frame(0);
}

beforeEach(() => {
  columnWidth = 345;
  lineHeight = `${LINE_HEIGHT}px`;
  installMockResizeObserver();
  frames = [];
  jest.spyOn(window, 'requestAnimationFrame').mockImplementation((frame) => frames.push(frame));
  TestBed.configureTestingModule({
    imports: [StoryHeadlineComponent, provideTranslocoTesting()],
  });
  jest
    .spyOn(window, 'getComputedStyle')
    .mockImplementation(() => ({ lineHeight }) as CSSStyleDeclaration);
  jest.spyOn(Element.prototype, 'clientWidth', 'get').mockImplementation(() => columnWidth);
  jest.spyOn(Element.prototype, 'clientHeight', 'get').mockImplementation(function (this: Element) {
    return linesAtStep[stepWornBy(this)] * LINE_HEIGHT;
  });
});

afterEach(() => jest.restoreAllMocks());

describe("the headline's step down to three lines (#3287)", () => {
  it('leaves a title of three lines as it is', () => {
    mount([3, 3, 3]);

    expect(stepClasses()).toEqual([]);
  });

  it('takes a title of four lines down to the step it fits', () => {
    mount([4, 3, 3]);

    expect(stepClasses()).toEqual(['step-1']);
  });

  it('keeps the smallest step for a title that never fits', () => {
    mount([6, 5, 4]);

    expect(stepClasses()).toEqual(['step-2']);
  });

  it('goes back to no step for a new short title', () => {
    mount([4, 3, 3]);

    retitle('Fire in Brazil', [1, 1, 1]);

    expect(stepClasses()).toEqual([]);
  });

  it('is judged again when the title is resized', () => {
    mount([3, 3, 3]);
    linesAtStep = [5, 4, 3];

    resize();

    expect(stepClasses()).toEqual(['step-2']);
  });

  it('watches its column too, which can widen while the title stays at its max-width', () => {
    mount([3, 3, 3]);
    const watched = MockResizeObserver.instances.flatMap((observer) => [...observer.targets]);

    expect(watched).toEqual([heading(), heading().parentElement]);
  });

  it('settles: the same size picks the same step again', () => {
    mount([5, 4, 3]);

    resize();
    resize();

    expect(stepClasses()).toEqual(['step-2']);
  });

  it('keeps its step while hidden and without a width', () => {
    mount([4, 3, 3]);
    columnWidth = 0;
    linesAtStep = [0, 0, 0];

    resize();

    expect(stepClasses()).toEqual(['step-1']);
  });

  it('keeps its step where the line height is no length', () => {
    mount([4, 3, 3]);
    lineHeight = 'normal';
    linesAtStep = [2, 2, 2];

    resize();

    expect(stepClasses()).toEqual(['step-1']);
  });
});
