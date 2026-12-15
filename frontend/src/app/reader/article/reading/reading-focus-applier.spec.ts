import type { ScrollHost } from '../../../shared/scroll-host/scroll-host';
import { elementScrollHost } from '../../../../testing/scroll-testing';
import { ReadingFocusApplier } from './reading-focus-applier';
import { LIST_FOCUS_CURVE } from './reading-focus';
import { SENTENCE_CLASS, sectionedUnits } from './reading-sections';
import {
  MockResizeObserver,
  installMockResizeObserver,
} from '../../../../testing/resize-observer-testing';

const frames = (): Promise<void> =>
  new Promise((resolve) => requestAnimationFrame(() => requestAnimationFrame(() => resolve())));

function placeAt(element: HTMLElement, top: number, height: number): void {
  element.getBoundingClientRect = () =>
    ({ top, bottom: top + height, width: 300, height }) as DOMRect;
}

function hide(element: HTMLElement): void {
  element.getBoundingClientRect = () => ({ top: 0, bottom: 0, width: 0, height: 0 }) as DOMRect;
}

function scrollerWith(count: number): {
  element: HTMLElement;
  scroller: ScrollHost;
  blocks: () => HTMLElement[];
} {
  const element = document.createElement('div');
  placeAt(element, 0, 600);
  for (let index = 0; index < count; index++)
    element.appendChild(document.createElement('article'));
  const blocks = (): HTMLElement[] => Array.from(element.children) as HTMLElement[];
  return { element, scroller: elementScrollHost(element), blocks };
}

const opacities = (blocks: () => HTMLElement[]): string[] =>
  blocks().map((block) => block.style.opacity);
const resetOpacities = (blocks: () => HTMLElement[]): void =>
  blocks().forEach((block) => (block.style.opacity = ''));

let observer: () => MockResizeObserver;

beforeEach(() => {
  installMockResizeObserver();
  observer = () => MockResizeObserver.instances[MockResizeObserver.instances.length - 1];
});

it('runs an initial pass on construction', async () => {
  const { scroller, blocks } = scrollerWith(3);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  await frames();
  expect(opacities(blocks)).not.toContain('');
  applier.destroy();
});

it('blank() blanks synchronously', () => {
  const { scroller, blocks } = scrollerWith(2);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  blocks().forEach((block) => (block.style.opacity = '1'));
  applier.blank();
  expect(opacities(blocks)).toEqual(['', '']);
  applier.destroy();
});

it('blank() drops a pending pass', async () => {
  const { scroller, blocks } = scrollerWith(2);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  applier.blank();
  await frames();
  expect(opacities(blocks)).toEqual(['', '']);
  applier.destroy();
});

it('destroy() leaves the opacities as they are', async () => {
  const { scroller, blocks } = scrollerWith(2);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  await frames();
  const dimmed = opacities(blocks);
  applier.destroy();
  expect(dimmed).not.toContain('');
  expect(opacities(blocks)).toEqual(dimmed);
});

it('destroy() drops a pending pass', async () => {
  const { scroller, blocks } = scrollerWith(2);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  applier.destroy();
  await frames();
  expect(opacities(blocks)).toEqual(['', '']);
});

it('recomputes on a scroll event', async () => {
  const { element, scroller, blocks } = scrollerWith(3);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  await frames();
  resetOpacities(blocks);
  element.dispatchEvent(new Event('scroll'));
  await frames();
  expect(opacities(blocks)).not.toContain('');
  applier.destroy();
});

it('recomputes when the ResizeObserver fires (orientation/reflow)', async () => {
  const { scroller, blocks } = scrollerWith(3);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  await frames();
  resetOpacities(blocks);
  observer().fire();
  await frames();
  expect(opacities(blocks)).not.toContain('');
  applier.destroy();
});

it('watches the scroller and observes the content and every block (#2066)', () => {
  const { element, scroller, blocks } = scrollerWith(3);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  expect(MockResizeObserver.instances[0].targets.has(element)).toBe(true);
  expect(observer().targets.has(scroller.content)).toBe(true);
  for (const block of blocks()) expect(observer().targets.has(block)).toBe(true);
  applier.destroy();
});

it('refresh() re-observes newly added blocks', async () => {
  const { element, scroller, blocks } = scrollerWith(2);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  const added = document.createElement('article');
  element.appendChild(added);
  applier.refresh();
  await frames();
  expect(observer().targets.has(added)).toBe(true);
  expect(added.style.opacity).not.toBe('');
  applier.destroy();
});

describe('while the content is not displayed (#2969)', () => {
  it('keeps the opacities it last measured, and measures again once it shows', async () => {
    const { element, scroller, blocks } = scrollerWith(1);
    Object.defineProperty(element, 'clientHeight', { value: 600, configurable: true });
    const [block] = blocks();
    placeAt(block, 300, 20);
    const applier = new ReadingFocusApplier({ scroller, blocks, curve: LIST_FOCUS_CURVE });
    await frames();
    expect(block.style.opacity).toBe('1');

    hide(element);
    hide(block);
    observer().fire();
    await frames();
    expect(block.style.opacity).toBe('1');

    placeAt(element, 0, 600);
    placeAt(block, 580, 20);
    observer().fire();
    await frames();
    expect(Number(block.style.opacity)).toBeLessThan(1);
    applier.destroy();
  });
});

it('picks up a row revealed between two refreshes on the next scroll', async () => {
  const { element, scroller, blocks } = scrollerWith(2);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  await frames();
  const revealed = document.createElement('article');
  element.appendChild(revealed);
  element.dispatchEvent(new Event('scroll'));
  await frames();
  expect(revealed.style.opacity).not.toBe('');
  applier.destroy();
});

