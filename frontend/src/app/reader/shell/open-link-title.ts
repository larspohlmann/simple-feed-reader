import { Injectable, computed, signal } from '@angular/core';

interface ShownTitle {
  readonly title: string;
  readonly reader: object;
}

/** The title of the link page on top. Only the link reader that wrote it last can clear it. */
@Injectable()
export class OpenLinkTitle {
  private readonly shown = signal<ShownTitle | null>(null);
  readonly title = computed(() => this.shown()?.title ?? '');

  show(title: string, reader: object): void {
    this.shown.set({ title, reader });
  }

  clear(reader: object): void {
    this.shown.update((shown) => (shown?.reader === reader ? null : shown));
  }
}
