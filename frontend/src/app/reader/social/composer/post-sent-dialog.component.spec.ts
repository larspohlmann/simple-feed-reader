import { TestBed } from '@angular/core/testing';
import { DIALOG_DATA, DialogRef } from '@angular/cdk/dialog';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { LinkComposerSubjectDto, PostComposerSubjectDto } from './composer-dto';
import { SentPost } from './composed-post';
import { PostSentDialogComponent } from './post-sent-dialog.component';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

describe('PostSentDialogComponent', () => {
  const close = jest.fn();

  const story: LinkComposerSubjectDto = {
    kind: 'link',
    card: {
      url: 'https://example.com/story',
      title: 'A long read',
      description: null,
      imageUrl: 'https://example.com/lead.jpg',
      siteName: 'example.com',
    },
  };
  const quoted: PostComposerSubjectDto = {
    kind: 'post',
    authorName: 'Ann',
    authorHandle: '@ann@hachyderm.io',
    excerpt: 'What do you think?',
    card: null,
  };
  const sent = (overrides: Partial<SentPost> = {}): SentPost => ({
    address: 'at://did:plc:a/app.bsky.feed.post/9',
    url: 'https://bsky.app/profile/alice.test/post/9',
    text: 'Worth a read\nhttps://example.com/story',
    authorHandle: '@alice.test',
    kind: 'link',
    network: 'bluesky',
    subject: story,
    ...overrides,
  });

  function mount(posted: SentPost | SentPost[]): HTMLElement {
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        provideConnectivityForTest(),
        { provide: DialogRef, useValue: { close } },
        { provide: DIALOG_DATA, useValue: Array.isArray(posted) ? posted : [posted] },
      ],
    });
    const fixture = TestBed.createComponent(PostSentDialogComponent);
    fixture.detectChanges();
    return fixture.nativeElement as HTMLElement;
  }

  const buttonLabelled = (element: HTMLElement, label: string) =>
    Array.from(element.querySelectorAll('button')).find(
      (button) => button.textContent?.trim() === label,
    );

  afterEach(() => close.mockReset());

  it('shows a link post as sent, the account it went out as, and the article card', () => {
    const element = mount(sent());

    expect(element.querySelector('h1, h2')?.textContent).toContain('Posted on Bluesky');
    expect(element.querySelector('.account')?.textContent).toContain('As @alice.test');
    expect(element.querySelector('.text')?.textContent).toBe(
      'Worth a read\nhttps://example.com/story',
    );
    const card = element.querySelector('.article')!;
    expect(card.querySelector('.title')?.textContent).toContain('A long read');
    expect(card.querySelector('.site')?.textContent).toContain('example.com');
    expect(card.querySelector('img')?.getAttribute('src')).toBe('https://example.com/lead.jpg');
    expect(buttonLabelled(element, 'Open post')).toBeDefined();
  });

  it('offers no Open button when the network named no link', () => {
    const element = mount(sent({ url: null }));

    expect(buttonLabelled(element, 'Open post')).toBeUndefined();
    expect(buttonLabelled(element, 'Close')).toBeDefined();
  });

  it('shows a quote with the post it quoted', () => {
    const element = mount(sent({ kind: 'quote', network: 'mastodon', subject: quoted }));

    expect(element.querySelector('h1, h2')?.textContent).toContain('Quote posted on Mastodon');
    const shown = element.querySelector('.target')!;
    expect(shown.textContent).toContain('Ann');
    expect(shown.textContent).toContain('What do you think?');
    expect(element.querySelector('.article')).toBeNull();
  });

  it('heads a text post by its network, with nothing above its text', () => {
    const element = mount(sent({ kind: 'post', network: 'bluesky', subject: null }));

    expect(element.querySelector('h1, h2')?.textContent).toContain('Posted on Bluesky');
    expect(element.querySelector('app-composer-subject')).toBeNull();
  });

  it('shows no subject for a post without one', () => {
    const element = mount(sent({ subject: null }));

    expect(element.querySelector('app-composer-subject')).toBeNull();
    expect(element.querySelector('.post .text')!.textContent).toContain('Worth a read');
  });

  it('shows the link card of the post it quoted', () => {
    const card = {
      url: 'https://www.politico.com/news/bill',
      title: 'Senate passes the bill',
      description: null,
      imageUrl: null,
      siteName: 'politico.com',
    };
    const element = mount(
      sent({ kind: 'quote', network: 'mastodon', subject: { ...quoted, card } }),
    );

    expect(element.querySelector('.target .article .title')!.textContent).toContain(
      'Senate passes the bill',
    );
  });

  it('opens the post on the network in a new tab', () => {
    const open = jest.spyOn(window, 'open').mockImplementation(() => null);
    const element = mount(sent());

    buttonLabelled(element, 'Open post')!.click();

    expect(open).toHaveBeenCalledWith(
      'https://bsky.app/profile/alice.test/post/9',
      '_blank',
      'noopener,noreferrer',
    );
    expect(close).toHaveBeenCalled();
    open.mockRestore();
  });

  it('closes on Close', () => {
    const element = mount(sent());

    buttonLabelled(element, 'Close')!.click();

    expect(close).toHaveBeenCalled();
  });

  describe('with two posts', () => {
    const mastodonPost = sent({
      address: 'https://m.test/1',
      url: 'https://m.test/@bob/1',
      authorHandle: '@bob@m.test',
      network: 'mastodon',
      text: 'Worth a read https://example.com/story',
    });

    it('lists each post with its handle and its own Open', () => {
      const open = jest.spyOn(window, 'open').mockImplementation(() => null);
      const element = mount([sent(), mastodonPost]);

      const opens = Array.from(element.querySelectorAll('button')).filter(
        (button) => button.textContent?.trim() === 'Open post',
      );
      expect(opens).toHaveLength(2);
      expect(element.querySelectorAll('.account')).toHaveLength(2);
      expect(element.querySelectorAll('.text')).toHaveLength(2);
      opens[1].click();
      expect(open).toHaveBeenCalledWith('https://m.test/@bob/1', '_blank', 'noopener,noreferrer');
      expect(close).not.toHaveBeenCalled();
      open.mockRestore();
    });

    it('keeps the overlay open after opening the first post', () => {
      const open = jest.spyOn(window, 'open').mockImplementation(() => null);
      const element = mount([sent(), mastodonPost]);

      buttonLabelled(element, 'Open post')!.click();

      expect(open).toHaveBeenCalledWith(
        'https://bsky.app/profile/alice.test/post/9',
        '_blank',
        'noopener,noreferrer',
      );
      expect(close).not.toHaveBeenCalled();
      open.mockRestore();
    });

    it('names both networks in the heading', () => {
      const element = mount([sent(), mastodonPost]);

      expect(element.querySelector('h1, h2')?.textContent).toContain(
        'Posted on Bluesky and Mastodon',
      );
    });
  });

  it('reads one post as it does today', () => {
    const element = mount([sent()]);

    expect(element.querySelector('h1, h2')?.textContent).toContain('Posted on Bluesky');
    expect(element.querySelector('h1, h2')?.textContent).not.toContain(' and ');
    expect(element.querySelectorAll('.text')).toHaveLength(1);
  });
});
