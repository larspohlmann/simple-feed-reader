import { LightboxCaption, LightboxSlide } from '../../../shared/lightbox/lightbox-slide';
import { EntryMediumDto } from '../../entry-medium';
import { renditionSrcset } from '../../list/preview-image';
import { ImageRenditionDto } from '../../models';
import { isImageFileLink } from './article-pictures';
import { srcsetCandidates, vetSrcset } from './vetted-srcset';

export interface SlideContext {
  readonly columnWidth: number;
  readonly proxiedBytes: Blob | null;
}

interface Shape {
  readonly width: number;
  readonly aspect: number;
  readonly measured: boolean;
}

interface SlideSize {
  readonly width: number;
  readonly height: number;
  readonly measured: boolean;
}

const PLACEHOLDER_ASPECT = 4 / 3;
const WHOLE_PIXELS = /^\s*\d+\s*$/;
const WIDTH_DESCRIPTOR = /^(\d+)w$/;
const SLIDESHOW = '.reader-slideshow';

export function bodyPictureSlide(image: HTMLImageElement, context: SlideContext): LightboxSlide {
  const { columnWidth, proxiedBytes } = context;
  const srcset = proxiedBytes ? null : vetSrcset(image.getAttribute('data-srcset'));
  const linkedFile = proxiedBytes || srcset ? null : findLinkedImageFile(image);
  const size = buildSize(pictureShape(image, columnWidth), widestCandidateWidth(srcset));
  return {
    src: proxiedBytes ?? linkedFile ?? image.src,
    srcset,
    width: size.width,
    height: size.height,
    sizeKnown: size.measured && linkedFile === null,
    alt: image.alt,
    caption: pictureCaption(image),
    origin: image,
  };
}

export function leadSlide(
  image: HTMLImageElement,
  versions: readonly ImageRenditionDto[],
  proxiedBytes: Blob | null,
): LightboxSlide {
  const srcset = proxiedBytes ? null : vetSrcset(renditionSrcset(versions));
  const size = buildSize(pictureShape(image, renderedWidth(image)), widestCandidateWidth(srcset));
  return {
    src: proxiedBytes ?? image.src,
    srcset,
    width: size.width,
    height: size.height,
    sizeKnown: size.measured,
    alt: image.alt,
    caption: null,
    origin: image,
  };
}

/** A post medium's own `alt` is the author's description of it, so it doubles as the caption. */
export function postMediumSlide(
  image: HTMLImageElement,
  medium: EntryMediumDto,
  proxiedBytes: Blob | null,
): LightboxSlide {
  const size = declaredMediumSize(medium) ?? buildSize(mediumShape(image), null);
  const description = medium.alt?.trim() ?? '';
  return {
    src: proxiedBytes ?? medium.url,
    srcset: null,
    width: size.width,
    height: size.height,
    sizeKnown: size.measured,
    alt: medium.alt ?? '',
    caption: description === '' ? null : description,
    origin: image,
  };
}

export function widestCandidateWidth(srcset: string | null): number | null {
  const widths = srcsetCandidates(srcset)
    .map(({ descriptor }) => WIDTH_DESCRIPTOR.exec(descriptor)?.[1])
    .filter((width) => width !== undefined)
    .map(Number);
  return widths.length > 0 ? Math.max(...widths) : null;
}

/** The caption a picture's article gives it; `alt` describes the image and is never one. */
export function pictureCaption(image: HTMLImageElement): LightboxCaption | null {
  return findSlideshowCaption(image) ?? findFigureCaption(image) ?? findTitle(image);
}

function declaredMediumSize({ width, height }: EntryMediumDto): SlideSize | null {
  return width && height ? { width, height, measured: true } : null;
}

/** Measured or not, the post image may show a preview file, so the opened medium corrects it. */
function mediumShape(image: HTMLImageElement): Shape {
  const shape = loadedShape(image) ?? placeholderShape(renderedWidth(image));
  return { ...shape, measured: false };
}

function findLinkedImageFile(image: HTMLImageElement): string | null {
  const link = image.closest<HTMLAnchorElement>('a[href]');
  return link && isImageFileLink(link) ? link.href : null;
}

function pictureShape(image: HTMLImageElement, placeholderWidth: number): Shape {
  return declaredShape(image) ?? loadedShape(image) ?? placeholderShape(placeholderWidth);
}

function buildSize(shape: Shape, widest: number | null): SlideSize {
  const width = widest ?? shape.width;
  return { width, height: Math.round(width / shape.aspect), measured: shape.measured };
}

function declaredShape(image: HTMLImageElement): Shape | null {
  const width = parseWholePixels(image.getAttribute('width'));
  const height = parseWholePixels(image.getAttribute('height'));
  return width && height ? { width, aspect: width / height, measured: false } : null;
}

function loadedShape(image: HTMLImageElement): Shape | null {
  const { naturalWidth, naturalHeight } = image;
  if (!image.complete || naturalWidth === 0 || naturalHeight === 0) return null;
  return { width: naturalWidth, aspect: naturalWidth / naturalHeight, measured: true };
}

function placeholderShape(width: number): Shape {
  return { width, aspect: PLACEHOLDER_ASPECT, measured: false };
}

function parseWholePixels(value: string | null): number | null {
  if (value === null || !WHOLE_PIXELS.test(value)) return null;
  const pixels = Number(value);
  return pixels > 0 ? pixels : null;
}

function renderedWidth(image: HTMLImageElement): number {
  return image.clientWidth || window.innerWidth;
}

function findSlideshowCaption(image: HTMLImageElement): LightboxCaption | null {
  const slide = image.closest(`${SLIDESHOW} li`);
  if (slide === null) return null;
  const own = findChild(slide, 'p, a');
  if (own) return buildFragment([own]);
  const title = findChild(slide.closest(SLIDESHOW), 'figcaption')?.textContent?.trim();
  return title || null;
}

function findFigureCaption(image: HTMLImageElement): LightboxCaption | null {
  const figcaption = findChild(image.closest('figure'), 'figcaption');
  return figcaption ? buildFragment(Array.from(figcaption.childNodes)) : null;
}

function findTitle(image: HTMLImageElement): string | null {
  return image.title.trim() || null;
}

/** A direct child with text; a nested slideshow's or figure's caption belongs to that one. */
function findChild(parent: Element | null, selector: string): Element | null {
  const children = Array.from(parent?.children ?? []);
  return children.find((child) => child.matches(selector) && child.textContent?.trim()) ?? null;
}

function buildFragment(nodes: readonly Node[]): DocumentFragment {
  const fragment = document.createDocumentFragment();
  fragment.append(...nodes.map((node) => node.cloneNode(true)));
  return fragment;
}
