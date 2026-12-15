import { NgZone } from '@angular/core';
import type PhotoSwipe from 'photoswipe';
import type { PhotoSwipeOptions, SlideData, UIElementData } from 'photoswipe';

type Handler = (event: unknown) => void;

export interface FakeSlide {
  readonly index: number;
  readonly pan: { readonly x: number; readonly y: number };
  readonly height: number;
  readonly panAreaSize: { readonly x: number; readonly y: number };
  readonly currZoomLevel: number;
  readonly zoomLevels: { readonly initial: number };
  readonly content: { readonly element: HTMLElement | undefined };
}

/** Records what the lightbox hands PhotoSwipe; `init()` registers and initialises UI elements. */
export class FakePhotoSwipe {
  static readonly instances: FakePhotoSwipe[] = [];

  readonly handlers = new Map<string, Handler[]>();
  readonly registered: UIElementData[] = [];
  readonly uiElements = new Map<string, HTMLElement>();
  readonly ui = { registerElement: (data: UIElementData) => this.registered.push(data) };
  readonly angularZoneAt = new Map<string, boolean>();
  readonly init = jest.fn(() => {
    this.angularZoneAt.set('init', NgZone.isInAngularZone());
    return this.initialise();
  });
  readonly close = jest.fn(() => this.angularZoneAt.set('close', NgZone.isInAngularZone()));
  readonly refreshSlideContent = jest.fn();
  currIndex: number;
  isDestroying = false;
  element: HTMLElement | undefined = undefined;
  currSlide: FakeSlide | undefined = undefined;

  constructor(readonly options: PhotoSwipeOptions) {
    this.angularZoneAt.set('construct', NgZone.isInAngularZone());
    this.currIndex = options.index ?? 0;
    FakePhotoSwipe.instances.push(this);
  }

  static latest(): FakePhotoSwipe {
    const latest = FakePhotoSwipe.instances.at(-1);
    if (latest === undefined) {
      throw new Error('PhotoSwipe was never constructed');
    }
    return latest;
  }

  static asPhotoSwipeClass(): typeof PhotoSwipe {
    return FakePhotoSwipe as unknown as typeof PhotoSwipe;
  }

  on(name: string, handler: Handler): void {
    this.handlers.set(name, [...(this.handlers.get(name) ?? []), handler]);
  }

  dispatch(name: string, event: unknown = {}): void {
    for (const handler of this.handlers.get(name) ?? []) {
      handler(event);
    }
  }

  getNumItems(): number {
    return this.slideData().length;
  }

  slideData(): SlideData[] {
    const dataSource = this.options.dataSource;
    if (!Array.isArray(dataSource)) {
      throw new TypeError('the lightbox always hands PhotoSwipe an array');
    }
    return dataSource;
  }

  uiElement(name: string): HTMLElement {
    const element = this.uiElements.get(name);
    if (element === undefined) {
      throw new Error(`no UI element "${name}"`);
    }
    return element;
  }

  private initialise(): boolean {
    this.element = document.createElement('div');
    document.body.append(this.element);
    this.dispatch('uiRegister');
    for (const data of this.registered) {
      const element = document.createElement('div');
      element.className = data.className ?? '';
      document.body.append(element);
      data.onInit?.(element, this as unknown as PhotoSwipe);
      this.uiElements.set(data.name ?? '', element);
    }
    this.dispatch('change');
    return true;
  }
}
