import { DOCUMENT } from '@angular/common';
import {
  afterRenderEffect,
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  linkedSignal,
  signal,
  viewChild,
  viewChildren,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { DisclosureComponent } from '../../shared/disclosure/disclosure.component';
import { ErrorBannerComponent } from '../../shared/error-banner/error-banner.component';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { RecommendationDebugLogComponent } from '../recommendations/recommendation-debug-log.component';
import { RecommendationDebugToggleComponent } from '../recommendations/recommendation-debug-toggle.component';
import { RecommendationRunHistoryComponent } from '../recommendations/recommendation-run-history.component';
import { AiExplanationComponent } from './ai-explanation/ai-explanation.component';
import { AiFailureText } from './ai-failure-text';
import { groupByProvider } from './ai-providers';
import { AiConfig, AiSettingsService } from './ai-settings.service';
import { AiStatusComponent } from './ai-status/ai-status.component';
import { connectionSetup } from './connection-setup';
import { catchLostFocus } from './focus-hand-over';
import { ProviderBlockComponent } from './provider-block/provider-block.component';
import { SetupGuideComponent } from './setup-guide/setup-guide.component';

/** A number is the row whose model is still to be chosen. */
type GuideState = 'closed' | 'connecting' | number;

function standsBesideModelInUse(configs: readonly AiConfig[], id: number): boolean {
  const isSpare = configs.some((config) => config.id === id && !config.active);

  return isSpare && configs.some((config) => config.active);
}

@Component({
  selector: 'app-ai-section',
  imports: [
    AiExplanationComponent,
    AiStatusComponent,
    ButtonComponent,
    DisclosureComponent,
    ErrorBannerComponent,
    ProviderBlockComponent,
    RecommendationDebugLogComponent,
    RecommendationDebugToggleComponent,
    RecommendationRunHistoryComponent,
    SettingsGroupComponent,
    SettingsStackComponent,
    SetupGuideComponent,
    TranslocoPipe,
  ],
  providers: [AiSettingsService],
  templateUrl: './ai-section.component.html',
  styleUrl: './ai-section.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class AiSectionComponent {
  readonly ai = inject(AiSettingsService);
  private readonly failureText = inject(AiFailureText);
  private readonly status = viewChild(AiStatusComponent);
  private readonly setupGuides = viewChildren(SetupGuideComponent);
  private readonly keepButtons = viewChildren<ButtonComponent>('keepButton');
  private readonly loadBanners = viewChildren<ErrorBannerComponent>('loadBanner');
  private readonly addedBanner = viewChild<ElementRef<HTMLElement>>('addedBanner');

  /** Stays during a retry, which clears the failure at its start: the pressed button keeps the focus. */
  readonly loadFailure = linkedSignal<string | null, string | null>({
    source: () => this.failureText.forAction(this.ai.failure(), 'load'),
    computation: (message, previous) =>
      this.ai.loaded() ? null : (message ?? previous?.value ?? null),
  });
  readonly providers = computed(() => groupByProvider(this.ai.configs()));

  private readonly guide = signal<GuideState>('closed');
  readonly guideIsOpen = computed(() => this.guide() !== 'closed');
  readonly unfinished = computed(
    () => this.ai.configs().find((config) => config.id === this.guide()) ?? null,
  );

  /** Forgotten, not only hidden, once it no longer applies: a later switch must not bring it back. */
  private readonly addedId = linkedSignal<readonly AiConfig[], number | null>({
    source: () => this.ai.configs(),
    computation: (configs, previous) => {
      const id = previous?.value ?? null;
      return id !== null && standsBesideModelInUse(configs, id) ? id : null;
    },
  });
  readonly added = computed(
    () => this.ai.configs().find((config) => config.id === this.addedId()) ?? null,
  );

  constructor() {
    // Ahead of the others, which would take the focus an added model left behind.
    this.focusAddedOnce();
    const parts = computed(() => [
      ...this.loadBanners(),
      ...this.setupGuides(),
      ...this.keepButtons(),
      ...this.ai.configs().map((config) => config.id),
    ]);
    catchLostFocus(parts, this.status);

    this.load();
  }

  retryLoad(): void {
    if (!this.ai.busy()) this.load();
  }

  connect(): void {
    this.addedId.set(null);
    this.ai.stopPicking();
    this.guide.set('connecting');
  }

  chooseModel(id: number): void {
    this.guide.set(id);
  }

  finish(id: number): void {
    this.addedId.set(null);
    this.ai.loadModels(id);
    this.chooseModel(id);
  }

  leaveGuide(): void {
    this.ai.stopPicking();
    this.guide.set('closed');
  }

  closeGuide(config: AiConfig): void {
    this.guide.set('closed');
    this.announceAdded(config);
  }

  announceAdded({ id }: AiConfig): void {
    this.addedId.set(standsBesideModelInUse(this.ai.configs(), id) ? id : null);
  }

  keep(): void {
    this.addedId.set(null);
  }

  private load(): void {
    this.ai.load(() => this.resumeSetup());
  }

  private focusAddedOnce(): void {
    const document = inject(DOCUMENT);

    afterRenderEffect(() => {
      const [keepButton] = this.keepButtons();
      const focusIsLost = document.activeElement === document.body;
      if (this.addedId() === null || !focusIsLost || !keepButton) return;

      keepButton.focus();
      this.addedBanner()?.nativeElement.scrollIntoView({ block: 'nearest' });
    });
  }

  private resumeSetup(): void {
    const setup = connectionSetup(this.ai.configs());
    if (setup.state === 'modelless') this.finish(setup.connection.id);
  }
}
