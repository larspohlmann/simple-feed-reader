import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { SOCIAL_NETWORK_NAMES } from '../../../core/social-network';
import { ButtonComponent } from '../../../shared/button/button.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { inputValue } from '../../../shared/input-value';
import { ProgressHairlineComponent } from '../../../shared/progress-hairline/progress-hairline.component';
import { SpinnerComponent } from '../../../shared/spinner/spinner.component';
import { Attachment, ComposerAttachments } from './composer-attachments';
import {
  ACCEPTED_IMAGE_TYPES,
  ACCEPTED_VIDEO_TYPES,
  ComposerMediaIntake,
} from './composer-media-intake';
import { ComposerLane } from './composer-lane';
import { formatDuration } from '../../format';

@Component({
  selector: 'app-composer-attachments',
  imports: [
    ButtonComponent,
    IconComponent,
    ProgressHairlineComponent,
    SpinnerComponent,
    TranslocoPipe,
  ],
  templateUrl: './composer-attachments.component.html',
  styleUrl: './composer-attachments.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ComposerAttachmentsComponent {
  protected readonly attachments = inject(ComposerAttachments);
  protected readonly intake = inject(ComposerMediaIntake);
  protected readonly acceptedTypes = computed(() =>
    this.intake.takesVideo()
      ? `${ACCEPTED_IMAGE_TYPES},${ACCEPTED_VIDEO_TYPES}`
      : ACCEPTED_IMAGE_TYPES,
  );
  readonly lanes = input.required<readonly ComposerLane[]>();
  readonly disabled = input(false);

  private readonly altLimits = computed(() =>
    this.lanes().flatMap((lane) => {
      const max = lane.context()?.media?.maxAltText;
      return max === undefined || max === null
        ? []
        : [{ network: SOCIAL_NETWORK_NAMES[lane.network], max }];
    }),
  );

  protected counters(
    altText: string,
  ): { network: string; used: number; max: number; over: boolean }[] {
    const used = altText.length;
    return this.altLimits().map((limit) => ({ ...limit, used, over: used > limit.max }));
  }

  protected previewSource({ kind, facts, staged }: Attachment): string | null {
    return (kind === 'video' ? facts?.preview : staged?.preview) ?? null;
  }

  protected formatLength(durationMs: number): string {
    return formatDuration(durationMs / 1000);
  }

  protected percent(share: number): number {
    return Math.round(share * 100);
  }

  protected pickFiles(input: HTMLInputElement): void {
    this.intake.pick(Array.from(input.files ?? []));
    input.value = '';
  }

  protected writeAlt(key: string, event: Event): void {
    this.attachments.writeAlt(key, inputValue(event));
  }
}
