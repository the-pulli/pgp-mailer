<?php

declare(strict_types=1);

namespace Tests\Crypto;

use Crypt_GPG;
use Crypt_GPG_KeyGenerator;
use Crypt_GPG_KeyNotFoundException;
use Crypt_GPG_SubKey;
use PHPUnit\Framework\Attributes\CoversClass;
use Pulli\Mime\Crypto\PGPEncrypter;
use Pulli\Mime\Exception\BccNotSupportedException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Message;

#[CoversClass(PGPEncrypter::class)]
final class PGPEncryptorTest extends TestCase
{
    private Crypt_GPG $gpg;

    private Email $email;

    private PGPEncrypter $encrypter;

    private string $homedir;

    public function setUp(): void
    {
        parent::setUp();
        // A keyring of its own, so the tests neither read nor change the keys of the user running them.
        $this->homedir = sys_get_temp_dir() . '/pgp-' . bin2hex(random_bytes(4));
        mkdir($this->homedir, 0700);
        $this->gpg = new Crypt_GPG(['homedir' => $this->homedir]);
        $this->gpg->importKeyFile(__DIR__ . '/../Fixtures/_data/pgp.asc');
        $this->email = (new Email())
            ->from(new Address('pgp@pulli.dev', 'PuLLi'))
            ->to(new Address('pgp@pulli.dev', 'PuLLi'))
            ->text("Hello there!\n\nHow are you?")
            ->subject('PGP Mail');
        $this->encrypter = new PGPEncrypter(['homedir' => $this->homedir]);
    }

    public function tearDown(): void
    {
        exec('gpgconf --homedir ' . escapeshellarg($this->homedir) . ' --kill all 2>/dev/null');
        $this->removeDirectory($this->homedir);
        parent::tearDown();
    }

    public function testEncrypting()
    {
        $encrypted = ($this->encrypter->encrypt($this->email))->toString();
        $this->assertStringContainsString('-----BEGIN PGP MESSAGE-----', $encrypted);
        $this->assertStringContainsString('-----END PGP MESSAGE-----', $encrypted);
    }

    public function testEncryptingAndSigning()
    {
        $encrypted = ($this->encrypter->encryptAndSign($this->email, 'test1234'))->toString();
        $this->assertStringContainsString('-----BEGIN PGP MESSAGE-----', $encrypted);
        $this->assertStringContainsString('-----END PGP MESSAGE-----', $encrypted);
        $this->assertStringNotContainsString('-----BEGIN PGP SIGNATURE-----', $encrypted);
        $this->assertStringNotContainsString('-----END PGP SIGNATURE-----', $encrypted);
    }

    public function testSigning()
    {
        $this->encrypter->sign($this->email, 'test1234');
        $this->assertStringContainsString('-----BEGIN PGP SIGNATURE-----', $this->encrypter->signature);
        $this->assertStringContainsString('-----END PGP SIGNATURE-----', $this->encrypter->signature);

        $key = $this->gpg->verify($this->encrypter->signed, $this->encrypter->signature);
        $this->assertCount(1, $key);
        $this->assertEquals('pgp@pulli.dev', $key[0]->getUserId()->getEmail());
    }

    public function testAReusedEncrypterEncryptsOnlyToTheRecipientsOfTheCurrentMessage()
    {
        $this->generateKey('alice@example.org');
        $this->generateKey('bob@example.org');

        $this->encrypter->encrypt($this->mailTo('alice@example.org'));
        $second = $this->encrypter->encrypt($this->mailTo('bob@example.org'));

        $this->assertStringContainsString('Second message', $this->gpg->decrypt($this->ciphertext($second)));

        // Only Alice's private key is left: the second message must not be readable with it.
        $this->gpg->deletePrivateKey('<bob@example.org>');

        $this->expectException(Crypt_GPG_KeyNotFoundException::class);
        $this->gpg->decrypt($this->ciphertext($second));
    }

    public function testAReusedEncrypterSignsOnlyWithTheKeyOfTheCurrentMessage()
    {
        $this->generateKey('alice@example.org');

        $this->encrypter->sign($this->mailTo('pgp@pulli.dev', 'alice@example.org'));
        $this->encrypter->sign($this->email, 'test1234');

        $signatures = $this->gpg->verify($this->encrypter->signed, $this->encrypter->signature);
        $this->assertCount(1, $signatures);
        $this->assertEquals('pgp@pulli.dev', $signatures[0]->getUserId()->getEmail());
    }

