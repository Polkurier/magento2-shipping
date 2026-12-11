<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Test\Unit\Model\BankAccount;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Framework\TestFramework\Unit\Helper\ObjectManager;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Polkurier\Shipping\Api\BankAccountRepositoryInterface;
use Polkurier\Shipping\Api\Data\BankAccountInterface;
use Polkurier\Shipping\Api\Data\SyncableInterface;
use Polkurier\Shipping\Model\BankAccount;
use Polkurier\Shipping\Model\BankAccount\BankAccountHandler;
use Polkurier\Shipping\Model\BankAccount\Publisher;
use Polkurier\Shipping\Model\BankAccountFactory;
use Polkurier\Shipping\Model\ResourceModel\BankAccount as BankAccountResource;
use Polkurier\Shipping\Model\Sdk\ErrorMessageResolver;
use Polkurier\Shipping\Model\Sync\EntityHandlerInterface;
use Polkurier\Shipping\Model\Sync\SettingsSynchronizer;
use Polkurier\Shipping\Model\Sync\SyncLock;
use Polkurier\Shipping\Model\Sync\SyncResultFactory;
use Polkurier\Shipping\Test\Unit\Support\FixedDateTime;
use Polkurier\Shipping\Test\Unit\Support\NewingObjectManager;
use Polkurier\Webservice\Enum\Http\ApiErrorCodeEnum;

#[CoversClass(BankAccountHandler::class)]
#[AllowMockObjectsWithoutExpectations]
class BankAccountHandlerTest extends TestCase
{
    /**
     * @var array<int, array<string, mixed>> the account as saved, each time
     */
    private array $saves = [];

    public function testWithoutAConfirmationTheAccountWaitsInMagento(): void
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->expects(self::never())->method('save');
        $account = $this->createAccount();

        $result = $this->createHandler($publisher)->save($account, [
            'name' => 'Firmowe',
            'account_number' => '78150016471216400597700000',
        ]);

