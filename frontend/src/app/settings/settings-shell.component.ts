import { ChangeDetectionStrategy, Component, computed, inject } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { NavigationEnd, Router, RouterLink, RouterOutlet } from '@angular/router';
import { TranslocoPipe } from '@jsverse/transloco';
import { filter, map } from 'rxjs';
import { ReaderLocationService } from '../core/auth/reader-location.service';
import { injectOffline } from '../offline/connectivity.service';
import { LayoutService } from '../reader/layout.service';
import { selectionFromParams } from '../reader/query/selection-params';
import { DEFAULT_TRENDING_WINDOW } from '../reader/trending/trending-window';
import { IconComponent } from '../shared/icon/icon.component';
import { SettingsNavComponent } from './settings-nav.component';
import { SETTINGS_SECTIONS, SettingsSection } from './settings-sections';

const OFFLINE_READER_URL = '/?view=kept';

/** The frame around every settings section: top bar, the desktop nav rail and
 *  the routed content column. Owns the two pieces of cross-section logic —
 *  where "back" leads, and which sections escape the default column width. */
@Component({
  selector: 'app-settings-shell',
  imports: [RouterLink, RouterOutlet, TranslocoPipe, IconComponent, SettingsNavComponent],
  templateUrl: './settings-shell.component.html',
  styleUrl: './settings-shell.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SettingsShellComponent {
  private readonly layout = inject(LayoutService);
  private readonly readerLocation = inject(ReaderLocationService);
  private readonly router = inject(Router);
  private readonly offline = injectOffline();

  private readonly url = toSignal(
    this.router.events.pipe(
      filter((event): event is NavigationEnd => event instanceof NavigationEnd),
      map((event) => event.urlAfterRedirects),
    ),
    { initialValue: this.router.url },
  );

  private readonly section = computed<SettingsSection | null>(
    () =>
      SETTINGS_SECTIONS.find((section) => this.url().startsWith(`/settings/${section.path}`)) ??
      null,
  );

  readonly wideSection = computed(() => this.section()?.wide === true);

  /** On a phone a section page steps back to the hub; everywhere else the bar
   *  leads back to the reader location that opened settings. */
  private readonly stepsBackToHub = computed(
    () => !this.layout.isWide() && this.section() !== null,
  );

  readonly backTarget = computed(() => (this.stepsBackToHub() ? '/settings' : this.readerTarget()));

  /** Offline, only Kept is stored on the device (#2830). */
  private readonly readerTarget = computed(() => {
    const saved = this.readerLocation.savedReaderUrl();
    return this.offline() && !this.isKeptUrl(saved) ? OFFLINE_READER_URL : saved;
  });

  readonly backRouterLink = computed(() => this.router.parseUrl(this.backTarget()));

  private isKeptUrl(url: string): boolean {
    const params = this.router.parseUrl(url).queryParamMap;
    const context = { trending: false, trendingWindow: DEFAULT_TRENDING_WINDOW };
    return selectionFromParams(params, context).selection.kind === 'kept';
  }

  readonly backLabelKey = computed(() =>
    this.stepsBackToHub() ? 'settings.title' : 'settings.backReader',
  );
}
