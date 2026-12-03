<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Model\Cache;

use Magento\Framework\App\Cache\StateInterface;
use Magento\Framework\App\Cache\Type\FrontendPool;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Cache\FrontendInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Enum\Cache\CacheTagEnum;
use Polkurier\Shipping\Model\Cache\Type;

#[CoversClass(Type::class)]
#[AllowMockObjectsWithoutExpectations]
class TypeTest extends TestCase
{
    private bool $on = true;

    /**
     * @var array<string, array{0: string, 1: string[], 2: int|null}> saved in the type's frontend, by key
     */
    private array $typeEntries = [];

    /**
     * @var array<string, array{0: string, 1: string[], 2: int|null}> saved in the general cache, by key
     */
    private array $generalEntries = [];

    /**
     * @var string[][] the tags the general cache was cleaned by
     */
    private array $generalCleaned = [];

    public function testSwitchedOnItKeepsEntriesInItsOwnFrontendAsLongAsAsked(): void
    {
        $type = $this->createType();

        $type->save('token', 'map_token', [CacheTagEnum::MapToken->value], 10800);

        self::assertSame('token', $type->load('map_token'));
        self::assertSame(['POLKURIER_MAP_TOKEN', 'POLKURIER'], $this->typeEntries['map_token'][1] ?? null);
        self::assertSame(10800, $this->typeEntries['map_token'][2] ?? null);
        self::assertSame([], $this->generalEntries);
    }

    public function testSwitchedOffItStillKeepsEntriesForAMinuteApartFromThoseKeptWhileOn(): void
    {
        $type = $this->createType();
        $type->save('old token', 'map_token', [CacheTagEnum::MapToken->value], 10800);
        $this->on = false;

        self::assertFalse($type->load('map_token'), 'Nothing kept while it was on is served.');

        $type->save('token', 'map_token', [CacheTagEnum::MapToken->value], 10800);
        $type->saveFailure('carriers', 'Timed out', CacheTagEnum::Carriers);

        self::assertSame('token', $type->load('map_token'));
        self::assertSame('Timed out', $type->loadFailure('carriers'));
        self::assertSame(
            [60, 60],
            \array_column($this->generalEntries, 2),
            'A minute at most, failures included.',
        );
    }

    public function testSwitchedOffAnyCleaningRemovesWhatWasKeptMeanwhile(): void
    {
        $this->on = false;
        $type = $this->createType();
        $type->save('token', 'map_token', [CacheTagEnum::MapToken->value], 10800);

        $type->cleanTags(CacheTagEnum::Carriers);
        $type->remove('map_token');

        self::assertSame([['POLKURIER_OFF']], $this->generalCleaned);
        self::assertFalse($type->load('map_token'));
    }

    private function createType(): Type
    {
        $frontend = $this->createStub(FrontendInterface::class);
        $frontend->method('save')->willReturnCallback(
            function (string $data, string $key, array $tags = [], ?int $lifeTime = null): bool {
                $this->typeEntries[$key] = [$data, $tags, $lifeTime];

                return true;
            },
        );
        $frontend->method('load')
            ->willReturnCallback(fn(string $key): string|false => $this->typeEntries[$key][0] ?? false);
        $pool = $this->createStub(FrontendPool::class);
        $pool->method('get')->willReturn($frontend);
        $state = $this->createStub(StateInterface::class);
        $state->method('isEnabled')->willReturnCallback(fn(string $type): bool => $type === 'polkurier' && $this->on);
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('save')->willReturnCallback(
            function (string $data, string $key, array $tags = [], ?int $lifeTime = null): bool {
                $this->generalEntries[$key] = [$data, $tags, $lifeTime];

                return true;
            },
        );
        $cache->method('load')
            ->willReturnCallback(fn(string $key): string|false => $this->generalEntries[$key][0] ?? false);
        $cache->method('remove')->willReturnCallback(function (string $key): bool {
            unset($this->generalEntries[$key]);

            return true;
        });
        $cache->method('clean')->willReturnCallback(function (array $tags = []): bool {
            $this->generalCleaned[] = $tags;

            return true;
        });

        return new Type($pool, $state, $cache);
    }
}
