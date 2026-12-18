import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { SEND_DEVICE } from './send-device';
import { BookmarkletInstructionsComponent } from './bookmarklet-instructions.component';

@Component({
  selector: 'app-send-to-reader-section',
  imports: [BookmarkletInstructionsComponent],
  templateUrl: './send-to-reader-section.component.html',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SendToReaderSectionComponent {
  protected readonly device = inject(SEND_DEVICE);
}
