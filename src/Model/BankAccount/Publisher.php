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
use Polkurier\Shipping\Api\PolkurierClientInterface;
use Polkurier\Shipping\Enum\Sdk\ApiEventEnum;
use Polkurier\Shipping\Model\Sdk\AccountCache;
use Polkurier\Shipping\Model\Sdk\ApiEventDispatcher;
use Polkurier\Shipping\Model\Sdk\ErrorMessageResolver;
use Polkurier\Shipping\Model\Sync\SyncEngine;
use Polkurier\Webservice\Dto\Request\TwoFactorToken\RegisterMessage;
use Polkurier\Webservice\Dto\Response\TwoFactorToken;
use Polkurier\Webservice\Enum\Http\ApiErrorCodeEnum;
use Polkurier\Webservice\Enum\TwoFactorToken\TwoFactorNamespaceEnum;

/**
 * Sends bank account changes to Polkurier, with the confirmation Polkurier requires for them.
 *
 * A save is sent with a two-factor code, one per save, and with the security PIN beside it when
 * the account locks bank account edits: the PIN unlocks the edit, the code confirms it. Deleting
 * needs the PIN when locked and nothing otherwise. None of that can come from a background
 * synchronization, so changes go out here, when the merchant saves; a change that could not be
 * sent stays "awaiting confirmation" until it is.
 */
readonly class Publisher
{
    /**
     * How long, in seconds, the answer to whether bank account edits are locked with the PIN is
     * cached. It is forgotten sooner when Polkurier refuses a save for a missing or wrong PIN.
     */
    public const int PIN_LOCK_LIFETIME = 900;

    private const string PIN_LOCK_CACHE_NAME = 'pin_locked';

    public function __construct(
        private PolkurierClientInterface $polkurierClient,
        private BankAccountMapper $bankAccountMapper,
        private BankAccountSyncAdapter $bankAccountSyncAdapter,
        private SyncEngine $syncEngine,
        private BankAccountRepositoryInterface $bankAccountRepository,
        private ApiEventDispatcher $apiEventDispatcher,
        private ErrorMessageResolver $errorMessageResolver,
        private DateTime $dateTime,
        private AccountCache $accountCache,
        private VerificationStates $verificationStates,
    ) {}

    /**
     * Whether the account locks bank account edits with the security PIN, which a save then needs
     * beside the two-factor code.
     *
     * @throws LocalizedException
     */
    public function isPinLocked(): bool
    {
        return (bool)$this->accountCache->remember(
            self::PIN_LOCK_CACHE_NAME,
            self::PIN_LOCK_LIFETIME,
            fn(): bool => (bool)$this->errorMessageResolver->callTranslated(
                fn(): ?bool => $this->polkurierClient->getAccount()->getAccountInfo()->pinLocks?->bankAccountsEdit,
            ),
        );
    }

    /**
     * Has Polkurier send the account holder the code a bank account save needs.
     *
     * @return TwoFactorToken whose id the save must carry together with the code
     * @throws LocalizedException
     */
    public function requestCode(): TwoFactorToken
    {
        $token = $this->errorMessageResolver->callTranslated(
            fn(): TwoFactorToken => $this->polkurierClient->getTwoFactorToken()->register(
                new RegisterMessage(TwoFactorNamespaceEnum::ChangeBankAccountNumber),
            ),
        );
        $this->apiEventDispatcher->dispatch(ApiEventEnum::TwoFactorCodeRequestAfter, null, [
            'namespace' => TwoFactorNamespaceEnum::ChangeBankAccountNumber,
        ]);

        return $token;
    }

    /**
     * Creates or updates the bank account on the account and records it as in sync.
     *
     * @param bool $ownershipStatementAccepted whether the admin ticked the declaration that the
     *        account owner holds the bank account; never true unless they did
     *
     * @throws LocalizedException when Polkurier refuses, e.g. a wrong code; the local entry is kept
     */
    public function save(
        BankAccountInterface $account,
        ?string $twoFactorToken,
        ?string $twoFactorCode,
        ?string $pin,
        bool $ownershipStatementAccepted = false,
    ): void {
        $isNew = $account->getExtId() === null;
        try {
            $stored = $this->errorMessageResolver->callTranslated(
                fn() => $this->polkurierClient->getBankAccounts()->saveBankAccount(
                    $this->bankAccountMapper->mapToSaveMessage(
                        $account,
                        $twoFactorToken,
                        $twoFactorCode,
                        $pin,
                        $ownershipStatementAccepted,
                    ),
                ),
            );
        } catch (LocalizedException $e) {
            if ($this->errorMessageResolver->findErrorCode($e) === ApiErrorCodeEnum::Forbidden) {
                // A PIN missing or wrong: the lock may be new, so the form asks Polkurier again.
                $this->accountCache->forget(self::PIN_LOCK_CACHE_NAME);
            }

            throw $e;
        }
        $this->verificationStates->forget();
        $normalized = $this->bankAccountMapper->normalize($stored);
        $this->syncEngine->recordPushed($this->bankAccountSyncAdapter, $account, $normalized, $this->getNow());
        $this->apiEventDispatcher->dispatch(ApiEventEnum::BankAccountSaveAfter, null, [
            'bank_account' => $account,
            'is_new' => $isNew,
            'response' => $stored,
        ]);
    }

    /**
     * Deletes the bank account on the account, then in Magento.
     *
     * @throws LocalizedException when Polkurier refuses; the local entry is kept, marked as deleted
     */
    public function delete(BankAccountInterface $account, ?string $pin = null): void
    {
        if ($account->getExtId() !== null) {
            $this->errorMessageResolver->callTranslated(
                fn(): mixed => $this->polkurierClient->getBankAccounts()->deleteBankAccount(
                    $this->bankAccountMapper->mapToDeleteMessage($account, $pin),
                ),
            );
            $this->apiEventDispatcher->dispatch(
                ApiEventEnum::BankAccountDeleteAfter,
                null,
                ['bank_account' => $account],
            );
            $this->verificationStates->forget();
        }
        $this->bankAccountRepository->delete($account);
    }

    private function getNow(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('@' . $this->dateTime->gmtTimestamp());
    }
}
