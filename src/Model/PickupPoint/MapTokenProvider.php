<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\PickupPoint;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\ObjectManager\ResetAfterRequestInterface;
use Polkurier\Shipping\Api\PolkurierClientInterface;
use Polkurier\Shipping\Enum\Cache\CacheTagEnum;
use Polkurier\Shipping\Logger\Logger;
use Polkurier\Shipping\Model\Cache\Type as PolkurierCache;
use Polkurier\Shipping\Model\Sdk\AccountCache;
use Polkurier\Shipping\Model\Sdk\ErrorMessageResolver;
use Polkurier\Webservice\Exception\Exception as PolkurierException;

/**
 * The token the pickup point widget needs, shared by all customers of an account.
 *
 * Tokens live four hours and old ones keep working, so one is cached for a little less: a page that
 * keeps one asks for a fresh one before it runs out (getExpiry()).
 * Checkout asks for it with every rate estimate, so a failed or empty answer is remembered for a
 * moment too, and the API isn't asked again with every keystroke of an address. A failure is logged
 * once, when Polkurier is asked.
 */
class MapTokenProvider implements ResetAfterRequestInterface
{
    /**
     * How long a token is cached: less than the four hours it works for.
     */
    public const int CACHE_LIFETIME = 3 * 3600;

    /**
     * Stands for an empty token among the remembered failures.
     */
    private const string NO_TOKEN = '-';

    /**
     * Tokens already given in this request, by cache key.
     *
     * @var array<string, string>
     */
    private array $answers = [];

    /**
     * Why the token couldn't be had a moment ago, described for the merchant, by cache key.
     *
     * @var array<string, string>
     */
    private array $failed = [];

    public function __construct(
        private readonly PolkurierClientInterface $polkurierClient,
        private readonly PolkurierCache $polkurierCache,
        private readonly ErrorMessageResolver $errorMessageResolver,
        private readonly AccountCache $accountCache,
        private readonly Logger $logger,
    ) {}

    /**
     * @return string empty when Polkurier gives no token
     * @throws LocalizedException
     */
    public function getToken(): string
    {
        $key = $this->accountCache->buildKey('map_token');
        if (isset($this->answers[$key])) {
            return $this->answers[$key];
        }
        if (isset($this->failed[$key])) {
            $this->throwFailure($key, $this->failed[$key]);
        }
        $cached = $this->polkurierCache->load($key);
        if (\is_string($cached) && $cached !== '') {
            return $this->answers[$key] = $cached;
        }
        $failure = $this->polkurierCache->loadFailure($key);
        if ($failure === self::NO_TOKEN) {
            return $this->answers[$key] = '';
        }
        if ($failure !== null) {
            $this->throwFailure($key, $failure);
        }

        try {
            $token = $this->polkurierClient->getGeo()->getMapToken()->token;
        } catch (PolkurierException $e) {
            $this->logger->warning('Pickup point map token unavailable', ['exception' => $e]);
            $reason = (string)$this->errorMessageResolver->createPhrase($e);
            $this->polkurierCache->saveFailure($key, $reason, CacheTagEnum::MapToken);
            $this->throwFailure($key, $reason, $e);
        }
        if ($token !== '') {
            $this->polkurierCache->save($token, $key, [CacheTagEnum::MapToken->value], self::CACHE_LIFETIME);
        } else {
            $this->polkurierCache->saveFailure($key, self::NO_TOKEN, CacheTagEnum::MapToken);
        }

        return $this->answers[$key] = $token;
    }

    /**
     * When the token from getToken() stops working, as a Unix timestamp: the expiry of that JWT, or
     * 0 when there's no token.
     *
     * @throws LocalizedException
     */
    public function getExpiry(): int
    {
        $parts = \explode('.', $this->getToken());
        if (\count($parts) === 3) {
            $claims = \json_decode((string)\base64_decode(\strtr($parts[1], '-_', '+/'), true), true);
            if (\is_array($claims) && \is_numeric($claims['exp'] ?? null)) {
                return (int)$claims['exp'];
            }
        }

        return 0;
    }

    /**
     * The token and when it runs out, for a page to open the map with; empty and 0 when it can't be
     * obtained.
     *
     * @return array{token: string, expires: int}
     */
    public function getTokenWithExpiry(): array
    {
        try {
            return ['token' => $this->getToken(), 'expires' => $this->getExpiry()];
        } catch (LocalizedException) {
            return ['token' => '', 'expires' => 0];
        }
    }

    public function _resetState(): void
    {
        $this->answers = [];
        $this->failed = [];
    }

    /**
     * Remembers the failure for the rest of the request, and reports it.
     *
     * @param string $reason described for the merchant
     *
     * @throws LocalizedException
     */
    private function throwFailure(string $key, string $reason, ?\Exception $cause = null): never
    {
        $this->failed[$key] = $reason;

        throw new LocalizedException(__('%1', $reason), $cause);
    }
}
