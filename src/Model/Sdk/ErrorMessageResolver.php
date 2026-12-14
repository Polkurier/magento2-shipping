<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\Sdk;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Phrase;
use Polkurier\Shipping\Exception\RecentFailureException;
use Polkurier\Shipping\Model\BankAccount\BankAccountMapper;
use Polkurier\Webservice\Entity\Order;
use Polkurier\Webservice\Entity\Order\Address;
use Polkurier\Webservice\Entity\Order\Cod;
use Polkurier\Webservice\Entity\Order\PackItem;
use Polkurier\Webservice\Entity\Order\Pickup;
use Polkurier\Webservice\Enum\Http\ApiErrorCodeEnum;
use Polkurier\Webservice\Enum\Validator\ValidationErrorCodeEnum;
use Polkurier\Webservice\Exception\AuthorizationException;
use Polkurier\Webservice\Exception\ConnectionException;
use Polkurier\Webservice\Exception\Exception as PolkurierException;
use Polkurier\Webservice\Exception\InvalidArgumentException;
use Polkurier\Webservice\Exception\MalformedResponseException;
use Polkurier\Webservice\Exception\ValidationException;
use Polkurier\Webservice\Exception\WebserviceException;
use Polkurier\Webservice\Validator\Violation;

/**
 * Turns SDK failures into messages a merchant can act on.
 *
 * Never includes the request, which carries the API token.
 */
