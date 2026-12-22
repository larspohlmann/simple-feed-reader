<?php

declare(strict_types=1);

namespace App\Service\Outbound\Fetch\Pass;

use Symfony\Component\Mime\Part\Multipart\FormDataPart;

/** A multipart body read from its files while it uploads; a file-backed part is opened anew for every attempt. */
final readonly class StreamedBody
{
    private function __construct(private FormDataPart $form)
    {
    }

    public static function fromForm(FormDataPart $form): self
    {
        return new self($form);
    }

    public function contentLength(): int
    {
        $contentLength = 0;
        foreach ($this->openBody() as $chunk) {
            $contentLength += \strlen($chunk);
        }

        return $contentLength;
    }

    /** @return iterable<string> */
    public function openBody(): iterable
    {
        foreach ($this->form->bodyToIterable() as $chunk) {
            yield \is_string($chunk) ? $chunk : throw new \LogicException('A form part yields only strings.');
        }
    }
}
