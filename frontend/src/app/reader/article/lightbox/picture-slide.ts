import {
  LightboxBytes,
  LightboxCaption,
  LightboxSlide,
} from '../../../shared/lightbox/lightbox-slide';
import { LightboxMedium } from '../../../shared/lightbox/post-media-lightbox';
import { ImageRenditionDto } from '../../models';
import { isHttpUrl } from '../../../shared/url-host';
import { isImageFileLink } from './article-pictures';
import {
  SrcsetCandidate,
  formatSrcset,
  renditionCandidates,
  vettedCandidates,
} from './vetted-srcset';

export interface SlideContext {
  readonly columnWidth: number;
  readonly proxiedBytes: LightboxBytes | null;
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

type SlideFace = Pick<LightboxSlide, 'src' | 'srcset' | 'alt' | 'caption'>;

const PLACEHOLDER_ASPECT = 4 / 3;
const WHOLE_PIXELS = /^\s*\d+\s*$/;
const SLIDESHOW = '.reader-slideshow';

export function bodyPictureSlide(image: HTMLImageElement, context: SlideContext): LightboxSlide {
  const { columnWidth, proxiedBytes } = context;
  const candidates = proxiedBytes
    ? []
    : withInlineFile(vettedCandidates(image.getAttribute('data-srcset')), image);
  const srcset = formatSrcset(candidates);
  const linkedFile = proxiedBytes || srcset ? null : findLinkedImageFile(image);
  const size = buildSize(pictureShape(image, columnWidth), widestCandidateWidth(candidates));
  return buildSlide(
    image,
    { ...size, measured: size.measured && linkedFile === null },
    {
      src: proxiedBytes ?? linkedFile ?? image.src,
      srcset,
      alt: image.alt,
      caption: pictureCaption(image),
    },
  );
}

export function leadSlide(
  image: HTMLImageElement,
  versions: readonly ImageRenditionDto[],
  proxiedBytes: LightboxBytes | null,
): LightboxSlide {
  const candidates = proxiedBytes ? [] : renditionCandidates(versions);
  const size = buildSize(
    pictureShape(image, renderedWidth(image)),
    widestCandidateWidth(candidates),
  );
  return buildSlide(image, size, {
    src: proxiedBytes ?? image.src,
    srcset: formatSrcset(candidates),
    alt: image.alt,
    caption: null,
  });
}

/** A post medium's own `alt` is the author's description of it, so it doubles as the caption. */
export function postMediumSlide(
  image: HTMLImageElement,
  medium: LightboxMedium,
  proxiedBytes: LightboxBytes | null,
): LightboxSlide {
  const size = declaredMediumSize(medium) ?? buildSize(mediumShape(image), null);
  const description = medium.alt?.trim() ?? '';
  return buildSlide(image, size, {
    src: proxiedBytes ?? medium.url,
    srcset: null,
    alt: medium.alt ?? '',
    caption: description === '' ? null : description,
  });
}

function buildSlide(origin: HTMLImageElement, size: SlideSize, face: SlideFace): LightboxSlide {
  return {
    ...face,
    width: size.width,
    height: size.height,
    sizeKnown: size.measured,
    origin,
  };
}

/** The lightbox is never blurrier than the article: an inline file wider than every version joins them. */
function withInlineFile(
  candidates: readonly SrcsetCandidate[],
  image: HTMLImageElement,
): readonly SrcsetCandidate[] {
  const widest = widestCandidateWidth(candidates);
  const inline = loadedShape(image);
  if (widest === null || inline === null || inline.width <= widest || !isHttpUrl(image.src)) {
    return candidates;
  }
  return [...candidates, { url: image.src, descriptor: `${inline.width}w`, width: inline.width }];
}

export function widestCandidateWidth(candidates: readonly SrcsetCandidate[]): number | null {
  const widths = candidates.map(({ width }) => width).filter((width) => width !== null);
  return widths.length > 0 ? Math.max(...widths) : null;
}

/** The caption a picture's article gives it; `alt` describes the image and is never one. */
export function pictureCaption(image: HTMLImageElement): LightboxCaption | null {
  return findSlideshowCaption(image) ?? findFigureCaption(image) ?? findTitle(image);
}

function declaredMediumSize({ width, height }: LightboxMedium): SlideSize | null {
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
  if (own) return [own];
  const title = findChild(slide.closest(SLIDESHOW), 'figcaption')?.textContent?.trim();
  return title || null;
}

function findFigureCaption(image: HTMLImageElement): LightboxCaption | null {
  const figcaption = findChild(image.closest('figure'), 'figcaption');
  return figcaption ? Array.from(figcaption.childNodes) : null;
}

function findTitle(image: HTMLImageElement): string | null {
  return image.title.trim() || null;
}

/** A direct child with text; a nested slideshow's or figure's caption belongs to that one. */
function findChild(parent: Element | null, selector: string): Element | null {
  const children = Array.from(parent?.children ?? []);
  return children.find((child) => child.matches(selector) && child.textContent?.trim()) ?? null;
}
