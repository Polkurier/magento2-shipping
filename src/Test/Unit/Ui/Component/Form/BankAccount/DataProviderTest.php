<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Ui\Component\Form\BankAccount;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Framework\UrlInterface;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Enum\Adminhtml\FormMemoryEnum;
use Polkurier\Shipping\Model\BankAccount\BankAccountHandler;
use Polkurier\Shipping\Model\BankAccount\OwnershipStatementProvider;
use Polkurier\Shipping\Model\BankAccount\Publisher;
use Polkurier\Shipping\Model\BankAccount\VerificationStates;
use Polkurier\Shipping\Ui\Component\Form\BankAccount\DataProvider;
use Polkurier\Webservice\Dto\Response\BankAccount\OwnershipStatementMessage;

#[CoversClass(DataProvider::class)]
#[AllowMockObjectsWithoutExpectations]
class DataProviderTest extends TestCase
{
    private const string STATEMENT = 'Oświadczam, że jestem posiadaczem rachunku.';

    public function testTheDeclarationIsShownAsPolkurierWordsItAndNeverTickedInAdvance(): void
    {
        $provider = $this->createProvider(
            new OwnershipStatementMessage(self::STATEMENT, 3),
            ['number' => '61109010140000071219812874', 'ownership_statement_accepted' => '1'],
            false,
        );

        $field = $provider->getMeta()['general']['children']['ownership_statement_accepted']['arguments']['data'];
        $row = $provider->getData()[''];

        self::assertSame(['visible' => true, 'description' => self::STATEMENT], $field['config']);
        self::assertSame(
            '0',
            $row['ownership_statement_accepted'],
            'A tick remembered from a refused save is dropped.',
        );
        self::assertSame(3, $row['ownership_statement_shown']);
        self::assertSame('Not verified: tick the declaration below and save to verify it.', $row['verification_state']);
    }

    public function testWithoutAPublishedDeclarationNeitherItNorTheStateIsShown(): void
    {
        $provider = $this->createProvider(null, ['number' => '61109010140000071219812874'], null);

        $children = $provider->getMeta()['general']['children'];
        $row = $provider->getData()[''];

        self::assertFalse($children['ownership_statement_accepted']['arguments']['data']['config']['visible']);
        self::assertFalse($children['verification_state']['arguments']['data']['config']['visible']);
        self::assertNull($row['ownership_statement_shown'], 'So a tick posted anyway doesn\'t count.');
    }

    /**
     * @param array<string, mixed> $remembered the form data kept from the last save
     */
    private function createProvider(
        ?OwnershipStatementMessage $statement,
        array $remembered,
        ?bool $verified,
    ): DataProvider
    {
        $dataPersistor = $this->createStub(DataPersistorInterface::class);
        $dataPersistor->method('get')->willReturnMap([[FormMemoryEnum::BankAccount->value, $remembered]]);
        $handler = $this->createStub(BankAccountHandler::class);
        $handler->method('getFormMemory')->willReturn(FormMemoryEnum::BankAccount);
        $statements = $this->createStub(OwnershipStatementProvider::class);
        $statements->method('findStatement')->willReturn($statement);
        $states = $this->createStub(VerificationStates::class);
        $states->method('findVerified')->willReturn($verified);

        return new DataProvider(
            'polkurier_bank_account_form_data_source',
            'entity_id',
            'id',
            $this->createStub(AbstractCollection::class),
            $this->createStub(RequestInterface::class),
            $dataPersistor,
            $handler,
            $this->createStub(UrlInterface::class),
            $this->createStub(Publisher::class),
            $statements,
            $states,
        );
    }
}
