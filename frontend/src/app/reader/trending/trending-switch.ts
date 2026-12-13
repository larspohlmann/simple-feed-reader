import { effect, inject, untracked } from '@angular/core';
import { PreferencesService } from '../../core/preferences/preferences.service';

/**
 * Runs `switchedOn` or `switchedOff` whenever the reader turns Trending on or off; the setting present when the
 * caller is created is not a switch. Call from an injection context.
 */
export function onTrendingSwitch(switchedOn: () => void, switchedOff: () => void): void {
  const enabled = inject(PreferencesService).trendingEnabled;
  let previous = untracked(enabled);
  effect(() => {
    const current = enabled();
    if (current === previous) return;
    previous = current;
    untracked(current ? switchedOn : switchedOff);
  });
}
