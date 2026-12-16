import { computed, untracked } from '@angular/core';
import { EMPTY, catchError } from 'rxjs';
import { AudioPlayerService } from '../audio-player.service';
import { firstAudioAttachment, toAudioTrack } from './audio-attachment';
import { chaptersOnly } from './audio-track';
import type { EmbedMedia } from './embed-media';
import { embedTrackOrigin, toEmbedTrack } from './embed-track';
import type { EmbedDetailsApi } from '../embed-details-api';
import { ChapterDto, EntryDto } from '../models';
import { formatDuration } from '../format';
import { ListenLauncher } from './listen-launcher';

export interface EntryEmbed {
  readonly media: () => EmbedMedia | null;
  readonly details: Pick<EmbedDetailsApi, 'detailsOf'>;
}

export interface EntryAudioSource {
  readonly entry: () => EntryDto | null | undefined;
  readonly chapters?: () => ChapterDto[];
  /** Played when the entry has no audio enclosure. */
  readonly embed?: EntryEmbed;
}

/** An entry's audio enclosure, else its embed, with the controls the article view and the list rows share (#1436). */
export class EntryAudio {
  readonly attachment = computed(() =>
    firstAudioAttachment(this.source.entry()?.attachments ?? []),
  );

  private readonly embed = computed(() =>
    this.attachment() ? null : (this.source.embed?.media() ?? null),
  );

  readonly track = computed(() => {
    const entry = this.source.entry();
    if (!entry) return null;
    const attachment = this.attachment();
    if (attachment) return toAudioTrack(entry, attachment, this.source.chapters?.() ?? []);
    const embed = this.embed();
    return embed ? toEmbedTrack(embedTrackOrigin(entry), embed) : null;
  });

  /** The feed-declared length as `m:ss`, else the one the playlist knows, else null. */
  readonly duration = computed(() => {
    const seconds = this.attachment()?.durationInSeconds ?? this.queuedTrack()?.durationInSeconds;
    return seconds ? formatDuration(seconds) : null;
  });

  private readonly queuedTrack = computed(() => {
    const url = this.track()?.url;
    return this.player.tracks().find((track) => track.url === url);
  });

  readonly queued = computed(() => {
    const track = this.track();
    return track !== null && this.player.isQueued(track.url);
  });

  readonly playing = computed(() => {
    const track = this.track();
    return track !== null && this.player.playing() && this.player.current()?.url === track.url;
  });

  constructor(
    private readonly source: EntryAudioSource,
    private readonly player: AudioPlayerService,
    private readonly launcher: ListenLauncher,
  ) {}

  play(): void {
    const track = this.track();
    const embed = this.embed();
    if (track) this.launcher.listen(track, () => this.describe(embed));
  }

  togglePlaying(): void {
    if (this.playing()) this.player.toggle();
    else this.play();
  }

  /** Gives the queued track its chapters once the article has them; reads nothing of the queue. */
  shareChapters(): void {
    const track = this.track();
    const chapters = track?.chapters;
    if (!track || !chapters) return;
    untracked(() => this.player.describe(track.url, chaptersOnly(chapters)));
  }

  toggleQueued(): void {
    const track = this.track();
    if (!track) return;
    this.player.toggleQueued(track);
    if (this.player.isQueued(track.url)) this.describe(this.embed());
  }

  private describe(embed: EmbedMedia | null): void {
    if (!embed) return;
    this.source.embed?.details
      .detailsOf(embed)
      .pipe(catchError(() => EMPTY))
      .subscribe((details) => this.player.describe(embed.url, details));
  }
}
