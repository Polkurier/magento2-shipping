<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\Admin;

use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Message\Factory;
use Magento\Framework\Message\MessageInterface;
use Magento\Framework\UrlInterface;
use Polkurier\Shipping\Api\BankAccountRepositoryInterface;
use Polkurier\Shipping\Controller\Adminhtml\Bankaccount\Edit as BankAccountEdit;
use Polkurier\Shipping\Model\BankAccount\BankAccountMapper;
use Polkurier\Shipping\Model\Sdk\ErrorMessageResolver;

/**
 * The admin message for a refusal over an unverified bank account: the reason, and for an admin
 * who manages bank accounts, a link to each account Polkurier named, where it is verified.
 */
readonly class UnverifiedBankAccountMessageFactory
{
    /**
     * The message configuration it's rendered with (etc/adminhtml/di.xml).
     */
    public const string IDENTIFIER = 'polkurierUnverifiedBankAccount';

    public function __construct(
        private Factory $messageFactory,
        private UrlInterface $url,
        private AuthorizationInterface $authorization,
        private BankAccountRepositoryInterface $bankAccountRepository,
        private ErrorMessageResolver $errorMessageResolver,
    ) {}

    /**
     * @param LocalizedException $refusal the failure described for the merchant, the API's refusal
     *        among its causes
     *
     * @return MessageInterface|null null for a failure that isn't this refusal
     */
    public function createMessage(LocalizedException $refusal): ?MessageInterface
    {
        $numbers = $this->errorMessageResolver->findUnverifiedBankAccountNumbers($refusal);
        if ($numbers === null) {
            return null;
        }
        $links = $this->authorization->isAllowed(BankAccountEdit::ADMIN_RESOURCE) ? $this->buildLinks($numbers) : [];

        return $this->messageFactory->create(MessageInterface::TYPE_ERROR)
            ->setIdentifier(self::IDENTIFIER)
            ->setData(['text' => $refusal->getMessage(), 'links' => $links]);
    }

    /**
     * @param list<string> $numbers
     *
     * @return list<array{url: string, label: string}> one per number: the account's form, or for
     *         a number not among the bank accounts, the form of a new one
     */
    private function buildLinks(array $numbers): array
    {
        $links = [];
        foreach ($numbers as $number) {
            $account = null;
            foreach ($this->bankAccountRepository->getAvailable() as $candidate) {
                if (BankAccountMapper::isSameNumber($candidate->getNumber(), $number)) {
                    $account = $candidate;
                    break;
                }
            }
            $masked = BankAccountMapper::maskNumber($number);
            $links[] = $account !== null
                ? [
                    'url' => $this->url->getUrl(BankAccountEdit::ROUTE, ['id' => $account->getId()]),
                    'label' => (string)__('Verify bank account %1', $masked),
                ]
                : [
                    'url' => $this->url->getUrl(BankAccountEdit::ROUTE),
                    'label' => (string)__('Add bank account %1 and verify it', $masked),
                ];
        }

        return $links;
    }
}
