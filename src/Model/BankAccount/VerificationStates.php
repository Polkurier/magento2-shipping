<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\BankAccount;

use Polkurier\Shipping\Api\Data\BankAccountInterface;
use Polkurier\Shipping\Api\PolkurierClientInterface;
use Polkurier\Shipping\Model\Sdk\AccountCache;
use Polkurier\Webservice\Exception\Exception as PolkurierException;

/**
 * Whether Polkurier counts each bank account as verified, that is declared by the account owner
 * as theirs. Read from Polkurier's list of bank accounts, not kept with the synchronized copies:
 * only Polkurier changes it.
 */
readonly class VerificationStates
{
    /**
     * How long, in seconds, the states are cached. They are forgotten sooner when a bank account
     * is saved or deleted from Magento.
     */
    public const int LIFETIME = 900;

    private const string CACHE_NAME = 'bank_account_verification';

    public function __construct(
        private PolkurierClientInterface $polkurierClient,
        private AccountCache $accountCache,
    ) {}

    /**
     * @return bool|null null when it isn't known: Polkurier doesn't report it, doesn't list the
     *         number, or couldn't be asked
     */
    public function findVerified(string $number): ?bool
    {
        try {
            $states = $this->accountCache->remember(self::CACHE_NAME, self::LIFETIME, $this->fetch(...));
        } catch (PolkurierException) {
            return null;
        }
        $state = $states[BankAccountMapper::extractDigits($number)] ?? null;

        return \is_bool($state) ? $state : null;
    }

    /**
     * The account as a choice for cash on delivery or a payout: its name and number, marked when
     * Polkurier counts it as not verified.
     */
    public function buildLabel(BankAccountInterface $account): string
    {
        $label = $account->getName() . ' — ' . $account->getNumber();

        return $this->findVerified($account->getNumber()) === false
            ? (string)__('%1 (not verified)', $label)
            : $label;
    }

    /**
     * Asks Polkurier again the next time.
     */
    public function forget(): void
    {
        $this->accountCache->forget(self::CACHE_NAME);
    }

    /**
     * @return array<string, bool> by number, digits only; numbers Polkurier reports no state for are left out
     * @throws PolkurierException
     */
    private function fetch(): array
    {
        $states = [];
        foreach ($this->polkurierClient->getBankAccounts()->getBankAccounts() as $account) {
            if ($account->isVerified() !== null) {
                $states[BankAccountMapper::extractDigits($account->getNumber())] = $account->isVerified();
            }
        }

        return $states;
    }
}
