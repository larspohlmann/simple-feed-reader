import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideTranslocoTesting } from '../../../../testing/transloco-testing';
import { NO_EMBED_DETAILS } from '../../../../testing/embed-details-testing';
import { ArticleContentComponent } from './article-content.component';
import { SocialNetworkName } from '../../../core/social-network';
import { ListAutoplayService } from '../../../core/preferences/list-autoplay.service';
import { ListAutoplayCoordinator } from '../../media/autoplay/list-autoplay-coordinator';
import { UnlockedVideoElements } from '../../media/autoplay/unlocked-video-elements';
import { ArticleLightbox } from '../lightbox/article-lightbox.service';
import { ImageProxyService } from '../../../shared/proxied-image/image-proxy.service';
import { failingImageProxy } from '../../../../testing/image-proxy-testing';
import { provideAccountIdentity } from '../../../../testing/account-identity-testing';
import { anEntry } from '../../../../testing/entry-testing';
import { embedTrackOrigin } from '../../audio/embed-track';
import {
  aMastodonAccount,
  provideSocialAccounts,
} from '../../../../testing/social-accounts-testing';
import { provideConnectivityForTest } from '../../../../testing/connectivity-testing';

@Component({
  imports: [ArticleContentComponent],
  providers: [ListAutoplayCoordinator, UnlockedVideoElements, ArticleLightbox],
  template: `<app-article-content
    [html]="html()"
    [pageUrl]="null"
    (decorated)="decorated.push($event)"
  />`,
})
class HostComponent {
  readonly html = signal('<p>One <a href="https://example.com">link</a></p>');
  readonly decorated: HTMLElement[] = [];
}

@Component({
  imports: [ArticleContentComponent],
  providers: [ListAutoplayCoordinator, UnlockedVideoElements, ArticleLightbox],
  template: `<app-article-content [html]="html" [pageUrl]="null" [network]="network" />`,
})
class MentionHostComponent {
  html = '<a href="https://mastodon.social/tags/rust">#rust</a>';
  network: SocialNetworkName | null = 'mastodon';
}

@Component({
  imports: [ArticleContentComponent],
  providers: [ListAutoplayCoordinator, UnlockedVideoElements, ArticleLightbox],
  template: `<app-article-content [html]="html" [pageUrl]="null" [origin]="origin" />`,
})
class BodyAudioHostComponent {
  readonly html =
    '<audio controls="" preload="none" src="https://x.test/a.mp3" title="Ohne echte Lobby">' +
    '<time datetime="PT2871S">47:51</time></audio>';
  readonly origin = embedTrackOrigin(anEntry({ id: 7 }));
}

