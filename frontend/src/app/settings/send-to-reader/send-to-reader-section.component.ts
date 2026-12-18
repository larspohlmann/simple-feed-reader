import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { SettingsStackComponent } from '../../shared/settings/stack/settings-stack.component';
import { SEND_DEVICE } from './send-device';
import { AndroidShareInstructionsComponent } from './android-share-instructions.component';
import { BookmarkletInstructionsComponent } from './bookmarklet-instructions.component';
import { ShortcutInstructionsComponent } from './shortcut-instructions.component';

@Component({
  selector: 'app-send-to-reader-section',
  imports: [
    SettingsStackComponent,
    BookmarkletInstructionsComponent,
    AndroidShareInstructionsComponent,
    ShortcutInstructionsComponent,
  ],
  templateUrl: './send-to-reader-section.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SendToReaderSectionComponent {
  protected readonly device = inject(SEND_DEVICE);
}
