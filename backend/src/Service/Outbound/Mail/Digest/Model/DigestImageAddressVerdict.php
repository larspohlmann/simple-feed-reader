<?php

declare(strict_types=1);

namespace App\Service\Outbound\Mail\Digest\Model;

enum DigestImageAddressVerdict: string
{
    case Works = 'works';
    case NotPublic = 'not_public';
    case NoAnswer = 'no_answer';
    case WrongAnswer = 'wrong_answer';
}
