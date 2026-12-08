<?php

declare(strict_types=1);

namespace App\Tests\Controller\Api;

use App\Entity\InstanceSettingsUpdate;
use App\Entity\SavedSearch;
use App\Enum\DebugAudience;
use App\Service\Operations\Settings\InstanceSettings;
use App\Tests\Support\ApiTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

final class SearchListSourceHeadersTest extends ApiTestCase
{
    private const array DEBUG_HEADERS = ['X-List-Source', 'X-List-Built-At', 'X-List-Written-At', 'Server-Timing'];

    public function testACoveredAccountSeesWhereEverySearchListCameFrom(): void
    {
        $client = self::createClient();
        $urls = $this->signInAndBuildUrls($client, 'covered-search@example.com', DebugAudience::Everyone);

        foreach ($urls as $url) {
            $client->request('GET', $url);

            self::assertResponseIsSuccessful();
            $headers = $client->getResponse()->headers;
            self::assertSame('database-uncached', $headers->get('X-List-Source'), $url);
            self::assertMatchesRegularExpression('/^app;dur=\d+$/', (string) $headers->get('Server-Timing'), $url);
            self::assertFalse($headers->has('X-List-Written-At'), $url);
        }
    }

    public function testAnUncoveredAccountSeesNoDebugHeadersOnAnySearchList(): void
    {
        $client = self::createClient();
        $urls = $this->signInAndBuildUrls($client, 'uncovered-search@example.com', DebugAudience::Admins);

        foreach ($urls as $url) {
            $client->request('GET', $url);

            self::assertResponseIsSuccessful();
            foreach (self::DEBUG_HEADERS as $header) {
                self::assertFalse($client->getResponse()->headers->has($header), $header . ' on ' . $url);
            }
        }
    }

    /** @return list<string> */
    private function signInAndBuildUrls(KernelBrowser $client, string $email, DebugAudience $audience): array
    {
        $user = $this->signIn($client, $email);
        $search = new SavedSearch($user, 'climate', false);
        $this->entityManager()->persist($search);
        $this->entityManager()->flush();
        $settings = self::getContainer()->get(InstanceSettings::class);
        self::assertInstanceOf(InstanceSettings::class, $settings);
        $settings->update(new InstanceSettingsUpdate(true, true, null, null, null, debugAudience: $audience));

        return [
            '/api/entries/search?q=climate',
            '/api/entries/saved-searches',
            '/api/entries/saved-searches/' . $search->requireId(),
            '/api/entries/your-stream',
        ];
    }
}
