<?php

declare(strict_types=1);

namespace App\Tests\Service\Operations\SelfUpdate\Model;

use App\Service\Operations\SelfUpdate\Model\RedisDecision;
use App\Service\Operations\SelfUpdate\Model\UpdateRequestKind;
use App\Service\Operations\SelfUpdate\Model\UpdateRequestModel;
use PHPUnit\Framework\TestCase;

final class UpdateRequestModelTest extends TestCase
{
    public function testAnUpdateWithoutADecisionCarriesTheKindAndNoRedisKey(): void
    {
        $model = new UpdateRequestModel(
            'abc',
            'boss@example.com',
            new \DateTimeImmutable('2026-10-31T10:00:00+00:00'),
            UpdateRequestKind::Update,
        );

        self::assertSame(
            [
                'id' => 'abc',
                'requestedBy' => 'boss@example.com',
                'requestedAt' => '2026-10-31T10:00:00+00:00',
                'kind' => 'update',
            ],
            json_decode($model->toStateFileJson(), true),
        );
    }

    public function testAConfigurationCarriesTheKindAndTheDecision(): void
    {
        $model = new UpdateRequestModel(
            'abc',
            'boss@example.com',
            new \DateTimeImmutable('2026-10-31T10:00:00+00:00'),
            UpdateRequestKind::Configure,
            RedisDecision::Add,
        );

        $json = json_decode($model->toStateFileJson(), true);

        self::assertIsArray($json);
        self::assertSame('configure', $json['kind']);
        self::assertSame('add', $json['redis']);
    }
}
