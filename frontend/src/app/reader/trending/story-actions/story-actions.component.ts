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

  measureWidth(): number {
    return this.group()?.nativeElement.getBoundingClientRect().width ?? 0;
  }
}
