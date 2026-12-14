<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Ui\Component\Form\BankAccount;

use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Model\ResourceModel\Db\Collection\AbstractCollection;
use Magento\Framework\UrlInterface;
use Polkurier\Shipping\Controller\Adminhtml\Bankaccount\SendCode as BankaccountSendCode;
use Polkurier\Shipping\Model\BankAccount\BankAccountHandler;
use Polkurier\Shipping\Model\BankAccount\OwnershipStatementProvider;
use Polkurier\Shipping\Model\BankAccount\Publisher;
use Polkurier\Shipping\Model\BankAccount\VerificationStates;
use Polkurier\Shipping\Ui\Component\Form\SyncableEntityDataProvider;
use Polkurier\Webservice\Dto\Response\BankAccount\OwnershipStatementMessage;

/**
 * The bank account form, plus what its confirmation fields need: whether the account asks for
 * the security PIN beside the code, and where to ask for a code; and the account's verification:
 * whether Polkurier counts it as verified, and the declaration that verifies it.
 */
class DataProvider extends SyncableEntityDataProvider
{
    /**
     * The read-only field telling whether Polkurier counts the account as verified.
     */
    public const string FIELD_VERIFICATION_STATE = 'verification_state';

    private ?OwnershipStatementMessage $statement = null;

    private bool $statementLoaded = false;

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $data
     */
    public function __construct(
        string $name,
        string $primaryFieldName,
        string $requestFieldName,
        AbstractCollection $collection,
        RequestInterface $request,
        DataPersistorInterface $dataPersistor,
        BankAccountHandler $bankAccountHandler,
        private readonly UrlInterface $url,
        private readonly Publisher $publisher,
        private readonly OwnershipStatementProvider $ownershipStatementProvider,
        private readonly VerificationStates $verificationStates,
        array $meta = [],
        array $data = [],
    ) {
        parent::__construct(
            $name,
            $primaryFieldName,
            $requestFieldName,
            $collection,
            $request,
            $dataPersistor,
            $bankAccountHandler,
            $meta,
            $data,
        );
    }

    /**
     * Shows the declaration, worded as Polkurier words it, where Polkurier takes one.
     *
     * @return array<string, mixed>
     */
    public function getMeta(): array
    {
        $meta = parent::getMeta();
        $statement = $this->findStatement();
        $fields = [
            BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_ACCEPTED => [
                'visible' => $statement !== null,
                'description' => $statement !== null ? $statement->text : '',
            ],
            self::FIELD_VERIFICATION_STATE => ['visible' => $statement !== null],
        ];
        foreach ($fields as $field => $config) {
            $meta['general']['children'][$field]['arguments']['data']['config'] = $config;
        }

        return $meta;
    }

    protected function load(): array
    {
        $result = parent::load();
        if ($result === []) {
            $result[''] = [];
        }
        $statement = $this->findStatement();
        foreach ($result as $key => $item) {
            $result[$key]['pin_locked'] = $this->isPinLocked();
            $result[$key]['urls'] = ['send_code' => $this->url->getUrl(BankaccountSendCode::ROUTE)];
            // Never ticked in advance: only the admin ticks it.
            $result[$key][BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_ACCEPTED] = '0';
            $result[$key][BankAccountHandler::FIELD_OWNERSHIP_STATEMENT_SHOWN] = $statement?->version;
            $result[$key][self::FIELD_VERIFICATION_STATE] = $this->describeVerification(
                (string)($item['number'] ?? ''),
            );
        }

        return $result;
    }

    private function isPinLocked(): bool
    {
        try {
            return $this->publisher->isPinLocked();
        } catch (LocalizedException) {
            // Unknown: the code alone is asked for; Polkurier refuses with its own reason if the PIN is needed.
            return false;
        }
    }

    private function findStatement(): ?OwnershipStatementMessage
    {
        if (!$this->statementLoaded) {
            $this->statement = $this->ownershipStatementProvider->findStatement();
            $this->statementLoaded = true;
        }

        return $this->statement;
    }

    private function describeVerification(string $number): string
    {
        $verified = $number !== '' ? $this->verificationStates->findVerified($number) : null;

        return (string)match ($verified) {
            true => __('Verified'),
            false => __('Not verified: tick the declaration below and save to verify it.'),
            null => __('Unknown: Polkurier hasn\'t reported it for this number.'),
        };
    }
}