describe('ArticleContentComponent', () => {
  const offline = signal(false);

  beforeEach(() => {
    offline.set(false);
    TestBed.configureTestingModule({
      imports: [provideTranslocoTesting()],
      providers: [
        ...provideConnectivityForTest(offline),
        provideAccountIdentity(),
        provideSocialAccounts([aMastodonAccount('https://home.example')]),
        { provide: ListAutoplayService, useValue: { enabled: signal(false) } },
        NO_EMBED_DETAILS,
        { provide: ImageProxyService, useValue: failingImageProxy() },
      ],
    });
  });

  it('marks its players as needing a connection while offline, and only then', () => {
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    const content = (fixture.nativeElement as HTMLElement).querySelector<HTMLElement>('.content')!;
    expect(content.classList).not.toContain('offline');

    offline.set(true);
    fixture.detectChanges();

    expect(content.classList).toContain('offline');
    expect(content.style.getPropertyValue('--needs-connection')).toBe('"Needs a connection"');
  });

  it('renders the html, decorates it, then reports the decorated element', async () => {
    const fixture = TestBed.createComponent(HostComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    const content = fixture.nativeElement.querySelector('.content') as HTMLElement;
    expect(content.querySelector('p')?.textContent).toContain('One');
    expect(content.querySelector('a')?.target).toBe('_blank');
    expect(fixture.componentInstance.decorated).toEqual([content]);
  });

  it("opens a Mastodon post's hashtag on the reader's instance", async () => {
    const fixture = TestBed.createComponent(MentionHostComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    const link = (fixture.nativeElement as HTMLElement).querySelector('a')!;
    expect(link.getAttribute('href')).toBe('https://home.example/tags/rust');
  });

  it("leaves an article's @-handle link to another site alone", async () => {
    const fixture = TestBed.createComponent(MentionHostComponent);
    fixture.componentInstance.html = '<a href="https://www.youtube.com/@MKBHD">@MKBHD</a>';
    fixture.componentInstance.network = null;
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    const link = (fixture.nativeElement as HTMLElement).querySelector('a')!;
    expect(link.getAttribute('href')).toBe('https://www.youtube.com/@MKBHD');
  });

  it("still moves a Mastodon status link in an article's body", async () => {
    const fixture = TestBed.createComponent(MentionHostComponent);
    fixture.componentInstance.html = '<a href="https://mastodon.social/@alice/1234">a post</a>';
    fixture.componentInstance.network = null;
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    const link = (fixture.nativeElement as HTMLElement).querySelector('a')!;
    expect(link.getAttribute('href')).toBe(
      `https://home.example/authorize_interaction?uri=${encodeURIComponent('https://mastodon.social/@alice/1234')}`,
    );
  });

  it('re-renders and re-decorates when the html changes', async () => {
    const fixture = TestBed.createComponent(HostComponent);
    fixture.componentInstance.html.set('<p>one</p>');
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    fixture.componentInstance.html.set(
      '<p>two <a href="https://bsky.app/hashtag/rust">#rust</a></p>',
    );
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    const content = fixture.nativeElement.querySelector('.content') as HTMLElement;
    expect(content.textContent).toContain('two');
    const link = content.querySelector('a')!;
    expect(link.getAttribute('href')).toBe('https://bsky.app/hashtag/rust');
    expect(link.target).toBe('_blank');
  });

  it('leaves a Bluesky hashtag alone', async () => {
    const fixture = TestBed.createComponent(MentionHostComponent);
    fixture.componentInstance.html = '<a href="https://bsky.app/hashtag/rust">#rust</a>';
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    const link = (fixture.nativeElement as HTMLElement).querySelector('a')!;
    expect(link.getAttribute('href')).toBe('https://bsky.app/hashtag/rust');
  });

  describe('rendering without a frontend sanitizer (the backend sanitizer is the barrier)', () => {
    async function renderedBody(html: string): Promise<HTMLElement> {
      const fixture = TestBed.createComponent(HostComponent);
      fixture.componentInstance.html.set(html);
      fixture.detectChanges();
      await fixture.whenStable();
      await Promise.resolve();
      return fixture.nativeElement.querySelector('.content') as HTMLElement;
    }

    it("keeps an image's data-srcset and loading, which Angular's sanitizer stripped", async () => {
      const body = await renderedBody(
        '<p><img src="https://x.test/a.jpg" data-srcset="https://x.test/a-1600.jpg 1600w" ' +
          'loading="lazy" alt=""></p>',
      );

      const image = body.querySelector('img')!;
      expect(image.getAttribute('data-srcset')).toBe('https://x.test/a-1600.jpg 1600w');
      expect(image.getAttribute('loading')).toBe('lazy');
      expect(image.getAttribute('src')).toBe('https://x.test/a.jpg');
      expect(image.hasAttribute('srcset')).toBe(false);
    });

    it('strips nothing itself: an event handler the backend let through would render', async () => {
      const body = await renderedBody('<p onclick="void 0">x</p>');

      expect(body.querySelector('p')?.getAttribute('onclick')).toBe('void 0');
    });
  });

  it("times the body audio's Listen row from its <time> markup", async () => {
    const fixture = TestBed.createComponent(BodyAudioHostComponent);
    fixture.detectChanges();
    await fixture.whenStable();
    await Promise.resolve();

    const row = (fixture.nativeElement as HTMLElement).querySelector('app-listen-row');
    expect(row?.querySelector('.listen-duration')?.textContent).toBe('47:51');
  });
});
