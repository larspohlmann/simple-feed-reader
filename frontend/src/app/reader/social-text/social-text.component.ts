import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';
import { MarkedTextComponent } from '../../shared/marked-text/marked-text.component';
import { splitSocialTokens } from './social-tokens';

/** Text with its hashtags and mentions muted, so the sentence reads first. */
@Component({
  selector: 'app-social-text',
  imports: [MarkedTextComponent],
  templateUrl: './social-text.component.html',
  styleUrl: './social-text.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class SocialTextComponent {
  readonly text = input('');
  readonly terms = input<string[]>([]);
  readonly pieces = computed(() => splitSocialTokens(this.text()));
}
