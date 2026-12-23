import {
  ChangeDetectionStrategy,
  Component,
  ElementRef,
  Injector,
  Signal,
  WritableSignal,
  afterNextRender,
  computed,
  effect,
  inject,
  linkedSignal,
  signal,
  viewChild,
} from '@angular/core';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { CdkScrollable } from '@angular/cdk/scrolling';
import { Router } from '@angular/router';
import { TranslocoPipe, TranslocoService } from '@jsverse/transloco';
import { IconComponent } from '../../../../shared/icon/icon.component';
import { MarqueeComponent } from '../../../../shared/marquee/marquee.component';
import { PillDirective } from '../../../../shared/pill/pill.directive';
import { LanguageService } from '../../../../core/i18n/language.service';
import { AudioPlayerService, AudioTrackEntry, SKIP_SECONDS } from '../../../audio-player.service';
import { formatDuration, relativeTime } from '../../../format';
import { LayoutService } from '../../../layout.service';
import { prefersReducedMotion } from '../../../../core/reduced-motion';
import { playbackKindOf } from '../../../audio/playback/playback-kind';
import { PLAYBACK_VIDEO_SUPPORTED } from '../../../audio/playback/video-display';
import { entryParam } from '../../../query/slug';
import { entryChangeParams } from '../../../query/link-param';
import { AudioArtworkComponent } from '../audio-artwork/audio-artwork.component';
import { AudioChaptersComponent } from '../audio-chapters/audio-chapters.component';
import { AudioPlaylistComponent } from '../audio-playlist/audio-playlist.component';
import { ScrubberComponent } from '../scrubber/scrubber.component';
import { PlaybackVideoSlotDirective } from './playback-video-slot.directive';

export const BIG_PLAYER_TITLE_ID = 'big-player-title';

/** AudioSurface owns whether the player shows the playlist, so it outlasts one opening. */
export interface BigPlayerData {
  playlistShown: WritableSignal<boolean>;
}

/** Far enough that a scroll-ish wobble does not close the sheet, as on the action sheet. */
const SWIPE_DISMISS_DISTANCE = 60;

/**
 * The now-playing view behind the mini bar's artwork (#1442). Like the bar it holds no
 * playback state, so it opens on a paused, rehydrated track too; it closes itself once
 * nothing is loaded.
 */
@Component({
  selector: 'app-big-player',
  imports: [
    IconComponent,
    MarqueeComponent,
    PillDirective,
    AudioArtworkComponent,
    AudioChaptersComponent,
    AudioPlaylistComponent,
    PlaybackVideoSlotDirective,
    ScrubberComponent,
    TranslocoPipe,
  ],
  templateUrl: './big-player.component.html',
  styleUrl: './big-player.component.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
  hostDirectives: [CdkScrollable],
  host: {
    '(touchstart)': 'onTouchStart($event)',
    '(touchend)': 'onTouchEnd($event)',
  },
})
export class BigPlayerComponent {
  protected readonly player = inject(AudioPlayerService);
  private readonly ref = inject(DialogRef);
  private readonly router = inject(Router);
  private readonly language = inject(LanguageService);
  private readonly i18n = inject(TranslocoService);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly data = inject<BigPlayerData>(DIALOG_DATA);
  private readonly injector = inject(Injector);
  private readonly videoSupported = inject(PLAYBACK_VIDEO_SUPPORTED);
  private readonly playlistButton = viewChild.required<ElementRef<HTMLElement>>('playlistButton');
  private readonly videoToggle = viewChild<ElementRef<HTMLElement>>('videoToggle');
  private readonly chapterSection = viewChild<ElementRef<HTMLElement>>('chapterSection');
  private readonly excerptText = viewChild<ElementRef<HTMLElement>>('excerptText');

