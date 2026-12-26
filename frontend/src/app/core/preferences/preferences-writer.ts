import { InjectionToken, WritableSignal } from '@angular/core';
import { Observable, of } from 'rxjs';
import { HiddenTraits } from './entry-trait';
import { Handedness } from './handedness';
import { MagazineStyle } from './magazine-style';
import { ReadingWidth } from './reading-width';
import { SidebarStyle } from './sidebar-style';
import { ThemeName } from '../../theme/themes/registry';

export interface ReadingPreferences {
  scrapeFallbackEnabled: boolean;
  magazineStyle: MagazineStyle;
  sidebarStyle: SidebarStyle;
  theme: ThemeName;
  handedness: Handedness;
  readingWidth: ReadingWidth;
  trendingEnabled: boolean;
  confirmMarkRead: boolean;
  articleLinkMenu: boolean;
  hiddenTraits: HiddenTraits;
}

/**
 * Writes reading settings to the account. Isolated behind a token for the same
 * reason `LOCALE_WRITER` is: the services are read by components that must not
 * pull in the HTTP layer, and their tests must not need an HTTP provider.
 */
export interface PreferencesWriter {
  /** Resolves `true` on success, `false` on failure. Never errors. */
  write(change: Partial<ReadingPreferences>): Observable<boolean>;
}

export const PREFERENCES_WRITER = new InjectionToken<PreferencesWriter>('PREFERENCES_WRITER', {
  providedIn: 'root',
  factory: (): PreferencesWriter => ({ write: () => of(true) }),
});

export interface WriteOutcome {
  readonly failed: Pick<WritableSignal<boolean>, 'set'>;
  readonly onSaved?: () => void;
}

export function writeTracked(
  writer: PreferencesWriter,
  change: Partial<ReadingPreferences>,
  { failed, onSaved }: WriteOutcome,
): void {
  failed.set(false);
  writer.write(change).subscribe((ok) => {
    if (ok) onSaved?.();
    else failed.set(true);
  });
}
