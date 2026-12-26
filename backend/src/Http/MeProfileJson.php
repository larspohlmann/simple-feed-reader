<?php

declare(strict_types=1);

namespace App\Http;

use App\Entity\User;
use App\Repository\CatalogFeedRepository;
use App\Service\Identity\Account\AccountSettings;
use App\Service\Operations\Settings\PublicBaseUrl\PublicBaseUrlInterface;
use App\Service\Outbound\Mail\MailCapability;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** MeJson::profile plus the parts that need a service: mail, timezone, public address, AI and catalog. */
final readonly class MeProfileJson
{
    public function __construct(
        private MailCapability $mail,
        private AccountSettings $accountSettings,
        private ActiveAiJson $activeAi,
        private CatalogFeedRepository $catalogFeeds,
        #[Autowire('%env(string:APP_TIMEZONE)%')]
        private string $instanceTimezone,
        private PublicBaseUrlInterface $publicBaseUrl,
    ) {
    }

    /** @return array<string, mixed> */
    public function from(User $user): array
    {
        return [
            ...MeJson::profile($user, $this->mail->isEnabled()),
            'preferences' => MeJson::preferences(
                $this->accountSettings->loadSettings($user),
                null !== $user->getPasskeyOfferAnsweredAt(),
                $this->instanceTimezone,
                $this->publicBaseUrl->get(),
            ),
            'ai' => $this->activeAi->from($user),
            'catalog' => ['hasEntries' => $this->catalogFeeds->hasPickableFeed()],
        ];
    }
}
