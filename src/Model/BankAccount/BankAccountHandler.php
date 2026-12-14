<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\BankAccount;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Stdlib\DateTime\DateTime;
use Polkurier\Shipping\Api\BankAccountRepositoryInterface;
use Polkurier\Shipping\Api\Data\BankAccountInterface;
use Polkurier\Shipping\Api\Data\SyncableInterface;
use Polkurier\Shipping\Enum\Adminhtml\FormMemoryEnum;
use Polkurier\Shipping\Enum\Sync\SyncEntityEnum;
use Polkurier\Shipping\Model\BankAccount;
use Polkurier\Shipping\Model\BankAccountFactory;
use Polkurier\Shipping\Model\ResourceModel\BankAccount as BankAccountResource;
use Polkurier\Shipping\Model\Sdk\ErrorMessageResolver;
use Polkurier\Shipping\Model\Sync\EditsSyncableEntriesTrait;
use Polkurier\Shipping\Model\Sync\EntityHandlerInterface;
use Polkurier\Shipping\Model\Sync\SettingsSynchronizer;
use Polkurier\Shipping\Model\Sync\SyncLock;
use Polkurier\Shipping\Model\Sync\SyncResult;
use Polkurier\Shipping\Model\Sync\SyncResultFactory;
use Polkurier\Webservice\Enum\Http\ApiErrorCodeEnum;

/**
 * Admin editing of bank accounts. Polkurier changes them only with the merchant's confirmation: a
 * save is sent with the two-factor code from the form (and the PIN beside it where the account
 * locks bank accounts), or waits in Magento for one, and a delete goes to Polkurier first, with the
 * PIN when the account locks bank accounts.
 */
