<?php
/**
 * Copyright (c) 2026 Polkurier.pl
 * Licensed under the MIT License, see LICENSE.md
 */
declare(strict_types=1);

namespace Polkurier\Shipping\Model\Admin;

use Magento\Framework\Message\ManagerInterface;
use Magento\Framework\Phrase;
use Polkurier\Webservice\Dto\Response\TwoFactorToken;
use Polkurier\Webservice\Enum\TwoFactorToken\TwoFactorTransportTypeEnum;

/**
 * Collects everything an admin action has to report into one message, however many things the
 * action did. The parts are shown together, in order, at the most severe level among them. An
 * action gathers its parts here and sends them once, so the admin gets one flash per action rather
 * than one per row or per step.
 */
class FlashMessageCollector
{
    private const int SUCCESS = 0;
    private const int NOTICE = 1;
    private const int WARNING = 2;
    private const int ERROR = 3;

    /**
     * @var string[]
     */
    private array $parts = [];

    private int $level = self::SUCCESS;

    public function addSuccess(Phrase|string $text): self
    {
        return $this->add($text, self::SUCCESS);
    }

    public function addNotice(Phrase|string $text): self
    {
        return $this->add($text, self::NOTICE);
    }

    public function addWarning(Phrase|string $text): self
    {
        return $this->add($text, self::WARNING);
    }

    public function addError(Phrase|string $text): self
    {
        return $this->add($text, self::ERROR);
    }

    /**
     * Adds the one message, if there is anything to say, and starts over.
     */
    public function send(ManagerInterface $messages): void
    {
        if ($this->parts === []) {
            return;
        }
        // The parts are translated already, or come from Polkurier: shown as they are.
        $text = \implode(' ', $this->parts);
        match ($this->level) {
            self::ERROR => $messages->addErrorMessage($text),
            self::WARNING => $messages->addWarningMessage($text),
            self::NOTICE => $messages->addNoticeMessage($text),
            default => $messages->addSuccessMessage($text),
        };
        $this->parts = [];
        $this->level = self::SUCCESS;
    }

    /**
     * Says where a confirmation code was sent and until when it's valid. "Where" is the name of the
     * method Polkurier sent it by: a partly masked phone number or e-mail address. An authenticator
     * app is sent nothing: the admin is told to take the code from the app, by its name.
     */
    public static function formatCodeSent(TwoFactorToken $token): string
    {
        $where = \trim((string)$token->transportMethod?->name) ?: \trim($token->phoneNumber);
        $until = $token->expiresAt?->format('H:i');
        if ($token->transportMethod?->type === TwoFactorTransportTypeEnum::Authenticator) {
            $app = \trim($token->transportMethod->name) ?: (string)__('your authenticator app');

            return $until !== null
                ? (string)__('Enter the code from %1; valid until %2.', $app, $until)
                : (string)__('Enter the code from %1.', $app);
        }

        return match (true) {
            $until === null => $where !== '' ? (string)__('Code sent to %1.', $where) : (string)__('Code sent.'),
            $where !== '' => (string)__('Code sent to %1; valid until %2.', $where, $until),
            default => (string)__('Code sent; valid until %1.', $until),
        };
    }

    private function add(Phrase|string $text, int $level): self
    {
        $text = \trim((string)$text);
        if ($text !== '') {
            $this->parts[] = $text;
            $this->level = \max($this->level, $level);
        }

        return $this;
    }
}
