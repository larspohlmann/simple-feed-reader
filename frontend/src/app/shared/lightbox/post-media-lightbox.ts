/** What a post medium tells its slide; `EntryMediumDto` lives in the reader, above this layer. */
export interface LightboxMedium {
  readonly url: string;
  readonly width?: number;
  readonly height?: number;
  readonly alt?: string;
}

/** Provided by the article view only, so a post outside an article opens nothing. */
export abstract class PostMediaLightbox {
  abstract openPostMedia(
    images: readonly HTMLImageElement[],
    media: readonly LightboxMedium[],
    index: number,
  ): Promise<void>;
}
