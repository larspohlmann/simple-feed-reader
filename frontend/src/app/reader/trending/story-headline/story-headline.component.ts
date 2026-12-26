import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  input,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { FitTitleDirective } from '../../../shared/fit-title/fit-title.directive';
import { IconComponent } from '../../../shared/icon/icon.component';
import { STORY_ICON, storyRisingId, storySynopsisId, storyTitleId } from '../story';

/** A Trending story's glyph, event headline, optional `storyMeta` line and synopsis: the Trending card's face, and the story page's lead. */
@Component({
  selector: 'app-story-headline',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [FitTitleDirective, IconComponent, TranslocoPipe],
  templateUrl: './story-headline.component.html',
  styleUrl: './story-headline.component.scss',
})
export class StoryHeadlineComponent {
  protected readonly host: HTMLElement = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;

  readonly storyId = input.required<number>();
  readonly title = input.required<string>();
  readonly synopsis = input<string | null>(null);
  readonly unreadCount = input(0);
  readonly rising = input(false);
  protected readonly storyIcon = STORY_ICON;
  protected readonly titleId = computed(() => storyTitleId(this.storyId()));
  protected readonly risingId = computed(() => storyRisingId(this.storyId()));
  protected readonly synopsisId = computed(() => storySynopsisId(this.storyId()));
}
