import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { aLinkCard } from '../../../testing/entry-testing';
import { provideConnectivityForTest } from '../../../testing/connectivity-testing';
import { provideSocialAccounts } from '../../../testing/social-accounts-testing';
import { FitTitleDirective } from '../../shared/fit-title/fit-title.directive';
import { LinkCardDto } from './link-card';
import { LinkCoverComponent } from './link-cover.component';

function mountFixture(over: Partial<LinkCardDto> = {}): ComponentFixture<LinkCoverComponent> {
  TestBed.configureTestingModule({
    providers: [provideConnectivityForTest(), provideSocialAccounts()],
  });
  const fixture = TestBed.createComponent(LinkCoverComponent);
  const card = aLinkCard({
    description: 'What it is about.',
    imageUrl: 'https://news.test/story.jpg',
    ...over,
  });
  fixture.componentRef.setInput('card', card);
  fixture.detectChanges();
  return fixture;
}

const mount = (over: Partial<LinkCardDto> = {}): HTMLElement =>
  mountFixture(over).nativeElement as HTMLElement;

describe('LinkCoverComponent', () => {
  it('fits its headline in two smaller sizes (#3287)', () => {
    const title = mountFixture().debugElement.query(By.css('strong'));
    const fitTitle = title.injector.get(FitTitleDirective);
    expect(fitTitle.appFitTitle()).toBe(2);
    expect(fitTitle.appFitTitleText()).toBe('A shared story');
  });

  it('lays the site, headline and description over the picture', () => {
    const element = mount();

    const parts = [...element.querySelectorAll('.body > *')].map((part) => part.textContent);
    expect(parts).toEqual(['news.test', 'A shared story', 'What it is about.']);
    const image = element.querySelector('img')!;
    expect(image.getAttribute('src')).toBe('https://news.test/story.jpg');
    expect(image.getAttribute('loading')).toBe('lazy');
    expect(image.getAttribute('referrerpolicy')).toBe('no-referrer');
  });

  it('leaves out a description the card does not have', () => {
    expect(mount({ description: null }).querySelector('.description')).toBeNull();
  });

  it('is one link to the shared page, in a new tab', () => {
    const link = mount().querySelector('a')!;

    expect(link.href).toBe('https://news.test/story');
    expect(link.target).toBe('_blank');
    expect(link.rel).toBe('noopener noreferrer');
  });
});
