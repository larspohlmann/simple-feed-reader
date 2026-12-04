import { Injectable, Signal, computed, inject } from '@angular/core';
import { ReadingFocusService } from '../../../core/preferences/reading-focus.service';
import { prefersReducedMotion } from '../../../core/reduced-motion';
import { LayoutService } from '../../layout.service';

@Injectable({ providedIn: 'root' })
export class ReadingFocusGate {
  private readonly readingFocus = inject(ReadingFocusService);
  private readonly layout = inject(LayoutService);
  private readonly reduceMotion = prefersReducedMotion();

  readonly active: Signal<boolean> = computed(
    () => this.readingFocus.enabled() && !this.layout.isWide() && !this.reduceMotion,
  );
}
