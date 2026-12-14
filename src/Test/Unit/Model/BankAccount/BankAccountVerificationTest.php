<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Model\BankAccount;

use Magento\Framework\Serialize\Serializer\Json;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use Polkurier\Shipping\Api\Data\BankAccountInterface;
use Polkurier\Shipping\Model\BankAccount\BankAccountMapper;
use Polkurier\Shipping\Model\BankAccount\OwnershipStatementProvider;
use Polkurier\Shipping\Model\BankAccount\VerificationStates;
use Polkurier\Shipping\Model\Config\ConfigProvider;
use Polkurier\Shipping\Model\Sdk\AccountCache;
use Polkurier\Shipping\Test\Unit\Support\MemoryPolkurierCache;
use Polkurier\Shipping\Test\Unit\Support\SdkTestCase;
use Polkurier\Webservice\Testing\RecordingClient;

#[CoversClass(OwnershipStatementProvider::class)]
#[CoversClass(VerificationStates::class)]
#[CoversClass(BankAccountMapper::class)]
#[AllowMockObjectsWithoutExpectations]
class BankAccountVerificationTest extends SdkTestCase
{
    private const string STATEMENT = 'Oświadczam, że jestem posiadaczem rachunku.';

    private MemoryPolkurierCache $cache;

    public function testTheDeclarationIsTakenAsPolkurierWordsIt(): void
    {
        $http = new RecordingClient(self::encodeSuccess([
            'features' => ['bank_account_verification' => false],
            'bank_accounts' => ['ownership_statement' => self::STATEMENT, 'ownership_statement_version' => 2],
        ]));
        $provider = new OwnershipStatementProvider($this->createClientPool($http), $this->createAccountCache());

        $statement = $provider->findStatement();
        $provider->findStatement();

        self::assertNotNull($statement, 'Taken whether or not Polkurier currently requires it.');
        self::assertSame(self::STATEMENT, $statement->text);
        self::assertSame(2, $statement->version);
        self::assertSame(1, $http->countRequests(), 'Cached.');
    }

    public function testAServiceThatPublishesNoDeclarationTakesNone(): void
    {
        $http = new RecordingClient(self::encodeSuccess(['features' => []]));

        $provider = new OwnershipStatementProvider($this->createClientPool($http), $this->createAccountCache());

        self::assertNull($provider->findStatement());
    }

    public function testWithoutAnAnswerThereIsNoDeclarationAndNothingIsCached(): void
    {
        $http = new RecordingClient((string)\json_encode(['status' => 'error', 'response' => 'Błąd']));

        $provider = new OwnershipStatementProvider($this->createClientPool($http), $this->createAccountCache());

        self::assertNull($provider->findStatement());
        self::assertSame([], $this->cache->entries);
    }

    public function testEachNumberHasTheStatePolkurierReports(): void
    {
        $http = new RecordingClient(self::encodeSuccess([
            self::createAccountEntry('b1', '61109010140000071219812874', true),
            self::createAccountEntry('b2', '11222233334444555566667777', false),
            self::createAccountEntry('b3', '22333344445555666677778888', null),
        ]));
        $states = new VerificationStates($this->createClientPool($http), $this->createAccountCache());

        self::assertTrue($states->findVerified('PL61 1090 1014 0000 0712 1981 2874'), 'Written any way.');
        self::assertFalse($states->findVerified('11-2222-3333-4444-5555-6666-7777'));
        self::assertNull($states->findVerified('22333344445555666677778888'), 'Not reported: unknown.');
        self::assertNull($states->findVerified('99999999999999999999999999'), 'Not listed: unknown.');
        self::assertSame(1, $http->countRequests(), 'Cached.');

        $states->forget();
        $states->findVerified('61109010140000071219812874');
        self::assertSame(2, $http->countRequests(), 'Asked again once forgotten.');
    }

    public function testAnUnverifiedAccountIsMarkedAmongTheChoices(): void
    {
        $http = new RecordingClient(self::encodeSuccess([
            self::createAccountEntry('b1', '61109010140000071219812874', true),
            self::createAccountEntry('b2', '11222233334444555566667777', false),
        ]));
        $states = new VerificationStates($this->createClientPool($http), $this->createAccountCache());

        self::assertSame(
            'Main — 61109010140000071219812874',
            $states->buildLabel($this->createAccount('Main', '61109010140000071219812874')),
        );
        self::assertSame(
            'Other — 11222233334444555566667777 (not verified)',
            $states->buildLabel($this->createAccount('Other', '11222233334444555566667777')),
        );
    }

    public function testWithoutAnAnswerNoStateIsKnown(): void
    {
        $http = new RecordingClient((string)\json_encode(['status' => 'error', 'response' => 'Błąd']));
        $states = new VerificationStates($this->createClientPool($http), $this->createAccountCache());

        self::assertNull($states->findVerified('61109010140000071219812874'));
        self::assertSame([], $this->cache->entries);
    }

    public function testANumberIsMaskedToItsEnds(): void
    {
        self::assertSame('61 1090 … 2874', BankAccountMapper::maskNumber('PL61 1090 1014 0000 0712 1981 2874'));
        self::assertSame('61 1090 … 2874', BankAccountMapper::maskNumber('61-1090-1014-0000-0712-1981-2874'));
        self::assertSame('…2874', BankAccountMapper::maskNumber('12874'), 'Too short to show more.');
    }

    protected function setUp(): void
    {
        $this->cache = new MemoryPolkurierCache();
    }

    private function createAccountCache(): AccountCache
    {
        $config = $this->createStub(ConfigProvider::class);
        $config->method('getLogin')->willReturn('12345');

        return new AccountCache($this->cache, new Json(), $config);
    }

    /**
     * @return array<string, mixed> a bank account as get_bank_accounts lists it; without "verified" when null
     */
    private static function createAccountEntry(string $id, string $number, ?bool $verified): array
    {
        $entry = ['id' => $id, 'name' => 'Account ' . $id, 'number' => $number, 'default' => false];

        return $verified !== null ? $entry + ['verified' => $verified] : $entry;
    }

    private function createAccount(string $name, string $number): BankAccountInterface
    {
        $account = $this->createStub(BankAccountInterface::class);
        $account->method('getName')->willReturn($name);
        $account->method('getNumber')->willReturn($number);

        return $account;
    }
}
