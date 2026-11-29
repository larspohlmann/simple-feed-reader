<?php

declare(strict_types=1);

namespace App\Service\Social\AuthorHandle\AuthorHandleRule;

use App\Service\Social\AuthorHandle\Model\AuthorHandleModel;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/** How one network names an author from the profile URL its entries carry, keyed by SocialNetwork. */
#[AutoconfigureTag('app.author_handle_rule')]
interface AuthorHandleRuleInterface
{
    /** The handle in lower case; null when the URL is no profile this network can name. */
    public function parseHandle(string $authorUrl): ?AuthorHandleModel;
}
