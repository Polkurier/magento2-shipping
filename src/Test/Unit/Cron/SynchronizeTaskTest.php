<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Cron;

use Magento\Framework\Exception\LocalizedException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Cron\SynchronizeTask;
use Polkurier\Shipping\Logger\Logger;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Shipping\Model\Sync\SettingsSynchronizer;
use Polkurier\Shipping\Model\Sync\SyncReport;

#[CoversClass(SynchronizeTask::class)]
class SynchronizeTaskTest extends TestCase
{
    /** @var array<int, array{string, string, array<string, mixed>}> */
    private array $logged = [];

    public function testAFailureLoggedWhereItHappenedIsNotLoggedAgain(): void
    {
        $settingsSynchronizer = $this->createStub(SettingsSynchronizer::class);
        $settingsSynchronizer->method('synchronize')->willReturn(new SyncReport([], ['Addresses: refused.']));
        $this->createTask($settingsSynchronizer)->execute();

        self::assertSame([], $this->logged);
    }

    public function testAnyOtherFailureIsLoggedWithItsException(): void
    {
        $failure = new LocalizedException(__('A synchronization with Polkurier is already running.'));
        $this->runFailing($failure);

        self::assertCount(1, $this->collectWarnings());
        self::assertSame($failure, $this->collectWarnings()[0][2]['exception']);
    }

    private function runFailing(\Throwable $failure): void
    {
        $settingsSynchronizer = $this->createStub(SettingsSynchronizer::class);
        $settingsSynchronizer->method('synchronize')->willThrowException($failure);
        $this->createTask($settingsSynchronizer)->execute();
    }

    private function createTask(SettingsSynchronizer $settingsSynchronizer): SynchronizeTask
    {
        $config = $this->createStub(ConfigProvider::class);
        $config->method('isSyncEnabled')->willReturn(true);
        $config->method('hasCredentials')->willReturn(true);
        $logger = $this->createStub(Logger::class);
        foreach (['info', 'warning'] as $level) {
            $logger->method($level)
                ->willReturnCallback(function (string|\Stringable $message, array $context = []) use ($level): void {
                    $this->logged[] = [$level, (string)$message, $context];
                });
        }

        return new SynchronizeTask($settingsSynchronizer, $config, $logger);
    }

    /**
     * @return array<int, array{string, string, array<string, mixed>}>
     */
    private function collectWarnings(): array
    {
        return \array_values(\array_filter($this->logged, static fn(array $entry): bool => $entry[0] === 'warning'));
    }
}
