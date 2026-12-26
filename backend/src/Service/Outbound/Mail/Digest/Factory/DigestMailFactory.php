<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Factory;

use App\Entity\DigestSettings;
use App\Enum\DigestFormat;
use App\Service\Outbound\Mail\Digest\DigestBrandLogo;
use App\Service\Outbound\Mail\Digest\DigestHtmlRenderer;
use App\Service\Outbound\Mail\Digest\DigestImagePreparer\DigestImagePreparerInterface;
use App\Service\Outbound\Mail\Digest\DigestLinkBuilder;
use App\Service\Outbound\Mail\Digest\DigestTextRenderer;
use App\Service\Outbound\Mail\Digest\Model\DigestModel;
use App\Service\Outbound\Mail\MailSendingSettings\MailSendingSettingsInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * Builds the digest Email from a DigestModel, honouring the recipient's digest format: `text` sends the plain body
 * only; `html` adds the airy HTML body plus the images it carries, keeping text as the alternative fallback.
 */
final readonly class DigestMailFactory
{
    public function __construct(
        private DigestImagePreparerInterface $preparer,
        private DigestTextRenderer $textRenderer,
        private DigestHtmlRenderer $htmlRenderer,
        private DigestLinkBuilder $links,
        private DigestBrandLogo $brandLogo,
        private MailSendingSettingsInterface $mailSettings,
    ) {
    }

    public function build(DigestSettings $settings, DigestModel $model): Email
    {
        $user = $settings->getUser();
        $locale = $user->getLocale();
        $text = $this->textRenderer->render($model, $locale);

        $identity = $this->mailSettings->identity();
        $email = new Email()
            ->from(new Address($identity->address, $identity->name))
            ->to($user->getEmail())
            ->subject($text->subject)
            ->text($text->body);

        $email->getHeaders()->addTextHeader('List-Unsubscribe', '<' . $this->links->settingsUrl() . '>');

        if ($settings->getFormat() === DigestFormat::Text) {
            return $email;
        }

        return $this->addHtml($email, $settings, $model);
    }

    private function addHtml(Email $email, DigestSettings $settings, DigestModel $model): Email
    {
        $images = $this->preparer->prepareImages($model, $settings);
        $locale = $settings->getUser()->getLocale();

        $email->html($this->htmlRenderer->render($model, $images, $locale));
        foreach ($images->images as $image) {
            $email->embed($image->bytes, $image->cid, $image->contentType);
        }
        $email->embed($this->brandLogo->bytes(), DigestHtmlRenderer::LOGO_CID, $this->brandLogo->contentType());

        return $email;
    }
}