    public function testASignedAndEncryptedMessageCarriesOnlyTheCurrentSignature()
    {
        $this->generateKey('alice@example.org');

        $this->encrypter->encryptAndSign($this->mailTo('pgp@pulli.dev', 'alice@example.org'));
        $second = $this->encrypter->encryptAndSign($this->email, 'test1234');

        $this->gpg->addDecryptKey('<pgp@pulli.dev>', 'test1234');
        $result = $this->gpg->decryptAndVerify($this->ciphertext($second));

        $this->assertCount(1, $result['signatures']);
        $this->assertEquals('pgp@pulli.dev', $result['signatures'][0]->getUserId()->getEmail());
    }

    public function testTheRecipientKeyIsFoundByTheExactAddress()
    {
        // gpg takes a bare address as a substring pattern and Crypt_GPG uses the first match,
        // so the look-alike key is created first.
        $this->generateKey('notbob@example.org');
        $this->generateKey('bob@example.org');

        $encrypted = $this->encrypter->encrypt($this->mailTo('bob@example.org'));

        $this->gpg->deletePrivateKey('<notbob@example.org>');

        $this->assertStringContainsString('Second message', $this->gpg->decrypt($this->ciphertext($encrypted)));
    }

    public function testTheSigningKeyIsFoundByTheExactSenderAddress()
    {
        $this->generateKey('notalice@example.org');
        $this->generateKey('alice@example.org');

        $this->encrypter->sign($this->mailTo('pgp@pulli.dev', 'alice@example.org'));

        $signatures = $this->gpg->verify($this->encrypter->signed, $this->encrypter->signature);
        $this->assertCount(1, $signatures);
        $this->assertEquals('alice@example.org', $signatures[0]->getUserId()->getEmail());
    }

    public function testAnEncryptedMessageWithBccIsRefused()
    {
        $this->email->bcc('hidden@example.org');

        $this->expectException(BccNotSupportedException::class);
        $this->expectExceptionMessage('Bcc');
        $this->encrypter->encrypt($this->email);
    }

    public function testASignedAndEncryptedMessageWithBccIsRefused()
    {
        $this->email->bcc('hidden@example.org');

        $this->expectException(BccNotSupportedException::class);
        $this->encrypter->encryptAndSign($this->email, 'test1234');
    }

    public function testASignedMessageMayHaveBcc()
    {
        $this->email->bcc('hidden@example.org');

        $this->encrypter->sign($this->email, 'test1234');

        $this->assertCount(1, $this->gpg->verify($this->encrypter->signed, $this->encrypter->signature));
    }

    public function testSigningAMultipartMessageKeepsTheSignatureValid()
    {
        $this->email->html('<p>Hello there!</p>');

        $this->encrypter->sign($this->email, 'test1234');

        $signatures = $this->gpg->verify($this->encrypter->signed, $this->encrypter->signature);
        $this->assertCount(1, $signatures);
        $this->assertTrue($signatures[0]->isValid());
        $this->assertStringNotContainsString("\r\r", $this->encrypter->signed);
    }

    private function mailTo(string $to, string $from = 'pgp@pulli.dev'): Email
    {
        return (new Email())
            ->from($from)
            ->to($to)
            ->text('Second message')
            ->subject('PGP Mail');
    }

    private function ciphertext(Message $message): string
    {
        preg_match('/-----BEGIN PGP MESSAGE-----.*-----END PGP MESSAGE-----/s', $message->toString(), $matches);

        return str_replace("\r\n", "\n", $matches[0] ?? '');
    }

    private function generateKey(string $email): void
    {
        (new Crypt_GPG_KeyGenerator(['homedir' => $this->homedir]))
            ->setKeyParams(Crypt_GPG_SubKey::ALGORITHM_RSA, 2048)
            ->setSubKeyParams(Crypt_GPG_SubKey::ALGORITHM_RSA, 2048)
            ->generateKey('Test', $email);
    }

    private function removeDirectory(string $directory): void
    {
        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            is_dir($path) && ! is_link($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($directory);
    }
}
