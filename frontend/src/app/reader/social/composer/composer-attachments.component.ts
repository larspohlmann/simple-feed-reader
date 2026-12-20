import { ChangeDetectionStrategy, Component, computed, inject, input } from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { SOCIAL_NETWORK_NAMES } from '../../../core/social-network';
import { ButtonComponent } from '../../../shared/button/button.component';
import { IconComponent } from '../../../shared/icon/icon.component';
import { inputValue } from '../../../shared/input-value';
import { SpinnerComponent } from '../../../shared/spinner/spinner.component';
import { ComposerAttachments } from './composer-attachments';
import { ACCEPTED_IMAGE_TYPES, ComposerImageIntake } from './composer-image-intake';
import { ComposerLane } from './composer-lane';

@Component({
  selector: 'app-composer-attachments',
  imports: [ButtonComponent, IconComponent, SpinnerComponent, TranslocoPipe],
  templateUrl: './composer-attachments.component.html',
  styleUrl: './composer-attachments.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ComposerAttachmentsComponent {
  protected readonly attachments = inject(ComposerAttachments);
  protected readonly intake = inject(ComposerImageIntake);
  protected readonly acceptedTypes = ACCEPTED_IMAGE_TYPES;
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

  protected pickFiles(input: HTMLInputElement): void {
    this.intake.pick(Array.from(input.files ?? []));
    input.value = '';
  }

  protected writeAlt(key: string, event: Event): void {
    this.attachments.writeAlt(key, inputValue(event));
  }
}
