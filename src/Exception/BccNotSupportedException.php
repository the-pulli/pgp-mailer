<?php

namespace Pulli\Mime\Exception;

use LogicException;

/*
 * @author PuLLi <the@pulli.dev>
 */
class BccNotSupportedException extends LogicException
{
    public static function forEncryptedMessage(): self
    {
        return new self(
            'An encrypted message cannot have Bcc recipients: every recipient can read the key IDs the message '
            . 'is encrypted to, which would disclose them. Send the Bcc recipients their own encrypted copy.'
        );
    }
}
