import { Component, computed, inject, input } from '@angular/core';
import { NgTemplateOutlet } from '@angular/common';
import { EntryActionHandler } from './entry-action-handler';
import { TranslocoPipe } from '@jsverse/transloco';
import { IconComponent, IconSize } from '../../../shared/icon/icon.component';
import { FlagToggleDirective } from '../../../shared/flag-toggle/flag-toggle.directive';
import { EntryDto } from '../../models';
import { EmbedDetailsApi } from '../../embed-details-api';
import { AudioPlayerService } from '../../audio-player.service';
import { embedMediaOfUrl } from '../../audio/embed-media';
import { EntryAudio } from '../../audio/entry-audio';
import { EntryLikeComponent } from '../entry-like/entry-like.component';
import { ListenLauncher } from '../../audio/listen-launcher';
import { LabelButtonDirective } from '../../labels/label-button.directive';
import { isLabellable } from '../../labels/labellable';
import { injectOffline } from '../../../offline/connectivity.service';

/** The per-entry action cluster; its handlers stop propagation but never `preventDefault()`, which would cancel the button's own activation. */
@Component({
  selector: 'app-entry-actions',
  imports: [
    IconComponent,
    EntryLikeComponent,
    TranslocoPipe,
    FlagToggleDirective,
    LabelButtonDirective,
    NgTemplateOutlet,
  ],
  templateUrl: './entry-actions.component.html',
  styleUrl: './entry-actions.component.scss',
  host: { '[class.glyph-md]': "size() === 'md'" },
})
export class EntryActionsComponent {
  protected readonly offline = injectOffline();
  readonly entry = input.required<EntryDto>();
  /** Glyph size for the icons. The standard list (`entry-row`) renders
   *  `md`; magazine blocks keep `sm`. Only these two are offered — the
   *  tap-target math is defined for both (see `glyph-md` in the stylesheet). */
  readonly size = input<Extract<IconSize, 'sm' | 'md'>>('sm');
  /** Off in the article view, whose own Listen row offers the same two controls. */
  readonly audio = input(true);
  readonly like = input<'first' | 'after-favorite' | 'none'>('after-favorite');
  /** `list` reads label, keep, favorite; `article` favorite, keep, label. */
  readonly order = input<'list' | 'article'>('list');
  protected readonly entryAudio = new EntryAudio(
    {
      entry: this.entry,
      embed: {
        media: () => embedMediaOfUrl(this.entry().url ?? ''),
        details: inject(EmbedDetailsApi),
      },
    },
    inject(AudioPlayerService),
    inject(ListenLauncher),
  );
  protected readonly actions = inject(EntryActionHandler);
  protected readonly labelsShown = computed(() => isLabellable(this.entry()));
}