        self::assertSame('Firmowe', $account->getName());
        self::assertSame(SyncableInterface::STATE_UNCONFIRMED, $account->getSyncState());
        self::assertCount(1, $this->saves);
        self::assertSame(1, $result->unconfirmed, 'Waiting for the confirmation, as the save tells.');
    }

    public function testAConfirmedAccountIsSentWithTheConfirmationButNeverKeepsIt(): void
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->expects(self::once())->method('save')->with(self::anything(), 'token-1', '123456', '2342', true);
        $account = $this->createAccount();

        $result = $this->createHandler($publisher)->save($account, [
            'name' => 'Firmowe',
            BankAccountHandler::FIELD_TWO_FACTOR_TOKEN => 'token-1',
            BankAccountHandler::FIELD_TWO_FACTOR_CODE => '123456',
            BankAccountHandler::FIELD_CONFIRMATION_PIN => ' 2342 ',
            BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_ACCEPTED => '1',
            BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_SHOWN => '3',
        ]);

        self::assertSame(1, $result->pushed);
        foreach (BankAccountHandler::CONFIRMATION_FIELDS as $field) {
            self::assertNull($account->getData($field), $field . ' is used once, never stored.');
            self::assertArrayNotHasKey($field, $this->saves[0]);
        }
        self::assertSame(3, $account->getOwnershipStatementVersion(), 'The declaration accepted is recorded.');
    }

    public function testThePinAloneIsNoConfirmation(): void
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->expects(self::never())->method('save');

        $result = $this->createHandler($publisher)->save($this->createAccount(), [
            BankAccountHandler::FIELD_CONFIRMATION_PIN => '2342',
        ]);

        self::assertSame(1, $result->unconfirmed, 'The PIN only unlocks the edit; the code confirms it.');
    }

    public function testOnlyATickOfADeclarationShownCounts(): void
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->expects(self::exactly(2))->method('save')
            ->with(self::anything(), 'token-1', '123456', null, false);
        $account = $this->createAccount();
        $confirmation = [
            BankAccountHandler::FIELD_TWO_FACTOR_TOKEN => 'token-1',
            BankAccountHandler::FIELD_TWO_FACTOR_CODE => '123456',
        ];
        $handler = $this->createHandler($publisher);

        $handler->save($account, $confirmation + [BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_ACCEPTED => '1']);
        $handler->save($account, $confirmation + [
            BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_ACCEPTED => '0',
            BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_SHOWN => '1',
        ]);

        self::assertNull($account->getOwnershipStatementVersion());
    }

    public function testATwoFactorTokenWithoutItsCodeIsNoConfirmation(): void
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->expects(self::never())->method('save');

        $result = $this->createHandler($publisher)->save($this->createAccount(), [
            BankAccountHandler::FIELD_TWO_FACTOR_TOKEN => 'token-1',
            BankAccountHandler::FIELD_TWO_FACTOR_CODE => ' ',
        ]);

        self::assertSame(1, $result->unconfirmed);
    }

    public function testARefusedAccountWaitsWithTheReason(): void
    {
        $publisher = $this->createStub(Publisher::class);
        $publisher->method('save')->willThrowException(new LocalizedException(__('Polkurier refused: Błędny PIN')));
        $account = $this->createAccount();

        $this->createHandler($publisher)->save($account, [
            'name' => 'Firmowe',
            BankAccountHandler::FIELD_TWO_FACTOR_TOKEN => 'token-1',
            BankAccountHandler::FIELD_TWO_FACTOR_CODE => '123456',
            BankAccountHandler::FIELD_CONFIRMATION_PIN => '0000',
        ]);

        self::assertSame(SyncableInterface::STATE_UNCONFIRMED, $account->getSyncState());
        self::assertSame('Polkurier refused: Błędny PIN', $account->getSyncError());
        self::assertCount(2, $this->saves, 'Saved before sending, and again with the reason.');
    }

    public function testADeleteRefusedOverThePinSaysHowToDeleteItWithThePin(): void
    {
        $publisher = $this->createStub(Publisher::class);
        $publisher->method('delete')
            ->willThrowException(new LocalizedException(__('Polkurier refused: PIN required')));

        $this->expectExceptionMessage(
            'Polkurier did not delete bank account Main: Polkurier refused: PIN required '
            . 'If your account locks bank accounts with a PIN',
        );
        $this->createHandler($publisher, ApiErrorCodeEnum::Forbidden)->delete($this->createAccount());
    }

    public function testADeleteRefusedForAnotherReasonSaysOnlyWhy(): void
    {
        $publisher = $this->createStub(Publisher::class);
        $publisher->method('delete')
            ->willThrowException(new LocalizedException(__('Polkurier keeps this bank account.')));

        try {
            $this->createHandler($publisher, ApiErrorCodeEnum::BankAccountInUse)->delete($this->createAccount());
            self::fail('Expected the refusal to be reported.');
        } catch (LocalizedException $e) {
            self::assertSame(
                'Polkurier did not delete bank account Main: Polkurier keeps this bank account.',
                $e->getMessage(),
            );
        }
    }

    public function testTheDeleteIsConfirmedWithThePinGiven(): void
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->expects(self::once())->method('delete')->with(self::anything(), '2342');

        $this->createHandler($publisher)->delete($this->createAccount(), ' 2342 ');
    }

    public function testWithoutAPinThePlainDeleteIsTried(): void
    {
        $publisher = $this->createMock(Publisher::class);
        $publisher->expects(self::once())->method('delete')->with(self::anything(), null);

        $handler = $this->createHandler($publisher);
        self::assertInstanceOf(EntityHandlerInterface::class, $handler);
        $handler->delete($this->createAccount());
    }

    private function createHandler(Publisher $publisher, ?ApiErrorCodeEnum $refusal = null): BankAccountHandler
    {
        $errors = $this->createStub(ErrorMessageResolver::class);
        $errors->method('findErrorCode')->willReturn($refusal);

        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturn(true);

        $repository = $this->createStub(BankAccountRepositoryInterface::class);
        $repository->method('save')->willReturnCallback(function (BankAccountInterface $account): BankAccountInterface {
            \assert($account instanceof BankAccount);
            $this->saves[] = $account->getData();

            return $account;
        });

        return new BankAccountHandler(
            $repository,
            $this->createStub(BankAccountFactory::class),
            $publisher,
            $this->createStub(SettingsSynchronizer::class),
            new FixedDateTime(),
            new SyncLock($locks),
            $this->createStub(BankAccountResource::class),
            NewingObjectManager::createFactory(SyncResultFactory::class),
            $errors,
        );
    }

    private function createAccount(): BankAccount
    {
        /** @var BankAccount $account */
        $account = (new ObjectManager($this))->getObject(BankAccount::class);

        return $account->setName('Main');
    }
}
