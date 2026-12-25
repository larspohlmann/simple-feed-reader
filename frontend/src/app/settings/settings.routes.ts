import { Routes } from '@angular/router';
import { adminGuard } from '../core/auth/admin.guard';
import { sectionLabelKey } from './settings-sections';

/** Children of /settings. Every section is lazy; the admin pair repeats the
 *  adminGuard because the parent authGuard only proves a session, not a role. */
export const SETTINGS_ROUTES: Routes = [
  {
    path: '',
    loadComponent: () =>
      import('./settings-shell.component').then((module) => module.SettingsShellComponent),
    children: [
      {
        path: '',
        loadComponent: () =>
          import('./settings-hub.component').then((module) => module.SettingsHubComponent),
      },
      {
        path: 'organise',
        title: sectionLabelKey('organise'),
        loadComponent: () =>
          import('./organise/organise-section.component').then(
            (module) => module.OrganiseSectionComponent,
          ),
      },
      // #714: Organise replaced the Tags page. The old path stays as a forward
      // for stale bookmarks -- no section entry, no title, it is not a page.
      { path: 'tags', redirectTo: 'organise', pathMatch: 'full' },
      {
        path: 'visibility',
        title: sectionLabelKey('visibility'),
        loadComponent: () =>
          import('./visibility/visibility-section.component').then(
            (module) => module.VisibilitySectionComponent,
          ),
      },
      {
        path: 'rules',
        title: sectionLabelKey('rules'),
        loadComponent: () =>
          import('./rules/rules-section.component').then((module) => module.RulesSectionComponent),
      },
      {
        path: 'rules/muted',
        title: 'settings.rules.mutedTitle',
        loadComponent: () =>
          import('./rules/muted-posts.component').then((module) => module.MutedPostsComponent),
      },
      {
        path: 'rules/muted/:ruleId',
        title: 'settings.rules.mutedTitle',
        loadComponent: () =>
          import('./rules/muted-posts.component').then((module) => module.MutedPostsComponent),
      },
      { path: 'muted-terms', redirectTo: 'rules', pathMatch: 'full' },
      { path: 'muted-terms/hidden', redirectTo: 'rules/muted', pathMatch: 'full' },
      { path: 'muted-terms/hidden/:termId', redirectTo: 'rules/muted/:termId', pathMatch: 'full' },
      {
        path: 'feed-directory',
        title: sectionLabelKey('feed-directory'),
        loadComponent: () =>
          import('./feed-directory/feed-directory-section.component').then(
            (module) => module.FeedDirectorySectionComponent,
          ),
      },
      {
        path: 'import',
        title: sectionLabelKey('import'),
        loadComponent: () =>
          import('./import/import-section.component').then(
            (module) => module.ImportSectionComponent,
          ),
      },
      {
        path: 'epub-exports',
        title: sectionLabelKey('epub-exports'),
        loadComponent: () =>
          import('./epub-exports/epub-exports-section.component').then(
            (module) => module.EpubExportsSectionComponent,
          ),
      },
      {
        path: 'send-to-reader',
        title: sectionLabelKey('send-to-reader'),
        loadComponent: () =>
          import('./send-to-reader/send-to-reader-section.component').then(
            (module) => module.SendToReaderSectionComponent,
          ),
      },
      { path: 'bookmarklet', redirectTo: 'send-to-reader', pathMatch: 'full' },
      {
        path: 'preferences',
        title: sectionLabelKey('preferences'),
        loadComponent: () =>
          import('./preferences/preferences-section.component').then(
            (module) => module.PreferencesSectionComponent,
          ),
      },
      {
        path: 'appearance',
        title: sectionLabelKey('appearance'),
        loadComponent: () =>
          import('./appearance/appearance-section.component').then(
            (module) => module.AppearanceSectionComponent,
          ),
      },
      {
        path: 'offline',
        title: sectionLabelKey('offline'),
        loadComponent: () =>
          import('./offline/offline-section.component').then(
            (module) => module.OfflineSectionComponent,
          ),
      },
      {
        path: 'email-digest',
        title: sectionLabelKey('email-digest'),
        loadComponent: () =>
          import('./email-digest/email-digest-section.component').then(
            (module) => module.EmailDigestSectionComponent,
          ),
      },
      { path: 'email', redirectTo: 'email-digest', pathMatch: 'full' },
      { path: 'saved-searches', redirectTo: 'email-digest', pathMatch: 'full' },
      {
        path: 'account',
        title: sectionLabelKey('account'),
        loadComponent: () =>
          import('./account/account-section.component').then(
            (module) => module.AccountSectionComponent,
          ),
      },
      {
        path: 'summaries',
        title: sectionLabelKey('summaries'),
        loadComponent: () =>
          import('./article-summaries/article-summaries-section.component').then(
            (module) => module.ArticleSummariesSectionComponent,
          ),
      },
      {
        path: 'trending',
        title: sectionLabelKey('trending'),
        loadComponent: () =>
          import('./trending/trending-section.component').then(
            (module) => module.TrendingSectionComponent,
          ),
      },
      {
        path: 'your-stream',
        title: sectionLabelKey('your-stream'),
        loadComponent: () =>
          import('./your-stream/your-stream-section.component').then(
            (module) => module.YourStreamSectionComponent,
          ),
      },
      {
        path: 'for-you',
        title: sectionLabelKey('for-you'),
        loadComponent: () =>
          import('./for-you/for-you-section.component').then(
            (module) => module.ForYouSectionComponent,
          ),
      },
      {
        path: 'ai',
        title: sectionLabelKey('ai'),
        loadComponent: () =>
          import('./ai/ai-section.component').then((module) => module.AiSectionComponent),
      },
      { path: 'profile', redirectTo: 'for-you', pathMatch: 'full' },
      {
        path: 'social',
        title: sectionLabelKey('social'),
        loadComponent: () =>
          import('./social/social-section.component').then(
            (module) => module.SocialSectionComponent,
          ),
      },
      {
        path: 'sharing',
        title: sectionLabelKey('sharing'),
        loadComponent: () =>
          import('./sharing/sharing-section.component').then(
            (module) => module.SharingSectionComponent,
          ),
      },
      {
        path: 'statistics',
        title: sectionLabelKey('statistics'),
        loadComponent: () =>
          import('./statistics/statistics-section.component').then(
            (module) => module.StatisticsSectionComponent,
          ),
      },
      {
        path: 'credits',
        title: sectionLabelKey('credits'),
        loadComponent: () =>
          import('./credits/credits-section.component').then(
            (module) => module.CreditsSectionComponent,
          ),
      },
      { path: 'about', redirectTo: 'statistics', pathMatch: 'full' },
      {
        path: 'admin/users',
        title: sectionLabelKey('admin/users'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('../admin/users/admin-users.component').then(
            (module) => module.AdminUsersComponent,
          ),
      },
      {
        path: 'admin/users/:id',
        title: 'admin.detail.title',
        canActivate: [adminGuard],
        loadComponent: () =>
          import('../admin/users/admin-user-detail.component').then(
            (module) => module.AdminUserDetailComponent,
          ),
      },
      {
        path: 'admin/catalog',
        title: sectionLabelKey('admin/catalog'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('../admin/catalog/admin-catalog.component').then(
            (module) => module.AdminCatalogComponent,
          ),
      },
      {
        path: 'admin/settings',
        title: sectionLabelKey('admin/settings'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('./admin/admin-settings/admin-settings.component').then(
            (module) => module.AdminSettingsComponent,
          ),
      },
      {
        path: 'admin/retention',
        title: sectionLabelKey('admin/retention'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('./admin/retention/retention-section.component').then(
            (module) => module.RetentionSectionComponent,
          ),
      },
      {
        path: 'admin/proxy',
        title: sectionLabelKey('admin/proxy'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('./admin/proxy/proxy-section.component').then(
            (module) => module.ProxySectionComponent,
          ),
      },
      {
        path: 'admin/grafana',
        title: sectionLabelKey('admin/grafana'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('./admin/grafana/grafana-section.component').then(
            (module) => module.GrafanaSectionComponent,
          ),
      },
      {
        path: 'admin/tasks',
        title: sectionLabelKey('admin/tasks'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('./admin/tasks/tasks-section.component').then(
            (module) => module.TasksSectionComponent,
          ),
      },
      { path: 'admin/queues', redirectTo: 'admin/tasks', pathMatch: 'full' },
      {
        path: 'admin/mail',
        title: sectionLabelKey('admin/mail'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('./admin/mail/mail-section.component').then(
            (module) => module.MailSectionComponent,
          ),
      },
      {
        path: 'admin/about',
        title: sectionLabelKey('admin/about'),
        canActivate: [adminGuard],
        loadComponent: () =>
          import('./admin/about/about-section.component').then(
            (module) => module.AboutSectionComponent,
          ),
      },
    ],
  },
];
