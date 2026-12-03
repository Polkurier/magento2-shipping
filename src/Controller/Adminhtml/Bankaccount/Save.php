<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Controller\Adminhtml\Bankaccount;

use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Request\DataPersistorInterface;
use Magento\Framework\Phrase;
use Polkurier\Shipping\Controller\Adminhtml\AbstractSave;
use Polkurier\Shipping\Model\BankAccount\BankAccountHandler;

/**
 * Saves a bank account from its form, sent to Polkurier with the code or PIN given there.
 */
class Save extends AbstractSave
{
    public const string ADMIN_RESOURCE = 'Polkurier_Shipping::bank_accounts';
    public const string ROUTE = 'polkurier/bankaccount/save';

    public function __construct(
        Context $context,
        BankAccountHandler $bankAccountHandler,
        DataPersistorInterface $dataPersistor,
    ) {
        parent::__construct($context, $bankAccountHandler, $dataPersistor);
    }

    /**
     * Why a bank account number typed in is refused to an admin without this resource: the number
     * decides where cash on delivery or a payout goes, so only those who may change the bank
     * accounts enter one that isn't among them.
     */
    public static function describeTypingNotAllowed(): Phrase
    {
        return __(
            'You aren\'t allowed to enter a bank account number. Choose one of the bank accounts, '
            . 'or ask someone who manages them to add the account.',
        );
    }

    protected function getTransientFields(): array
    {
        return BankAccountHandler::CONFIRMATION_FIELDS;
    }
}
