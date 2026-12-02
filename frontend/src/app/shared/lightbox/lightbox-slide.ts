/** Text, or the article's own caption nodes, which the lightbox clones and never moves. */
export type LightboxCaption = string | readonly Node[];

/** Bytes fetched when the lightbox opens; null drops the slide. */
export type LightboxBytes = () => Promise<Blob | null>;

export interface LightboxSlide {
  /** An http(s) URL, or the image proxy's bytes; the lightbox owns the object URL it makes of them. */
  readonly src: string | LightboxBytes;
  /** Precondition: every candidate URL is http(s) — the builder vets `data-srcset`, nothing here does. */
  readonly srcset: string | null;
  readonly width: number;
  readonly height: number;
  /** False for a placeholder size, corrected once PhotoSwipe has loaded the picture. */
  readonly sizeKnown: boolean;
  readonly alt: string;
  readonly caption: LightboxCaption | null;
  readonly origin: HTMLElement | null;
}

export interface LightboxGallery {
  readonly slides: readonly LightboxSlide[];
  readonly index: number;
}

export interface LightboxSession {
  close(): void;
  /** Settles once PhotoSwipe is destroyed, however it closed. */
  readonly closed: Promise<void>;
}