readonly class ErrorMessageResolver
{
    /**
     * Error codes meaning Polkurier is down or busy, rather than refusing the request itself.
     */
    private const array TRANSIENT_CODES = [
        ApiErrorCodeEnum::UnknownError,
        ApiErrorCodeEnum::MaintenanceMode,
        ApiErrorCodeEnum::TooManyRequests,
        ApiErrorCodeEnum::InternalServerError,
    ];

    /**
     * Phrases Polkurier and the carriers use for a passing failure in a refusal without an error
     * code: "try again", "temporarily", "in a moment", "later", "overload". Every other uncoded
     * refusal (a service the carrier doesn't offer, a missing configuration, funds, sizes) gets the
     * same answer however often it's repeated.
     */
    private const string TRANSIENT_HINT = '/spr[oó]b(uj|ować)\s+ponownie|chwilow|za\s+chwil|później|przeciąż/iu';

    /**
     * What $call returns. An SDK failure on the way comes out as an exception to show the merchant.
     *
     * @template T
     *
     * @param callable(): T $call
     *
     * @return T
     * @throws LocalizedException
     */
    public function callTranslated(callable $call): mixed
    {
        try {
            return $call();
        } catch (PolkurierException $e) {
            throw $this->createException($e);
        }
    }

    /**
     * The failure as an exception to show the merchant, with the message described.
     */
    public function createException(\Exception $e): LocalizedException
    {
        return new LocalizedException($this->createPhrase($e), $e);
    }

    /**
     * The account numbers, as Polkurier stores them, that it named when it refused a cash on delivery
     * over unverified bank accounts.
     *
     * @return list<string>|null null for any other failure; empty when Polkurier named none
     */
    public function findUnverifiedBankAccountNumbers(\Throwable $e): ?array
    {
        $e = self::unwrap($e);
        if (!$e instanceof WebserviceException
            || $this->findErrorCode($e) !== ApiErrorCodeEnum::BankAccountNotVerified
        ) {
            return null;
        }

        return \array_values(\array_map('strval', $e->getErrorMessage()->unverifiedBankAccountNumbers ?? []));
    }

    /**
     * The failure described for the merchant, as a phrase to use in an exception or, as it is, in
     * another phrase. An already translated message only fills a placeholder; it isn't translated
     * again.
     */
    public function createPhrase(\Throwable $e): Phrase
    {
        return match (true) {
            $e instanceof ValidationException => __(
                'Polkurier would not accept this. Check: %1',
                $e->getViolations() !== []
                    ? $this->formatViolations($e->getViolations())
                    : $this->formatFields($e->getValidationErrors()),
            ),
            $e instanceof InvalidArgumentException => __(
                'The request to Polkurier could not be built: %1',
                $e->getMessage(),
            ),
            $e instanceof AuthorizationException => __(
                'Polkurier did not accept the API credentials. '
                . 'Check the customer ID and API token in Stores > '
                . 'Configuration > Sales > Delivery Methods > Polkurier. (%1)',
                $e->getErrorMessage()->response,
            ),
            $e instanceof WebserviceException => $this->describeWebserviceError($e),
            $e instanceof ConnectionException => __(
                'Polkurier could not be reached, or did not answer in time: %1',
                $e->getPrevious()?->getMessage() ?? $e->getMessage(),
            ),
            $e instanceof MalformedResponseException => __(
                'Polkurier answered with something unexpected (HTTP %1). Try again later; '
                . 'if it persists, contact Polkurier.',
                $e->getResponse()->getStatusCode(),
            ),
            // Already described for the merchant when it failed.
            $e instanceof RecentFailureException => __('%1', $e->getMessage()),
            $e instanceof PolkurierException => __('Polkurier error: %1', $e->getMessage()),
            // Translated by whoever threw it, or not ours to translate: used as it is.
            default => __('%1', $e->getMessage()),
        };
    }

    /**
     * Whether asking again, unchanged, may get another answer: Polkurier unreachable, down or busy,
     * or saying so itself. A refusal of the request as it is gets the same answer every time, so
     * there is no point offering to try again; only a change to the request can help.
     */
    public function isTransient(\Throwable $e): bool
    {
        $e = self::unwrap($e);
        if ($e instanceof ConnectionException || $e instanceof MalformedResponseException) {
            return true;
        }
        if (!$e instanceof WebserviceException) {
            return false;
        }
        $code = $this->findErrorCode($e);
        if ($code !== null) {
            return \in_array($code, self::TRANSIENT_CODES, true);
        }
        $reason = \trim($e->getErrorMessage()->response);

        return $reason === '' || \preg_match(self::TRANSIENT_HINT, $reason) === 1;
    }

    /**
     * The condition Polkurier named, by its error code, or by its status code when it sent only
     * that one. Null for a failure that isn't Polkurier's refusal, and for a code the SDK doesn't
     * know.
     */
    public function findErrorCode(\Throwable $e): ?ApiErrorCodeEnum
    {
        $e = self::unwrap($e);
        if (!$e instanceof WebserviceException) {
            return null;
        }
        $error = $e->getErrorMessage();

        return ApiErrorCodeEnum::tryFrom((string)$error->errorCode)
            ?? ($error->statusCode ? ApiErrorCodeEnum::findByStatusCode($error->statusCode) : null);
    }

    /**
     * A field as the shipment screen calls it, from its path in the payload, e.g. "recipient.phone"
     * as "Recipient: Phone", and "packs[1].weight" or "packs.1.weight" as "Parcel 2: Weight". A
     * name it doesn't know stays as it is.
     */
    public function getFieldLabel(string $field): string
    {
        $groups = [
            Order::FIELD_RECIPIENT => __('Recipient'),
            Order::FIELD_SENDER => __('Sender'),
            Order::FIELD_COVER_ADDRESS => __('Sender on the label'),
            Order::FIELD_PACKS => __('Parcel'),
            Order::FIELD_CASH_ON_DELIVERY => __('Cash on delivery'),
            Order::FIELD_PICKUP => __('Collection'),
            Order::FIELD_ADDITIONAL_FIELDS => __('Carrier field'),
        ];
        $names = [
            Address::FIELD_PERSON => __('Name'),
            Address::FIELD_COMPANY => __('Company'),
            Address::FIELD_STREET => __('Street'),
            Address::FIELD_HOUSE_NUMBER => __('House number'),
            Address::FIELD_FLAT_NUMBER => __('Flat number'),
            Address::FIELD_COVER_FLAT_NUMBER => __('Flat number'),
            Address::FIELD_POSTCODE => __('Postcode'),
            Address::FIELD_CITY => __('City'),
            Address::FIELD_PROVINCE => __('Province'),
            Address::FIELD_PHONE => __('Phone'),
            Address::FIELD_EMAIL => __('E-mail'),
            Address::FIELD_POINT_ID => __('Point'),
            Address::FIELD_COUNTRY => __('Country'),
            PackItem::FIELD_LENGTH => __('Length'),
            PackItem::FIELD_WIDTH => __('Width'),
            PackItem::FIELD_HEIGHT => __('Height'),
            PackItem::FIELD_WEIGHT => __('Weight'),
            PackItem::FIELD_TYPE => __('Type'),
            PackItem::FIELD_AMOUNT => __('Amount'),
            Cod::FIELD_AMOUNT => __('Amount'),
            Cod::FIELD_TYPE => __('Type'),
            Cod::FIELD_RETURN_TYPE => __('Paid out to'),
            Cod::FIELD_BANK_ACCOUNT => __('Bank account'),
            Pickup::FIELD_PICKUP_DATE => __('Date'),
            Pickup::FIELD_PICKUP_TIME_FROM => __('From'),
            Pickup::FIELD_PICKUP_TIME_TO => __('To'),
            Order::FIELD_DESCRIPTION => __('Shipment description'),
            Order::FIELD_INSURANCE => __('Insurance'),
            Order::FIELD_COURIER => __('Carrier'),
            Order::FIELD_SHIPMENT_TYPE => __('Shipment type'),
            Order::FIELD_COURIER_SERVICE => __('Additional services'),
        ];
        // A list's entry comes numbered in brackets, packs[1], or as a part of its own, packs.1.
        $parts = \explode('.', (string)\preg_replace('/\[(\d+)]/', '.$1', $field));
        $group = $groups[$parts[0]] ?? null;
        if ($group === null) {
            return \count($parts) === 1 && isset($names[$field]) ? (string)$names[$field] : $field;
        }
        $rest = \array_slice($parts, 1);
        if ($parts[0] === Order::FIELD_PACKS && isset($rest[0]) && \ctype_digit($rest[0])) {
            // Counted from 1, as on the screen.
            $group = (string)$group . ' ' . ((int)\array_shift($rest) + 1);
        }
        $words = \array_map(static fn(string $part): string => (string)($names[$part] ?? $part), $rest);

        return $words === [] ? (string)$group : $group . ': ' . \implode(' ', $words);
    }

    /**
     * The SDK failure behind the merchant-facing exceptions it was wrapped in.
     */
    private static function unwrap(\Throwable $e): \Throwable
    {
        while ($e instanceof LocalizedException && $e->getPrevious() !== null) {
            $e = $e->getPrevious();
        }

        return $e;
    }

    private function describeWebserviceError(WebserviceException $e): Phrase
    {
        $error = $e->getErrorMessage();
        $described = match ($this->findErrorCode($e)) {
            ApiErrorCodeEnum::BankAccountOwnershipStatementRequired => __(
                'Polkurier takes this bank account number only with your declaration that you hold or co-hold '
                . 'the account. Tick the declaration and save again.',
            ),
            ApiErrorCodeEnum::BankAccountNotVerified => $this->describeUnverified(
                $error->unverifiedBankAccountNumbers ?? [],
            ),
            ApiErrorCodeEnum::BankAccountRequired => __(
                'Polkurier has no bank account on your account. Add one in Polkurier > Settings > Bank accounts '
                . 'to have cash on delivery returned to the cash on delivery balance (money box).',
            ),
            ApiErrorCodeEnum::BankAccountInUse => __(
                'Polkurier keeps this bank account: an active cash on delivery shipment pays out to it.',
            ),
            ApiErrorCodeEnum::BankAccountPendingPayout => __(
                'Polkurier keeps this bank account: a payout from the cash on delivery balance (money box) '
                . 'to it has not been made yet.',
            ),
            ApiErrorCodeEnum::BankAccountDefaultMoneyBoxPayout => __(
                'Polkurier keeps this bank account: payouts from the cash on delivery balance (money box) '
                . 'go to it by default.',
            ),
            ApiErrorCodeEnum::BankAccountLastWithMoneyBoxFunds => __(
                'Polkurier keeps this bank account: it is your last one, and the cash on delivery balance '
                . '(money box) holds money.',
            ),
            ApiErrorCodeEnum::MoneyBoxPayoutInProgress => __(
                'Polkurier is saving another payout from the cash on delivery balance (money box) right now. '
                . 'Try again once it is saved.',
            ),
            default => null,
        };
        if ($described !== null) {
            return $described;
        }
        $fields = $error->validationErrors;

        return $fields
            ? __('Polkurier refused: %1 Check: %2', $error->response, $this->formatFields($fields))
            : __('Polkurier refused: %1', $error->response);
    }

    /**
     * @param array<mixed> $numbers the accounts Polkurier named, as it stores them
     */
    private function describeUnverified(array $numbers): Phrase
    {
        $masked = \array_map(
            static fn(mixed $number): string => BankAccountMapper::maskNumber((string)$number),
            $numbers,
        );

        return $masked !== []
            ? __(
                'Polkurier refused: the bank account the money would be paid out to (%1) is not verified. '
                . 'Declare that you hold the account: open it in Polkurier > Settings > Bank accounts, '
                . 'or in the Polkurier panel under Settings > Bank accounts.',
                \implode(', ', $masked),
            )
            : __(
                'Polkurier refused: the bank account the money would be paid out to is not verified. '
                . 'Declare that you hold the account: open it in Polkurier > Settings > Bank accounts, '
                . 'or in the Polkurier panel under Settings > Bank accounts.',
            );
    }

    /**
     * The SDK's own refusal, each reason in the admin's language. A reason the module has no words
     * for (one the SDK reports only in English, or one a later SDK adds) stays in English.
     *
     * @param list<Violation> $violations
     */
    private function formatViolations(array $violations): string
    {
        $reasons = [];
        foreach ($violations as $violation) {
            $reasons[$violation->path][] = $this->describeViolation($violation);
        }

        return $this->formatFields($reasons);
    }

    /**
     * Why the field was refused, worded to follow its name.
     */
    private function describeViolation(Violation $violation): string
    {
        $parameters = $violation->parameters;

        return (string)match ($violation->code) {
            ValidationErrorCodeEnum::Blank => $this->describeBlank($violation),
            ValidationErrorCodeEnum::NotAnEmail => __('must be an e-mail address'),
            ValidationErrorCodeEnum::NotAPostcode => __('must be a postcode of %1', $parameters['country'] ?? ''),
            ValidationErrorCodeEnum::NotAnOrderNumber => __('must be a Polkurier order number'),
            ValidationErrorCodeEnum::NotAPhoneNumber => __('must be a phone number'),
            ValidationErrorCodeEnum::PhoneNumberTooShort => __(
                'has too few digits (at least %1)',
                $parameters['minimum'] ?? '',
            ),
            ValidationErrorCodeEnum::PhoneNumberTooLong => __(
                'has too many digits (at most %1)',
                $parameters['maximum'] ?? '',
            ),
            ValidationErrorCodeEnum::NotABankAccount => __('must be a bank account number'),
            ValidationErrorCodeEnum::BankAccountBadCharacters => __('may contain only letters and digits'),
            ValidationErrorCodeEnum::BankAccountWrongLength => __(
                'must have %1 characters for %2',
                $parameters['expected'] ?? '',
                $parameters['country'] ?? '',
            ),
            ValidationErrorCodeEnum::BankAccountWrongCountry => __(
                'must be an account of %1',
                $parameters['country'] ?? '',
            ),
            ValidationErrorCodeEnum::BankAccountBadChecksum => __('has a wrong check digit: check the number'),
            ValidationErrorCodeEnum::NotAWholeNumber => __('must be a whole number'),
            ValidationErrorCodeEnum::NotANumber => __('must be a number'),
            ValidationErrorCodeEnum::OutOfRange => $this->describeRange($parameters) ?? $violation->message,
            ValidationErrorCodeEnum::NotAList => __('must be a list'),
            ValidationErrorCodeEnum::EmptyList => __('must have at least one entry'),
            ValidationErrorCodeEnum::WrongType => __('has a value of the wrong type'),
            ValidationErrorCodeEnum::OutOfOrder => isset($parameters['field'])
                ? __('must not exceed %1', $this->getSiblingLabel($violation, $parameters['field']))
                : $violation->message,
            default => $violation->message,
        };
    }

    /**
     * A required field left empty, and what about another field made it required, if anything.
     */
    private function describeBlank(Violation $violation): Phrase
    {
        $field = $violation->parameters['field'] ?? null;
        if ($field === null) {
            return __('must not be empty');
        }
        $label = $this->getSiblingLabel($violation, $field);

        return match ($violation->parameters['condition'] ?? null) {
            'set' => __('is required when %1 is filled in', $label),
            'not_set' => __('is required when %1 is not set', $label),
            'empty' => __('is required when %1 is empty', $label),
            // The value is a code (e.g. "BA"), which says nothing to the merchant.
            'equals' => __('is required for the chosen %1', $label),
            default => __('is required because of %1', $label),
        };
    }

    /**
     * The range a number must be in, from the bounds it has; null without any.
     *
     * @param array<string, scalar> $parameters
     */
    private function describeRange(array $parameters): ?Phrase
    {
        $minimum = $parameters['minimum'] ?? null;
        $maximum = $parameters['maximum'] ?? null;
        $exclusive = !empty($parameters['exclusiveMinimum']);

        return match (true) {
            $minimum !== null && $maximum !== null => $exclusive
                ? __('must be more than %1 and at most %2', $minimum, $maximum)
                : __('must be from %1 to %2', $minimum, $maximum),
            $minimum !== null => $exclusive
                ? __('must be more than %1', $minimum)
                : __('must be at least %1', $minimum),
            $maximum !== null => __('must be at most %1', $maximum),
            default => null,
        };
    }

    /**
     * The label of the field a violation names in its parameters: a wire name beside the refused
     * field, e.g. "return_cod" for "COD.codbankaccount".
     */
    private function getSiblingLabel(Violation $violation, int|float|string|bool $field): string
    {
        $parent = \strrpos($violation->path, '.');

        return $this->getFieldLabel(
            ($parent === false ? '' : \substr($violation->path, 0, $parent + 1)) . $field,
        );
    }

    /**
     * @param array<string, string[]> $errors
     */
    private function formatFields(array $errors): string
    {
        $parts = [];
        foreach ($errors as $field => $messages) {
            $parts[] = $this->getFieldLabel((string)$field) . ' ' . \implode(', ', (array)$messages);
        }

        return \implode('; ', $parts);
    }
}
