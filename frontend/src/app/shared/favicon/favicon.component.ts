import { Component, computed, input, linkedSignal, ChangeDetectionStrategy } from '@angular/core';
import { avatarThumbnailUrl } from '../avatar-thumbnail';
import { IconComponent } from '../icon/icon.component';

/**
 * A tiny site favicon shown in front of a source name, or the poster's round
 * avatar in its place when the entry names one. Falls back to the rss
 * glyph when the feed has no resolved favicon or the image fails to load
 * (dead icon URL, 404). `referrerpolicy=no-referrer` keeps the app's URL out
 * of the request to the third-party icon host.
 */
@Component({
  selector: 'app-favicon',
  imports: [IconComponent],
  templateUrl: './favicon.component.html',
  styleUrl: './favicon.component.scss',
  changeDetection: ChangeDetectionStrategy.Eager,
  host: { '[style.--favicon-size.px]': 'size()' },
})
export class FaviconComponent {
  readonly url = input<string | null>(null);
  readonly avatarUrl = input<string | null>(null);
  readonly size = input(16);

  protected readonly broken = linkedSignal({ source: this.url, computation: () => false });
  protected readonly avatarBroken = linkedSignal({
    source: this.avatarUrl,
    computation: () => false,
  });
  protected readonly src = computed(() => (this.broken() ? null : this.url()));
  protected readonly avatarSrc = computed(() =>
    this.avatarBroken() ? null : avatarThumbnailUrl(this.avatarUrl()),
  );
}