  protected readonly titleId = BIG_PLAYER_TITLE_ID;
  protected readonly skipStep = SKIP_SECONDS;
  protected readonly format = formatDuration;
  protected readonly dragging = signal(false);
  protected readonly sheet = inject(LayoutService).isPhone;
  protected readonly playlistShown = this.data.playlistShown.asReadonly();
  /** The only queued track's list opens; in a longer queue both lists start closed (#1821). */
  protected readonly chaptersShown = linkedSignal(() => this.player.tracks().length === 1);
  protected readonly excerptShown = linkedSignal({
    source: this.player.current,
    computation: () => false,
  });
  protected readonly excerptClipped = signal(false);
  protected readonly videoOffered = computed(() => {
    const track = this.player.current();
    return this.videoSupported && !!track && playbackKindOf(track.url) === 'youtube';
  });
  protected readonly videoShown = linkedSignal({
    source: this.videoOffered,
    computation: () => false,
  });
  protected readonly cinemaMode = linkedSignal({
    source: this.videoShown,
    computation: () => false,
  });

  protected readonly remaining = computed(() =>
    formatDuration(Math.max(0, this.player.duration() - this.player.position())),
  );
  /** The article when its own title differs from the track's; otherwise the track title links to it. */
  protected readonly separateArticle = computed(() => {
    const track = this.player.current();
    const entry = track?.entry;
    return entry && entry.title !== '' && entry.title !== track.title ? entry : null;
  });
  /** Translated here, not by the pipe: the time changes every second, and the pipe resubscribes on each change. */
  protected readonly chapterLeft = computed(() => {
    const progress = this.player.chapterControls.progress();
    this.language.lang();
    return progress
      ? this.i18n.translate('reader.audioPlayer.chapterLeft', {
          time: formatDuration(progress.secondsLeft),
        })
      : null;
  });
  protected readonly published = computed(() => {
    const entry = this.player.current()?.entry;
    return entry ? relativeTime(entry.publishedAt, this.language.lang()) : '';
  });

  private swipeStart: number | null = null;

  constructor() {
    effect(() => {
      if (!this.player.current()) this.ref.close();
    });
    effect((onCleanup) => {
      this.player.current();
      const text = this.excerptText()?.nativeElement;
      if (!text || typeof ResizeObserver === 'undefined') return;
      const observer = new ResizeObserver(() =>
        this.excerptClipped.set(text.scrollHeight > text.clientHeight),
      );
      observer.observe(text);
      onCleanup(() => observer.disconnect());
    });
  }

  protected minimise(): void {
    this.ref.close();
  }

  protected showVideo(): void {
    this.videoShown.set(true);
    this.focusAfterRender();
  }

  protected hideVideo(): void {
    this.videoShown.set(false);
    this.focusAfterRender();
  }

  protected toggleCinemaMode(): void {
    this.cinemaMode.update((cinema) => !cinema);
  }

  private focusAfterRender(): void {
    afterNextRender(() => this.videoToggle()?.nativeElement.focus(), { injector: this.injector });
  }

  protected toggleExcerpt(): void {
    this.excerptShown.update((shown) => !shown);
  }

  protected togglePlaylist(): void {
    this.data.playlistShown.update((shown) => !shown);
    if (this.playlistShown()) this.reveal(this.playlistButton);
  }

  /** The list opens in place on the card, which already scrolls; the sheet brings it up. */
  protected toggleChapters(): void {
    this.chaptersShown.update((shown) => !shown);
    if (this.sheet() && this.chaptersShown()) this.reveal(this.chapterSection);
  }

  private reveal(target: Signal<ElementRef<HTMLElement> | undefined>): void {
    afterNextRender(
      () =>
        target()?.nativeElement.scrollIntoView({
          block: 'start',
          behavior: prefersReducedMotion() ? 'auto' : 'smooth',
        }),
      { injector: this.injector },
    );
  }

  protected openArticle(entry: AudioTrackEntry): void {
    void this.router.navigate([], {
      queryParams: entryChangeParams(entryParam(entry.id, entry.title)),
      queryParamsHandling: 'merge',
    });
    this.ref.close();
  }

  protected onTouchStart(event: TouchEvent): void {
    const exempt =
      event.target instanceof Element && event.target.closest('app-scrubber, app-audio-playlist');
    const scrolled = this.host.nativeElement.scrollTop > 0;
    this.swipeStart =
      event.touches.length === 1 && !exempt && !scrolled ? event.touches[0].clientY : null;
  }

  protected onTouchEnd(event: TouchEvent): void {
    const end = event.changedTouches[0].clientY;
    if (this.swipeStart !== null && end - this.swipeStart > SWIPE_DISMISS_DISTANCE) {
      this.ref.close();
    }
    this.swipeStart = null;
  }
}
