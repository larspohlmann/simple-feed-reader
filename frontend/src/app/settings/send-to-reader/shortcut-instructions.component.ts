import { DOCUMENT } from '@angular/common';
import { ChangeDetectionStrategy, Component, ElementRef, inject, input } from '@angular/core';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { ButtonComponent } from '../../shared/button/button.component';
import { IconComponent } from '../../shared/icon/icon.component';
import { ImageLightbox } from '../../shared/lightbox/image-lightbox.service';
import { LightboxSlide } from '../../shared/lightbox/lightbox-slide';
import { SettingsGroupComponent } from '../../shared/settings/settings-group/settings-group.component';
import { SettingsRowComponent } from '../../shared/settings/settings-row/settings-row.component';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { CopyConfirmation } from '../../shared/toast/copy-confirmation.service';
import { SEND_TARGETS } from './send-targets';

@Component({
  selector: 'app-shortcut-instructions',
  imports: [
    SettingsStackComponent,
    SettingsGroupComponent,
    SettingsRowComponent,
    ButtonComponent,
    IconComponent,
    TranslocoPipe,
  ],
  templateUrl: './shortcut-instructions.component.html',
  styleUrl: './shortcut-instructions.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ShortcutInstructionsComponent {
  readonly deviceKey = input('');
  readonly marksExperimental = input(true);

  private readonly copyConfirmation = inject(CopyConfirmation);
  private readonly lightbox = inject(ImageLightbox);
  private readonly transloco = inject(TranslocoService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);

  private readonly baseUri = inject(DOCUMENT).baseURI;
  protected readonly steps = [
    'rename',
    'name',
    'encode',
    'details',
    'input',
    'variable',
    'text',
    'open',
    'share',
    'pick',
  ].map((id) => ({
    id,
    textKey: `settings.sendToReader.shortcut.step.${id}`,
    altKey: `settings.sendToReader.shortcut.screenshot.${id}`,
    src: `send-to-reader/shortcut-${id}.webp`,
    largeSrc: `send-to-reader/shortcut-${id}-large.webp`,
  }));
  protected readonly shortcuts = SEND_TARGETS.map((target) => ({
    ...target,
    address: target.buildAddress(this.baseUri),
  }));

  protected copy(address: string): void {
    this.copyConfirmation.copy(address, {
      copied: 'settings.sendToReader.copied',
      failed: 'settings.sendToReader.copyFailed',
    });
  }

  protected enlarge(index: number): void {
    const origins = this.host.nativeElement.querySelectorAll<HTMLElement>('.tutorial-shot');
    const slides: LightboxSlide[] = this.steps.map((step, position) => ({
      src: new URL(step.largeSrc, this.baseUri).href,
      srcset: null,
      width: 720,
      height: 1566,
      sizeKnown: true,
      alt: this.transloco.translate(step.altKey),
      caption: `${position + 1}. ${this.transloco.translate(step.textKey)}`,
      origin: origins.item(position),
    }));
    void this.lightbox.open({ slides, index });
  }
}
