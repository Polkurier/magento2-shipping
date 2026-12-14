<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\BankAccount;

use Polkurier\Shipping\Api\PolkurierClientInterface;
use Polkurier\Shipping\Model\Sdk\AccountCache;
use Polkurier\Webservice\Dto\Response\BankAccount\OwnershipStatementMessage;
use Polkurier\Webservice\Exception\Exception as PolkurierException;

/**
 * The declaration by which the account owner verifies a bank account, as Polkurier words it.
 * A service that publishes no wording for it takes no declaration.
 */
readonly class OwnershipStatementProvider
{
    /**
     * How long, in seconds, the declaration is cached.
     */
    public const int LIFETIME = 21600;

    private const string CACHE_NAME = 'bank_account_ownership_statement';

    public function __construct(
        private PolkurierClientInterface $polkurierClient,
        private AccountCache $accountCache,
    ) {}

    /**
     * @return OwnershipStatementMessage|null null when Polkurier takes no declaration, publishes no
     *         wording for it, or couldn't be asked
     */
    public function findStatement(): ?OwnershipStatementMessage
    {
        try {
            $statement = $this->accountCache->remember(self::CACHE_NAME, self::LIFETIME, $this->fetch(...));
        } catch (PolkurierException) {
            return null;
        }
        if (!\is_array($statement)) {
            return null;
        }

        return new OwnershipStatementMessage(
            (string)($statement[OwnershipStatementMessage::FIELD_TEXT] ?? ''),
            (int)($statement[OwnershipStatementMessage::FIELD_VERSION] ?? 0),
        );
    }

    /**
     * @return array<string, string|int>|null
     * @throws PolkurierException
     */
    private function fetch(): ?array
    {
        $statement = $this->polkurierClient->getSystem()->getSystemInfo()->ownershipStatement;
        if ($statement === null || \trim($statement->text) === '') {
            return null;
        }

        return [
            OwnershipStatementMessage::FIELD_TEXT => $statement->text,
            OwnershipStatementMessage::FIELD_VERSION => $statement->version,
        ];
    }
}
