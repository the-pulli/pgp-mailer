<?php

namespace Pulli\Mime\Crypto;

use Crypt_GPG;
use Crypt_GPG_BadPassphraseException;
use Crypt_GPG_Exception;
use Crypt_GPG_FileException;
use Crypt_GPG_KeyNotFoundException;
use PEAR_Exception;
use Pulli\Mime\Exception\BccNotSupportedException;
use Pulli\Mime\Helper\PGPSigningPreparer;
use Pulli\Mime\Part\Multipart\PGPEncryptedPart;
use Pulli\Mime\Part\Multipart\PGPSignedPart;
use Pulli\Mime\Part\PGPEncryptedInitializationPart;
use Pulli\Mime\Part\PGPEncryptedMessagePart;
use Pulli\Mime\Part\PGPKeyPart;
use Pulli\Mime\Part\PGPSignaturePart;
use Symfony\Component\Mime\Header\Headers;
use Symfony\Component\Mime\Header\MailboxListHeader;
use Symfony\Component\Mime\Message;
use Symfony\Component\Mime\Part\Multipart\MixedPart;

/*
 * @author PuLLi <the@pulli.dev>
 */
class PGPEncrypter
{
    use PGPSigningPreparer;

    private Crypt_GPG $gpg;

    private Headers $headers;

    private ?string $signingKey = null;

    public string $signature = '';

    public string $signed = '';

    /**
     * @throws Crypt_GPG_FileException
     * @throws PEAR_Exception
     */
    public function __construct(array $options = [])
    {
        $this->gpg = new Crypt_GPG(
            array_merge(
                $options,
                [
                    'cipher-algo' => 'AES256',
                    'digest-algo' => 'SHA512',
                ]
            )
        );
    }

    public function signingKey(string $keyIdentifier): void
    {
        $this->signingKey = $keyIdentifier;
    }

    /**
     * @throws Crypt_GPG_Exception
     * @throws Crypt_GPG_KeyNotFoundException
     * @throws BccNotSupportedException
     */
    public function encrypt(Message $message, bool $attachKey = false): Message
    {
        return $this->encryptWithOrWithoutSigning($message, false, null, $attachKey);
    }

    /**
     * @throws Crypt_GPG_Exception
     * @throws Crypt_GPG_KeyNotFoundException
     * @throws Crypt_GPG_BadPassphraseException
     * @throws BccNotSupportedException
     */
    public function encryptAndSign(Message $message, ?string $passphrase = null, bool $attachKey = false): Message
    {
        return $this->encryptWithOrWithoutSigning($message, true, $passphrase, $attachKey);
    }

    /**
     * @throws Crypt_GPG_Exception
     * @throws Crypt_GPG_KeyNotFoundException
     * @throws Crypt_GPG_BadPassphraseException
     * @throws BccNotSupportedException
     */
    private function encryptWithOrWithoutSigning(Message $message, bool $sign = false, ?string $passphrase = null, bool $attachKey = false): Message
    {
        $this->headers = $message->getHeaders();
        $body = $message->getBody();

        if ($this->getAddresses('bcc') !== []) {
            throw BccNotSupportedException::forEncryptedMessage();
        }

        $this->clearKeys();

        foreach ($this->getRecipients() as $recipient) {
            $this->gpg->addEncryptKey($this->exactAddress($recipient));
        }

        if ($attachKey) {
            $body = $this->attachPublicKey($message);
        }

        if ($sign) {
            $this->gpg->addSignKey($this->determineSigningKey(), $passphrase);
            $body = $this->gpg->encryptAndSign($body->toString());
        } else {
            $body = $this->gpg->encrypt($body->toString());
        }

        $part = new PGPEncryptedPart(
            new PGPEncryptedInitializationPart(),
            new PGPEncryptedMessagePart($body)
        );

        return new Message($this->headers, $part);
    }

    /**
     * @throws Crypt_GPG_Exception
     * @throws Crypt_GPG_KeyNotFoundException
     * @throws Crypt_GPG_BadPassphraseException
     */
    public function sign(Message $message, ?string $passphrase = null, bool $attachKey = false): Message
    {
        $this->headers = $message->getHeaders();
        $body = $message->getBody()->toString();
        $messagePart = $message->getBody();

        $this->clearKeys();

        if ($attachKey) {
            $mixed = $this->attachPublicKey($message);
            $body = $mixed->toString();
            $messagePart = $mixed;
        }
        // TODO: find a way to normalize Message body and pass it along to PGPSignedPart
        $body = $this->prepareMessageForSigning($messagePart, $body);
        $this->signed = $body;

        $this->gpg->addSignKey($this->determineSigningKey(), $passphrase);
        $signature = $this->gpg->sign($body, Crypt_GPG::SIGN_MODE_DETACHED);
        $this->signature = $signature;
        $part = new PGPSignedPart(
            $messagePart,
            new PGPSignaturePart($signature)
        );

        return new Message($this->headers, $part);
    }

    /**
     * @throws Crypt_GPG_Exception
     * @throws Crypt_GPG_KeyNotFoundException
     */
    private function attachPublicKey(Message $message): MixedPart
    {
        $publicKey = $this->gpg->exportPublicKey($this->determineSigningKey());
        $key = new PGPKeyPart($publicKey);

        // TODO: find more elegant way than to create another MixedPart, if Message is already a MixedPart
        return new MixedPart($message->getBody(), $key);
    }

    /**
     * Crypt_GPG keeps the keys of earlier operations. Without this, a reused encrypter would encrypt
     * every message to the recipients of all earlier ones too, and sign with every earlier signing key.
     */
    private function clearKeys(): void
    {
        $this->gpg->clearEncryptKeys();
        $this->gpg->clearSignKeys();
    }

    /**
     * The exact-match form of an address for the key lookup. For gpg, a bare address is a substring
     * pattern: bob@example.com would also find the key of notbob@example.com, and the first match is used.
     */
    private function exactAddress(string $address): string
    {
        return '<' . $address . '>';
    }

    /**
     * To and Cc. An encrypted message with Bcc is refused, see BccNotSupportedException.
     */
    private function getRecipients(): array
    {
        $recipients = [
            $this->getAddresses('to'),
            $this->getAddresses('cc'),
        ];

        return array_merge(...$recipients);
    }

    private function getFrom(): string
    {
        return $this->getAddresses('from')[0];
    }

    private function getAddresses(string $type): array
    {
        $addresses = [];
        $addressType = $this->headers->get($type);
        if ($addressType instanceof MailboxListHeader) {
            foreach ($addressType->getAddresses() as $address) {
                $addresses[] = $address->getAddress();
            }
        }

        return $addresses;
    }

    private function determineSigningKey(): string
    {
        return $this->signingKey ?? $this->exactAddress($this->getFrom());
    }
}
