import { Provider, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { neverRecoveringImageProxy } from '../../../../testing/image-proxy-testing';
import { MagazineBlockComponent } from './magazine-block.component';
import { TRENDING_CARD_CONTEXT } from '../../trending/trending-card-context';
import { ENTRY_KINDS, EntryKind, MagazineBlock } from './magazine-block';
import { EntryDto } from '../../models';
import { EntryActionHandler } from '../../entry/entry-actions/entry-action-handler';
import { LinkReaderNavigation } from '../../shell/link-reader-navigation.service';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { aQuotedPost, anEntry, aStory, aStoryArticle } from '../../../../testing/entry-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { provideEntryActionsContext } from '../../../../testing/entry-actions-testing';
import { provideSocialAccounts } from '../../../../testing/social-accounts-testing';

const entry = (over: Partial<EntryDto> = {}): EntryDto =>
  anEntry({
    summary: '',
    imageUrl: 'https://i/a.jpg',
    imageWidth: 700,
    imageHeight: 400,
    media: [{ url: 'https://i/a.jpg', kind: 'image', width: 700, height: 400 }],
    ...over,
  });

function blockOf(kind: EntryKind, blockEntry: EntryDto): MagazineBlock {
  return kind === 'split'
    ? { kind, entry: blockEntry, story: null, imageSide: 'left' }
    : ({ kind, entry: blockEntry, story: null } as MagazineBlock);
}

function mount(block: MagazineBlock, extraProviders: Provider[] = []): HTMLElement {
  TestBed.configureTestingModule({
    imports: [MagazineBlockComponent, provideTranslocoTesting()],
    providers: [
      provideSocialAccounts(),
      provideAccountIdentity(),
      ...provideEntryActionsContext(),
      { provide: EntryActionHandler, useValue: { open: jest.fn() } },
      { provide: ImageProxyService, useValue: neverRecoveringImageProxy() },
      { provide: LinkReaderNavigation, useValue: { openAlone: jest.fn() } },
      provideRouter([]),
      ...extraProviders,
    ],
  });
  const fixture = TestBed.createComponent(MagazineBlockComponent);
  fixture.componentRef.setInput('block', block);
  fixture.detectChanges();
  return fixture.nativeElement as HTMLElement;
}

describe('MagazineBlockComponent', () => {
  afterEach(() => TestBed.resetTestingModule());

  it.each(ENTRY_KINDS)('renders the headline of a %s block', (kind) => {
    expect(mount(blockOf(kind, entry())).querySelector('.title')).not.toBeNull();
  });

  it.each(ENTRY_KINDS)("shows the poster's avatar in a %s block", (kind) => {
    const avatarEntry = entry({
      poster: { name: 'Amy', url: null, imageUrl: 'https://cdn.example/amy.jpg' },
    });

    const avatar = mount(blockOf(kind, avatarEntry)).querySelector('img.avatar');

    expect(avatar?.getAttribute('src')).toBe('https://cdn.example/amy.jpg');
  });

  it.each(ENTRY_KINDS)('renders no empty headline in a %s block', (kind) => {
    expect(mount(blockOf(kind, entry({ title: '' }))).querySelector('.title')).toBeNull();
  });

  it("hands a story block's story to its widgets", () => {
    const lead = entry();
    const story = aStory({
      outletCount: 7,
      viewed: false,
      shareCount: 0,
      articles: [aStoryArticle(lead)],
    });

    const element = mount({ kind: 'hero', entry: lead, story });

    expect(
      element.querySelector('app-entry-hero app-more-sources app-story-sources'),
    ).not.toBeNull();
  });

  describe("a story's title (#2329)", () => {
    const storyBlock = (kind: EntryKind): MagazineBlock => {
      const lead = entry();
      const story = aStory({ title: 'Harbour barrier approved', articles: [aStoryArticle(lead)] });
      return kind === 'split'
        ? { kind, entry: lead, story, imageSide: 'left' }
        : ({ kind, entry: lead, story } as MagazineBlock);
    };

    it.each(ENTRY_KINDS.filter((kind) => kind !== 'compact'))(
      'sits tucked under a %s story card',
      (kind) => {
        const title = mount(storyBlock(kind)).querySelector('app-story-title');

        expect(title?.querySelector('.title')?.textContent?.trim()).toBe(
          'Harbour barrier approved',
        );
        expect(title?.classList).toContain('tucked');
      },
    );

    it('stands alone above a compact block, which draws no card to tuck under', () => {
      const title = mount(storyBlock('compact')).querySelector('app-story-title');

      expect(title).not.toBeNull();
      expect(title?.classList).not.toContain('tucked');
    });

    it("shows the story's unread count where the reader shell keeps one (#3104)", () => {
      const unread = {
        provide: TRENDING_CARD_CONTEXT,
        useValue: { window: signal('day'), countUnread: () => 4 },
      };

      const title = mount(storyBlock('hero'), [unread]).querySelector('app-story-title');

      expect(title?.querySelector('.lead .unread')?.textContent?.trim()).toBe('4');
    });

    it('shows no unread count where nothing keeps one', () => {
      expect(mount(storyBlock('hero')).querySelector('app-story-title .lead .unread')).toBeNull();
    });

    it('is not rendered for a plain entry block', () => {
      expect(mount(blockOf('hero', entry())).querySelector('app-story-title')).toBeNull();
    });

    it("cuts the story's synopsis to a line with more beside it (#2721)", () => {
      const lead = entry();
      const story = aStory({ synopsis: 'Dockers walked out.', articles: [aStoryArticle(lead)] });
      const title = mount({ kind: 'hero', entry: lead, story } as MagazineBlock).querySelector(
        'app-story-title',
      );

      expect(title?.querySelector('.synopsis-row > p.synopsis.clamped')).not.toBeNull();
    });
  });

  it('renders a quoting block as app-entry-quoting', () => {
    const element = mount(blockOf('quoting', entry({ share: 'quote', quote: aQuotedPost() })));

    expect(element.querySelector('app-entry-quoting app-quoted-post')).not.toBeNull();
  });
});