it('stops recomputing after destroy()', async () => {
  const { element, scroller, blocks } = scrollerWith(3);
  const applier = new ReadingFocusApplier({
    scroller,
    blocks,
    curve: LIST_FOCUS_CURVE,
  });
  await frames();
  applier.destroy();
  resetOpacities(blocks);
  element.dispatchEvent(new Event('scroll'));
  observer().fire();
  await frames();
  expect(opacities(blocks)).toEqual(['', '', '']);
});

describe('splitting a tall block into sections', () => {
  const FOUR_SENTENCES =
    'Sentence one is long enough here. Sentence two is long enough here. ' +
    'Sentence three is long enough here. Sentence four is long enough here.';

  function stubRect(element: HTMLElement, top: number, height: number): void {
    element.getBoundingClientRect = () =>
      ({ top, height, bottom: top + height, left: 0, right: 0, width: 0, x: 0, y: 0 }) as DOMRect;
  }

  function tallArticle(): {
    scroller: ScrollHost;
    block: HTMLElement;
    blocks: () => HTMLElement[];
  } {
    const element = document.createElement('div');
    Object.defineProperty(element, 'clientHeight', { value: 600, configurable: true });
    element.getBoundingClientRect = () => ({ top: 0 }) as DOMRect;
    const block = document.createElement('p');
    block.textContent = FOUR_SENTENCES;
    stubRect(block, 0, 400); // taller than half the 600px scroller
    element.appendChild(block);
    return {
      scroller: elementScrollHost(element),
      block,
      blocks: () => Array.from(element.children) as HTMLElement[],
    };
  }

  function articleApplier(scroller: ScrollHost, blocks: () => HTMLElement[]): ReadingFocusApplier {
    return new ReadingFocusApplier({
      scroller,
      blocks,
      curve: LIST_FOCUS_CURVE,
      units: sectionedUnits(() => 'en'),
    });
  }

  it('fades the sentence spans, not the tall paragraph itself', async () => {
    const { scroller, block, blocks } = tallArticle();
    const applier = articleApplier(scroller, blocks);
    await frames();

    const spans = Array.from(block.querySelectorAll<HTMLElement>(`span.${SENTENCE_CLASS}`));
    expect(spans).toHaveLength(4);
    spans.forEach((span, index) => stubRect(span, 200 + index * 100, 100)); // stacked down the scroller
    observer().fire();
    await frames();

    expect(block.style.opacity).toBe(''); // the block is not a focus target any more
    expect(spans.map((span) => span.style.opacity).every((opacity) => opacity !== '')).toBe(true);
    expect(new Set(spans.map((span) => span.style.opacity)).size).toBeGreaterThan(1);
    applier.destroy();
  });

  it('reverts to one unit and clears the spans when the block is no longer tall', async () => {
    const { scroller, block, blocks } = tallArticle();
    const applier = articleApplier(scroller, blocks);
    await frames();
    const spans = Array.from(block.querySelectorAll<HTMLElement>(`span.${SENTENCE_CLASS}`));
    spans.forEach((span, index) => stubRect(span, index * 100, 100));
    observer().fire();
    await frames();

    stubRect(block, 0, 100); // shorter than half the scroller now
    observer().fire();
    await frames();

    expect(block.style.opacity).not.toBe(''); // the block carries the opacity again
    expect(spans.map((span) => span.style.opacity)).toEqual(['', '', '', '']); // spans cleared
    applier.destroy();
  });

  it('blank() blanks the sentence spans too', async () => {
    const { scroller, block, blocks } = tallArticle();
    const applier = articleApplier(scroller, blocks);
    await frames();
    const spans = Array.from(block.querySelectorAll<HTMLElement>(`span.${SENTENCE_CLASS}`));
    spans.forEach((span, index) => stubRect(span, index * 100, 100));
    observer().fire();
    await frames();

    applier.blank();
    expect(spans.map((span) => span.style.opacity)).toEqual(['', '', '', '']);
    expect(block.style.opacity).toBe('');
    applier.destroy();
  });
});

// #501: a pass that reads one block's rect, writes its opacity, then reads the
// next forces a style recalc per block. Reads must all land before any write.
describe('geometry reads and style writes', () => {
  function spyOnOpacityWrites(block: HTMLElement, log: string[]): void {
    let value = '';
    Object.defineProperty(block.style, 'opacity', {
      configurable: true,
      get: () => value,
      set: (next: string) => {
        log.push('write');
        value = next;
      },
    });
  }

  function traced(count: number): {
    element: HTMLElement;
    scroller: ScrollHost;
    blocks: () => HTMLElement[];
    log: string[];
  } {
    const { element, scroller, blocks } = scrollerWith(count);
    const log: string[] = [];
    for (const block of blocks()) {
      spyOnOpacityWrites(block, log);
      block.getBoundingClientRect = () => {
        log.push('read');
        return { top: 0, height: 10 } as DOMRect;
      };
    }
    return { element, scroller, blocks, log };
  }

  it('reads every block before it writes any', async () => {
    const { scroller, blocks, log } = traced(3);
    const applier = new ReadingFocusApplier({
      scroller,
      blocks,
      curve: LIST_FOCUS_CURVE,
    });
    await frames();
    expect(log).toEqual(['read', 'read', 'read', 'write', 'write', 'write']);
    applier.destroy();
  });

  it('leaves a block untouched when its opacity has not changed', async () => {
    const { element, scroller, blocks, log } = traced(2);
    const applier = new ReadingFocusApplier({
      scroller,
      blocks,
      curve: LIST_FOCUS_CURVE,
    });
    await frames();
    log.length = 0;
    element.dispatchEvent(new Event('scroll'));
    await frames();
    expect(log.filter((entry) => entry === 'write')).toEqual([]);
    applier.destroy();
  });
});
