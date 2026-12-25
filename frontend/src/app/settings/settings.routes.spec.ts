import { Route, Router, provideRouter } from '@angular/router';
import { TestBed } from '@angular/core/testing';
import { hasTranslation } from '../../testing/translation-keys';
import { adminGuard } from '../core/auth/admin.guard';
import { AuthService } from '../core/auth/auth.service';
import { SETTINGS_ROUTES } from './settings.routes';

describe('SETTINGS_ROUTES', () => {
  const sections = SETTINGS_ROUTES[0].children ?? [];

  it('gives every section its own title, so the tab names the section on screen', () => {
    for (const section of sections.filter(isSection)) {
      expect(section.title).toBeDefined();
    }
  });

  it('keeps About to admins', () => {
    const about = SETTINGS_ROUTES[0].children?.find((route) => route.path === 'admin/about');
    expect(about?.canActivate).toEqual([adminGuard]);
  });

  it('opens Credits to every user (#2731)', () => {
    const credits = sections.find((route) => route.path === 'credits');
    expect(credits).toBeDefined();
    expect(credits?.canActivate).toBeUndefined();
  });

  it('leaves the hub to the title of the settings area itself', () => {
    expect(sections.find((route) => route.path === '')?.title).toBeUndefined();
  });

  it('titles sections by a key the dictionary holds', () => {
    for (const section of sections.filter(isSection)) {
      expect(hasTranslation(String(section.title))).toBe(true);
    }
  });

  it('loads the import page, not one of the two sections it composes', async () => {
    const route = sections.find((candidate) => candidate.path === 'import')!;
    const loaded = await (route.loadComponent as () => Promise<unknown>)();

    expect((loaded as { name: string }).name).toBe('ImportSectionComponent');
  });

  it('loads the EPUB exports page on its own path (#3236)', async () => {
    const route = sections.find((candidate) => candidate.path === 'epub-exports');
    const loaded = await (route?.loadComponent as (() => Promise<unknown>) | undefined)?.();

    expect((loaded as { name: string } | undefined)?.name).toBe('EpubExportsSectionComponent');
  });

  it('loads the Send to reader page on its own path', async () => {
    const route = sections.find((candidate) => candidate.path === 'send-to-reader')!;
    const loaded = await (route.loadComponent as () => Promise<unknown>)();

    expect((loaded as { name: string }).name).toBe('SendToReaderSectionComponent');
  });

  it('forwards the retired Bookmarklet path to Send to reader, so an old link still lands', async () => {
    TestBed.configureTestingModule({ providers: [provideRouter(SETTINGS_ROUTES)] });
    const router = TestBed.inject(Router);

    await router.navigateByUrl('/bookmarklet');

    expect(router.url).toBe('/send-to-reader');
  });

  it('loads the Visibility page on its own path', async () => {
    const route = sections.find((candidate) => candidate.path === 'visibility')!;
    const loaded = await (route.loadComponent as () => Promise<unknown>)();

    expect((loaded as { name: string }).name).toBe('VisibilitySectionComponent');
  });

  it('loads the Rules page on its own path', async () => {
    const route = sections.find((candidate) => candidate.path === 'rules')!;
    const loaded = await (route.loadComponent as () => Promise<unknown>)();

    expect((loaded as { name: string }).name).toBe('RulesSectionComponent');
  });

  it('loads the Sharing page on its own path', async () => {
    const route = sections.find((candidate) => candidate.path === 'sharing')!;
    const loaded = await (route.loadComponent as () => Promise<unknown>)();

    expect((loaded as { name: string }).name).toBe('SharingSectionComponent');
  });

  it('loads the Article summaries page on its own path', async () => {
    const route = sections.find((candidate) => candidate.path === 'summaries')!;
    const loaded = await (route.loadComponent as () => Promise<unknown>)();

    expect((loaded as { name: string }).name).toBe('ArticleSummariesSectionComponent');
  });

  it('loads the Email digest page on its own path', async () => {
    const route = sections.find((candidate) => candidate.path === 'email-digest')!;
    const loaded = await (route.loadComponent as () => Promise<unknown>)();

    expect((loaded as { name: string }).name).toBe('EmailDigestSectionComponent');
  });

  it.each(['/email', '/saved-searches'])(
    'forwards the retired %s to Email digest, so an old link still lands (#3233)',
    async (from) => {
      TestBed.configureTestingModule({ providers: [provideRouter(SETTINGS_ROUTES)] });
      const router = TestBed.inject(Router);

      await router.navigateByUrl(from);

      expect(router.url).toBe('/email-digest');
    },
  );

  it('loads the muted posts, of every rule and of one, as pages under Rules', async () => {
    for (const path of ['rules/muted', 'rules/muted/:ruleId']) {
      const route = sections.find((candidate) => candidate.path === path)!;
      const loaded = await (route.loadComponent as () => Promise<unknown>)();

      expect((loaded as { name: string }).name).toBe('MutedPostsComponent');
    }
  });

  it.each([
    ['/muted-terms', '/rules'],
    ['/muted-terms/hidden', '/rules/muted'],
    ['/muted-terms/hidden/4', '/rules/muted/4'],
  ])('forwards the retired %s to %s, so an old bookmark still lands (#3219)', async (from, to) => {
    TestBed.configureTestingModule({ providers: [provideRouter(SETTINGS_ROUTES)] });
    const router = TestBed.inject(Router);

    await router.navigateByUrl(from);

    expect(router.url).toBe(to);
  });

  it('forwards the retired Tags path to Organise, so an old bookmark still lands', async () => {
    TestBed.configureTestingModule({ providers: [provideRouter(SETTINGS_ROUTES)] });
    const router = TestBed.inject(Router);

    await router.navigateByUrl('/tags');

    expect(router.url).toBe('/organise');
  });

  it('forwards the retired Profile path to For you, so an old link still lands', async () => {
    TestBed.configureTestingModule({ providers: [provideRouter(SETTINGS_ROUTES)] });
    const router = TestBed.inject(Router);

    await router.navigateByUrl('/profile');

    expect(router.url).toBe('/for-you');
  });

  it('forwards the retired About path to Statistics, so an old link still lands', async () => {
    TestBed.configureTestingModule({ providers: [provideRouter(SETTINGS_ROUTES)] });
    const router = TestBed.inject(Router);

    await router.navigateByUrl('/about');

    expect(router.url).toBe('/statistics');
  });

  it('redirects admin/queues to admin/tasks', async () => {
    TestBed.configureTestingModule({
      providers: [
        provideRouter(SETTINGS_ROUTES),
        { provide: AuthService, useValue: { user: () => ({}), isAdmin: () => true } },
      ],
    });
    const router = TestBed.inject(Router);

    await router.navigateByUrl('/admin/queues');

    expect(router.url).toBe('/admin/tasks');
  });
});

/** A section owns a path and renders a page. The hub answers on the area's own
 *  path and takes the area's title with it; the retired Tags path is a forward
 *  and renders nothing — neither carries a title of its own. */
function isSection(route: Route): boolean {
  return route.path !== undefined && route.path !== '' && route.redirectTo === undefined;
}
