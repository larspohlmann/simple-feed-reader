<?php

declare(strict_types=1);

namespace App\Service\Content\LinkCard\LinkArticleReader;

use App\DependencyInjection\ReaderOutputVersionPass;
use App\Entity\User;
use App\Service\Content\LinkCard\Model\OpenedArticleModel;
use App\Service\Content\Reader\Model\ExtractionResultModel;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\Attribute\Target;

#[AsDecorator(decorates: LinkArticleReader::class)]
final readonly class CachedLinkArticleReader implements LinkArticleReaderInterface
{
    public function __construct(
        private LinkArticleReaderInterface $inner,
        #[Target('opened_article.cache')]
        private CacheItemPoolInterface $pool,
        #[Autowire(param: ReaderOutputVersionPass::PARAMETER)]
        private string $readerVersion,
    ) {
    }

    public function extract(User $user, string $url): ExtractionResultModel
    {
        $result = $this->inner->extract($user, $url);
        if ($result->ok) {
            $item = $this->pool->getItem($this->buildKey($user));
            $this->pool->save($item->set(new OpenedArticleModel($url, $result)));
        }

        return $result;
    }

    public function extractRecent(User $user, string $url): ExtractionResultModel
    {
        $stored = $this->pool->getItem($this->buildKey($user))->get();
        if ($stored instanceof OpenedArticleModel && $stored->url === $url) {
            return $stored->result;
        }

        return $this->inner->extractRecent($user, $url);
    }

    private function buildKey(User $user): string
    {
        return 'user.' . $user->requireId() . '.' . hash('xxh128', $this->readerVersion);
    }
}
