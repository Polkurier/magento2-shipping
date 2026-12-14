<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Ui\Component\Listing\BankAccount;

use Magento\Framework\View\Element\UiComponent\ContextInterface;
use Magento\Framework\View\Element\UiComponentFactory;
use Magento\Ui\Component\Listing\Columns\Column;
use Polkurier\Shipping\Api\Data\BankAccountInterface;
use Polkurier\Shipping\Model\BankAccount\VerificationStates;

/**
 * Whether Polkurier counts the bank account as verified. Read from Polkurier, so the column can't
 * be sorted or filtered.
 */
class VerifiedColumn extends Column
{
    /**
     * @param array<string, mixed> $components
     * @param array<string, mixed> $data
     */
    public function __construct(
        ContextInterface $context,
        UiComponentFactory $uiComponentFactory,
        private readonly VerificationStates $verificationStates,
        array $components = [],
        array $data = [],
    ) {
        parent::__construct($context, $uiComponentFactory, $components, $data);
    }

    /**
     * @param array<string, mixed> $dataSource
     *
     * @return array<string, mixed>
     */
    public function prepareDataSource(array $dataSource): array
    {
        $name = $this->getData('name');
        if (!isset($dataSource['data']['items'])) {
            return $dataSource;
        }
        foreach ($dataSource['data']['items'] as &$item) {
            $verified = $this->verificationStates->findVerified(
                (string)($item[BankAccountInterface::FIELD_NUMBER] ?? ''),
            );
            $item[$name] = (string)match ($verified) {
                true => __('Yes'),
                false => __('No'),
                null => __('Unknown'),
            };
        }

        return $dataSource;
    }
}
