import {
  ChangeDetectionStrategy,
  Component,
  computed,
  ElementRef,
  inject,
  input,
  viewChild,
} from '@angular/core';
import { TranslocoPipe } from '@jsverse/transloco';
import { cssPixels } from '../../../shared/css-pixels';
import { IconComponent } from '../../../shared/icon/icon.component';
import { IconButtonDirective } from '../../../shared/icon-button/icon-button.directive';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { StoryRef } from '../trending.models';
import { STORY_ACTIONS } from './story-actions';

/** A Trending story's buttons on its title card (#2017, #2128, #2442, #3275). */
@Component({
  selector: 'app-story-actions',
  changeDetection: ChangeDetectionStrategy.OnPush,
  imports: [TranslocoPipe, IconComponent, IconButtonDirective, FlagToggleDirective],
  templateUrl: './story-actions.component.html',
  styleUrl: './story-actions.component.scss',
})
export class StoryActionsComponent {
  readonly story = input.required<StoryRef>();

  private readonly provided = inject(STORY_ACTIONS, { optional: true });

  private readonly group = viewChild<ElementRef<HTMLElement>>('group');

  readonly actions = computed(() => {
    const actions = this.provided?.();
    if (!actions) return null;
    const story = this.story();
    return {
      followed: actions.isFollowed(story),
      inDigest: actions.digest.inclusion(story),
      actions,
    };
  });

  /** Its width now, and with the envelope a follow adds. */
  measureWidths(): { shown: number; withEnvelope: number } {
    const group = this.group()?.nativeElement;
    if (!group) return { shown: 0, withEnvelope: 0 };
    const shown = group.getBoundingClientRect().width;
    const hasEnvelope = this.actions()?.inDigest != null;
    if (hasEnvelope) return { shown, withEnvelope: shown };
    const button = group.firstElementChild?.getBoundingClientRect().width ?? 0;
    const gap = cssPixels(getComputedStyle(group).columnGap);
    return { shown, withEnvelope: shown + gap + button };
  }
}
