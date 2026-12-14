<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\Sync;

use Magento\Framework\Exception\LocalizedException;

/**
 * What a synchronization of one or more kinds of entry came to: a summary line per kind that ran,
 * and a line per kind that failed. Each failure was logged where it happened.
 */
readonly class SyncReport
{
    /**
     * @param string[] $summaries
     * @param string[] $failures
     * @param \Exception|null $lastFailure the cause of the last line in $failures
     */
    public function __construct(
        private array $summaries,
        private array $failures,
        private ?\Exception $lastFailure = null,
    ) {}

    /**
     * @return string[] the summaries, then the failures
     */
    public function getLines(): array
    {
        return \array_merge($this->summaries, $this->failures);
    }

    /**
     * Whether every kind asked for failed.
     */
    public function isFailed(): bool
    {
        return $this->summaries === [] && $this->failures !== [];
    }

    /**
     * @throws LocalizedException when every kind asked for failed, listing the failures
     */
    public function assertSucceeded(): void
    {
        if ($this->isFailed()) {
            throw new LocalizedException(
                __('Synchronization with Polkurier failed. %1', \implode(' ', $this->failures)),
                $this->lastFailure,
            );
        }
    }
}
