import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { MarkedTextComponent } from '../../shared/marked-text/marked-text.component';
import { splitHashtags } from './hashtags';

/** Text with its hashtags muted, so the sentence reads first. */
@Component({
  selector: 'app-hashtag-text',
  imports: [MarkedTextComponent],
  templateUrl: './hashtag-text.component.html',
  styleUrl: './hashtag-text.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class HashtagTextComponent {
  readonly text = input('');
  readonly terms = input<string[]>([]);
  readonly pieces = computed(() => splitHashtags(this.text()));
}
