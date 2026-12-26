<?php

declare(strict_types=1);

namespace App\Tests\Controller\Attribute;

use App\Controller\Attribute\ListCacheEffect;
use App\Service\Library\ListCache\Model\ListCacheWriteEffect;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Routing\RouterInterface;

final class ListCacheEffectTest extends KernelTestCase
{
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE'];

    private const EXPECTED = [
        'api_entries_mark_read_batch' => ListCacheWriteEffect::ReadState,
        'api_entries_for_you_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_search_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_saved_searches_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_saved_search_one_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_labeled_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_labeled_one_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_trending_story_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_your_stream_mark_read' => ListCacheWriteEffect::RecordedByService,
        'api_entries_state' => ListCacheWriteEffect::RecordedByService,
        'api_reader_save' => ListCacheWriteEffect::RecordedByService,
        'api_entries_like' => ListCacheWriteEffect::RecordedByService,
        'api_entries_unlike' => ListCacheWriteEffect::RecordedByService,
        'api_entries_vote' => ListCacheWriteEffect::RecordedByService,
        'api_entries_repost' => ListCacheWriteEffect::RecordedByService,
        'api_entries_social_quote' => ListCacheWriteEffect::RecordedByService,
        'api_entry_labels_attach' => ListCacheWriteEffect::RecordedByService,
        'api_entry_labels_detach' => ListCacheWriteEffect::RecordedByService,
        'api_labels_delete' => ListCacheWriteEffect::RecordedByService,
        'api_me_update_preferences' => ListCacheWriteEffect::RecordedByService,
        'api_entries_mark_read' => ListCacheWriteEffect::ReaderWide,
        'api_entries_delete_post' => ListCacheWriteEffect::ReaderWide,
        'api_rules_create' => ListCacheWriteEffect::ReaderWide,
        'api_rules_change' => ListCacheWriteEffect::ReaderWide,
        'api_rules_delete' => ListCacheWriteEffect::ReaderWide,
        'api_exclude_network' => ListCacheWriteEffect::ReaderWide,
        'api_include_network' => ListCacheWriteEffect::ReaderWide,
        'api_onboarding_subscribe' => ListCacheWriteEffect::ReaderWide,
        'api_opml_import' => ListCacheWriteEffect::ReaderWide,
        'api_me_social_accounts_import' => ListCacheWriteEffect::ReaderWide,
        'api_me_social_accounts_connect_bluesky' => ListCacheWriteEffect::ReaderWide,
        'api_me_social_accounts_connect_mastodon' => ListCacheWriteEffect::ReaderWide,
        'api_me_social_accounts_connect_lemmy' => ListCacheWriteEffect::ReaderWide,
        'api_me_social_accounts_disconnect' => ListCacheWriteEffect::ReaderWide,
        'api_account_restore_start' => ListCacheWriteEffect::ReaderWide,
        'api_account_restore_entries' => ListCacheWriteEffect::ReaderWide,
        'api_subscriptions_create' => ListCacheWriteEffect::ReaderWide,
        'api_subscriptions_update' => ListCacheWriteEffect::ReaderWide,
        'api_subscriptions_move' => ListCacheWriteEffect::ReaderWide,
        'api_subscriptions_bulk_update' => ListCacheWriteEffect::ReaderWide,
        'api_subscriptions_bulk_unsubscribe' => ListCacheWriteEffect::ReaderWide,
        'api_subscriptions_delete' => ListCacheWriteEffect::ReaderWide,
        'api_subscriptions_search_query' => ListCacheWriteEffect::ReaderWide,
        'api_tags_update' => ListCacheWriteEffect::ReaderWide,
        'api_tags_delete' => ListCacheWriteEffect::ReaderWide,
        'api_refresh' => ListCacheWriteEffect::Refresh,
    ];

    public function testEveryUnsafeApiRouteDeclaresExactlyOneListCacheEffect(): void
    {
        $unsafeRoutes = $this->collectUnsafeApiRoutes();
        $withoutExactlyOne = [];
        foreach ($unsafeRoutes as $name => $method) {
            if (1 !== count($method->getAttributes(ListCacheEffect::class))) {
                $withoutExactlyOne[] = $name;
            }
        }

        self::assertArrayHasKey('api_entries_mark_read_batch', $unsafeRoutes);
        self::assertNotSame([], $unsafeRoutes);
        self::assertSame([], $withoutExactlyOne);
    }

    public function testTheDeclaredEffectsMatchTheClassification(): void
    {
        foreach ($this->collectUnsafeApiRoutes() as $name => $method) {
            self::assertSame(self::EXPECTED[$name] ?? ListCacheWriteEffect::None, $this->readEffect($method), $name);
        }
        self::assertSame([], array_diff(array_keys(self::EXPECTED), array_keys($this->collectUnsafeApiRoutes())));
    }

    /**
     * @return array<string, \ReflectionMethod>
     */
    private function collectUnsafeApiRoutes(): array
    {
        self::bootKernel();
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);

        $routes = [];
        foreach ($router->getRouteCollection() as $name => $route) {
            if (!str_starts_with($route->getPath(), '/api/') || !$this->isUnsafe($route->getMethods())) {
                continue;
            }
            $controller = $route->getDefault('_controller');
            self::assertIsString($controller, $name);
            $routes[$name] = $this->resolveAction($controller);
        }

        return $routes;
    }

    /**
     * @param array<string> $methods
     */
    private function isUnsafe(array $methods): bool
    {
        return [] === $methods || [] !== array_diff($methods, self::SAFE_METHODS);
    }

    private function resolveAction(string $controller): \ReflectionMethod
    {
        if (!str_contains($controller, '::')) {
            return new \ReflectionMethod($controller, '__invoke');
        }
        [$class, $method] = explode('::', $controller, 2);

        return new \ReflectionMethod($class, $method);
    }

    private function readEffect(\ReflectionMethod $method): ?ListCacheWriteEffect
    {
        $attributes = $method->getAttributes(ListCacheEffect::class);

        return [] === $attributes ? null : $attributes[0]->newInstance()->effect;
    }
}
