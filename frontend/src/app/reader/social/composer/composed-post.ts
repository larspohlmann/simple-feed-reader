import { SocialNetworkName } from '../../../core/social-network';
import { EntryCommentDto } from '../../entry-comment';
import { ComposerKind } from './compose-request';
import { ComposerSubjectDto, PublishedPostDto } from './composer-dto';

/** What the composer published, with what the panel and the sent overlay need to show it before the network does. */
export interface SentPost extends PublishedPostDto {
  kind: ComposerKind;
  network: SocialNetworkName;
  text: string;
  authorHandle: string | null;
  subject: ComposerSubjectDto | null;
  comment: EntryCommentDto | null;
}