readonly class BankAccountHandler implements EntityHandlerInterface
{
    use EditsSyncableEntriesTrait;

    /**
     * The form field of the PIN a delete is confirmed with.
     */
    public const string FIELD_CONFIRMATION_PIN = 'confirmation_pin';

    public const string FIELD_TWO_FACTOR_TOKEN = 'two_factor_token';
    public const string FIELD_TWO_FACTOR_CODE = 'two_factor_code';

    /**
     * The form's tick of the declaration that the account owner holds the bank account.
     */
    public const string FIELD_OWNERSHIP_STATEMENT_ACCEPTED = 'ownership_statement_accepted';

    /**
     * The version of the declaration the form showed.
     */
    public const string FIELD_OWNERSHIP_STATEMENT_SHOWN = 'ownership_statement_shown';

    /**
     * Form fields that confirm a change with Polkurier: used once, never stored or kept for the form.
     */
    public const array CONFIRMATION_FIELDS = [
        self::FIELD_CONFIRMATION_PIN,
        self::FIELD_TWO_FACTOR_TOKEN,
        self::FIELD_TWO_FACTOR_CODE,
        self::FIELD_OWNERSHIP_STATEMENT_ACCEPTED,
        self::FIELD_OWNERSHIP_STATEMENT_SHOWN,
    ];

    public function __construct(
        private BankAccountRepositoryInterface $bankAccountRepository,
        private BankAccountFactory $bankAccountFactory,
        private Publisher $publisher,
        private SettingsSynchronizer $settingsSynchronizer,
        private DateTime $dateTime,
        private SyncLock $syncLock,
        private BankAccountResource $bankAccountResource,
        private SyncResultFactory $syncResultFactory,
        private ErrorMessageResolver $errorMessageResolver,
    ) {}

    /**
     * Saves in Magento, then sends the account to Polkurier with the merchant's confirmation.
     * Without one, or when Polkurier refuses it, the account waits in Magento for a confirmation.
     * The declaration that the owner holds the account goes with it only when ticked on the form.
     *
     * @param array<string, mixed> $data
     */
    public function save(SyncableInterface $entity, array $data): SyncResult
    {
        $value = static fn(string $field): ?string => \trim((string)($data[$field] ?? '')) ?: null;
        $pin = $value(self::FIELD_CONFIRMATION_PIN);
        $token = $value(self::FIELD_TWO_FACTOR_TOKEN);
        $code = $value(self::FIELD_TWO_FACTOR_CODE);
        $statementShown = (int)$value(self::FIELD_OWNERSHIP_STATEMENT_SHOWN);
        // Only a tick of a declaration the form showed counts.
        $statementAccepted = $statementShown > 0 && $value(self::FIELD_OWNERSHIP_STATEMENT_ACCEPTED) === '1';

        return $this->syncLock->run(function () use (
            $entity,
            $data,
            $pin,
            $token,
            $code,
            $statementAccepted,
            $statementShown,
        ): SyncResult {
            $result = $this->syncResultFactory->create(['entityType' => SyncEntityEnum::BankAccount]);
            $this->applyFormData($entity, \array_diff_key($data, \array_flip(self::CONFIRMATION_FIELDS)));
            $entity->setSyncState(SyncableInterface::STATE_UNCONFIRMED);
            $this->store($entity);
            if ($token === null || $code === null) {
                // It goes to Polkurier once confirmed with the code.
                $result->unconfirmed++;

                return $result;
            }
            /** @var BankAccountInterface $entity */
            try {
                $this->publisher->save($entity, $token, $code, $pin, $statementAccepted);
                if ($statementAccepted && $entity instanceof BankAccount) {
                    $this->store($entity->setOwnershipStatementVersion($statementShown));
                }
                $result->pushed++;
            } catch (LocalizedException $e) {
                $entity->setSyncError($e->getMessage());
                $this->store($entity);
                $result->failed++;
                $result->errors[] = $e->getMessage();
            }

            return $result;
        });
    }

    /**
     * Deletes in Polkurier, then in Magento. A PIN-locked account needs the PIN, which only the
     * bank account form can give.
     */
    public function delete(SyncableInterface $entity, ?string $pin = null): SyncResult
    {
        $pin = \trim((string)$pin) ?: null;

        return $this->syncLock->run(function () use ($entity, $pin): SyncResult {
            /** @var BankAccountInterface $entity */
            try {
                $this->publisher->delete($entity, $pin);
            } catch (LocalizedException $e) {
                $pinRefused = \in_array($this->errorMessageResolver->findErrorCode($e), [
                    ApiErrorCodeEnum::Forbidden,
                    ApiErrorCodeEnum::PinAttemptsExceeded,
                ], true);

                throw new LocalizedException($pinRefused
                    ? __(
                        'Polkurier did not delete bank account %1: '
                        . '%2 If your account locks bank accounts with a PIN, open it and delete it there with the PIN.',
                        $entity->getName(),
                        $e->getMessage(),
                    )
                    : __('Polkurier did not delete bank account %1: %2', $entity->getName(), $e->getMessage()), $e);
            }
            $result = $this->syncResultFactory->create(['entityType' => SyncEntityEnum::BankAccount]);
            $result->deleted++;

            return $result;
        });
    }

    public function get(int $id): SyncableInterface
    {
        return $this->bankAccountRepository->get($id);
    }

    public function create(): SyncableInterface
    {
        return $this->bankAccountFactory->create();
    }

    /**
     * @return string[]
     * @throws LocalizedException
     */
    public function synchronize(): array
    {
        $report = $this->settingsSynchronizer->synchronize([SyncEntityEnum::BankAccount]);
        $report->assertSucceeded();

        return $report->getLines();
    }

    public function getLabel(): string
    {
        return (string)__('Bank accounts');
    }

    public function getFormMemory(): FormMemoryEnum
    {
        return FormMemoryEnum::BankAccount;
    }

    protected function assertUniqueName(SyncableInterface $entity): void
    {
        /** @var BankAccountInterface $entity */
        $id = $entity->getId() ? (int)$entity->getId() : null;
        if ($this->bankAccountResource->isNameTaken($entity->getName(), $id)) {
            throw new LocalizedException(__(
                'A bank account named "%1" already exists. Choose another name.',
                $entity->getName(),
            ));
        }
    }

    private function store(SyncableInterface $entity): void
    {
        /** @var BankAccountInterface $entity */
        $this->bankAccountRepository->save($entity);
    }
}
