import { Injectable, computed, effect, inject, signal, untracked } from '@angular/core';
import { Router } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { SubscriptionsStore } from '../state/subscriptions.store';
import { CatalogAvailability } from '../feeds/catalog/catalog-availability';
import { OnboardingSkip } from '../feeds/catalog/onboarding-skip';
import { injectQueryParameters } from '../query/inject-query-parameters';
import { namesArticle } from '../query/names-article';
import { RefreshService } from '../state/refresh.service';

@Injectable()
export class ReaderOnboarding {
  private readonly router = inject(Router);
  private readonly auth = inject(AuthService);
  private readonly subscriptions = inject(SubscriptionsStore);
  private readonly catalog = inject(CatalogAvailability);
  private readonly skip = inject(OnboardingSkip);
  private readonly refresh = inject(RefreshService);
  private readonly queryParameters = injectQueryParameters();

  private readonly addressNamesArticle = computed(() => namesArticle(this.queryParameters()));

  readonly showCatalogEmptyWarning = computed(
    () => this.auth.isAdmin() && this.catalog.knownEmpty(),
  );

  private readonly awaitingFirstFetch = computed(
    () =>
      this.subscriptions.resolved() &&
      this.subscriptions.subscriptions().length > 0 &&
      this.subscriptions
        .subscriptions()
        .every((subscription) => subscription.lastFetchedAt === null),
  );

  private readonly sweptOnce = signal(false);
  /** Unlike the permanent `sweptOnce` latch, clears once the sweep lands without error. */
  private readonly sweepInFlight = signal(false);
  readonly sweeping = this.sweepInFlight.asReadonly();

  readonly showFetchProgress = computed(() => this.sweeping() && this.refresh.failure() === null);

  /** A failed load also resolves empty; `error()` keeps that from reading as onboarding. */
  private readonly emptySubscriptionsNeedingOnboarding = computed(
    () =>
      this.subscriptions.resolved() &&
      !this.subscriptions.error() &&
      this.subscriptions.subscriptions().length === 0 &&
      !this.skip.wasSkipped(),
  );

  /** An unanswered catalog counts as running: the redirect is still undecided. */
  readonly running = computed(() => {
    if (this.awaitingFirstFetch() || this.sweeping()) return true;
    if (!this.emptySubscriptionsNeedingOnboarding()) return false;
    if (!this.catalog.resolved()) return true;
    return this.catalog.hasEntries();
  });

  constructor() {
    effect(() => {
      if (!this.emptySubscriptionsNeedingOnboarding() || !this.catalog.hasEntries()) return;
      if (this.addressNamesArticle()) return;
      void this.router.navigate(['/discover'], { replaceUrl: true });
    });

    // Driven by state, not a call: run() early-returns while running, so a call could be lost.
    effect(() => {
      if (!this.awaitingFirstFetch() || this.sweptOnce()) return;
      this.sweptOnce.set(true);
      this.sweepInFlight.set(true);
      this.refresh.run();
    });

    effect(() => {
      if (this.sweeping() && !this.refresh.running() && this.refresh.failure() === null) {
        untracked(() => this.sweepInFlight.set(false));
      }
    });
  }
}
