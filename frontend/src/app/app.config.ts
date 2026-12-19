import {
  ApplicationConfig,
  ErrorHandler,
  inject,
  isDevMode,
  provideAppInitializer,
  provideBrowserGlobalErrorListeners,
  provideZoneChangeDetection,
} from '@angular/core';
import { TitleStrategy, provideRouter, withNavigationErrorHandler } from '@angular/router';
import { provideHttpClient, withInterceptors, withXhr } from '@angular/common/http';
import { provideServiceWorker } from '@angular/service-worker';
import { TranslocoService, provideTransloco } from '@jsverse/transloco';
import { LocationStrategy } from '@angular/common';
import { OverlayContainer } from '@angular/cdk/overlay';
import { routes } from './app.routes';
import { CollapsedBarLocationStrategy } from './core/collapsed-bar-location-strategy';
import { provideHeldPageDialogs } from './shared/page-hold/page-hold-scroll-strategy';
import { API_BASE_URL } from './core/api';
import { connectivityInterceptor } from './offline/connectivity.interceptor';
import { AppUpdates } from './offline/app-updates.service';
import { startConnectivitySettings } from './offline/connectivity-settings';
import { authInterceptor } from './core/auth/auth.interceptor';
import { readerOutputVersionInterceptor } from './core/http/reader-output-version';
import { transientGatewayRetryInterceptor } from './core/http/retry-transient-gateway-errors';
import { escapeJsonSlashesInterceptor } from './core/http/escape-json-slashes';
import { preloadInitialLanguage } from './core/i18n/boot-language';
import { ReportingErrorHandler } from './core/errors/global-error-handler';
import { NavigationFailureReporter } from './core/errors/navigation-failure';
import { startNavigationWatchdog } from './core/errors/navigation-watchdog';
import { startTruncatedTextTitles } from './core/truncated-text-titles';
import { DIGEST_WRITER } from './core/preferences/digest-writer';
import { HttpDigestWriter } from './core/preferences/http-digest-writer';
import { HttpLocaleWriter } from './core/i18n/http-locale-writer';
import { HttpSharingWriter } from './core/preferences/http-sharing-writer';
import { HttpPreferencesWriter } from './core/preferences/http-preferences-writer';
import { HttpTranslocoLoader } from './core/i18n/transloco-loader';
import { TranslatedTitleStrategy } from './core/i18n/translated-title.strategy';
import { FALLBACK_LANG, LANGS } from './core/i18n/language';
import { LanguageService } from './core/i18n/language.service';
import { LOCALE_WRITER } from './core/i18n/locale-writer';
import { SHARING_WRITER } from './core/preferences/sharing-writer';
import { PREFERENCES_WRITER } from './core/preferences/preferences-writer';
import { environment } from '../environments/environment';

export const appConfig: ApplicationConfig = {
  providers: [
    provideBrowserGlobalErrorListeners(),
    { provide: ErrorHandler, useClass: ReportingErrorHandler },
    provideZoneChangeDetection({ eventCoalescing: true }),
    // A lazy route chunk can fail or stall exactly like the dictionary fetch
    // (#280) — Brave's resume-reload serves main.js from the immutable cache
    // but a chunk evicted from the HTTP cache, or new since the last release,
    // breaks on the reconnecting radio. A failure raises NavigationError and
    // lands here; a stall raises nothing at all, which is what the navigation
    // watchdog below exists for (#285). Both report to the same place, which
    // decides between the static surface and an in-app banner.
    provideRouter(
      routes,
      withNavigationErrorHandler((event) => inject(NavigationFailureReporter).report(event.error)),
    ),
    // Every navigation writes the document title, so a page can never keep the
    // title of the page before it.
    { provide: TitleStrategy, useExisting: TranslatedTitleStrategy },
    { provide: LocationStrategy, useClass: CollapsedBarLocationStrategy },
    provideHeldPageDialogs(),
    provideHttpClient(
      withXhr(),
      withInterceptors([
        connectivityInterceptor,
        authInterceptor,
        readerOutputVersionInterceptor,
        transientGatewayRetryInterceptor,
        escapeJsonSlashesInterceptor,
      ]),
    ),
    { provide: API_BASE_URL, useValue: environment.apiBaseUrl },
    // LOCALE_WRITER defaults to a no-op (see locale-writer.ts) so most of the
    // app never needs HttpClient just to construct LanguageService; the running
    // app overrides it here with the real, HttpClient-backed writer.
    { provide: LOCALE_WRITER, useExisting: HttpLocaleWriter },
    // PREFERENCES_WRITER defaults to a no-op (see preferences-writer.ts) for the
    // same reason LOCALE_WRITER does; the running app overrides it here too.
    { provide: PREFERENCES_WRITER, useExisting: HttpPreferencesWriter },
    { provide: SHARING_WRITER, useExisting: HttpSharingWriter },
    // DIGEST_WRITER defaults to a no-op (see digest-writer.ts) for the same
    // reason LOCALE_WRITER does; the running app overrides it here too.
    { provide: DIGEST_WRITER, useExisting: HttpDigestWriter },
    provideTransloco({
      config: {
        availableLangs: [...LANGS],
        defaultLang: FALLBACK_LANG,
        fallbackLang: FALLBACK_LANG,
        reRenderOnLangChange: true,
        prodMode: !isDevMode(),
        missingHandler: { logMissingKey: isDevMode(), useFallbackTranslation: true },
      },
      loader: HttpTranslocoLoader,
    }),
    // Resolve the persisted/detected language and preload its dictionary before
    // the first render, so the app never flashes English before switching to
    // German. Bounded and non-fatal (#280): a failed or stalled dictionary
    // request falls back to the bundled English instead of rejecting bootstrap
    // and leaving a permanently blank page.
    provideAppInitializer(() => {
      const language = inject(LanguageService); // constructing it sets the active lang
      const transloco = inject(TranslocoService);
      return preloadInitialLanguage(transloco, language.lang());
    }),
    // Must run in an injection context, and only once the router exists.
    provideAppInitializer(() => startNavigationWatchdog()),
    provideAppInitializer(() => startTruncatedTextTitles()),
    provideAppInitializer(() => startConnectivitySettings()),
    // The overlay container must precede the hidden playback host in tree order, or CSS refuses the slot as its anchor.
    provideAppInitializer(() => {
      inject(OverlayContainer).getContainerElement();
    }),
    provideServiceWorker('ngsw-worker.js', {
      enabled: !isDevMode(),
      registrationStrategy: 'registerWhenStable:30000',
    }),
    provideAppInitializer(() => inject(AppUpdates).start()),
  ],
};
