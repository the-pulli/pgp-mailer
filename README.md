# PGP Mailing for Symfony Mailer (WIP)

Implements PGP encryption and signing of a Symfony Message via [Crypt_GPG](https://pear.php.net/package/Crypt_GPG/docs/latest/Crypt_GPG/Crypt_GPG.html).

## Installation

```bash
composer require pulli/pgp-mailer
```

## Functions

Supports:

- encrypting a message
- encrypt and sign a message
- only sign a message

## Keys and recipients

- Recipient keys (To and Cc) and, unless `signingKey()` is set, the signing key (From) are looked up in the keyring by the exact address (`<bob@example.com>`). A key whose address merely contains the recipient's (`notbob@example.com`) is not used.
- An encrypted message must not have Bcc recipients: `encrypt()` and `encryptAndSign()` throw a `Pulli\Mime\Exception\BccNotSupportedException`, because every recipient can read the key IDs a message is encrypted to. Send the Bcc recipients their own copy. A message that is only signed may have Bcc.
- A `PGPEncrypter` can be reused for many messages. Each call starts with an empty key list, so a message is encrypted to its own recipients only and signed with its own key only.

## Caveats

The only signing part isn't working on all of my test clients (probably due to some formatting of the line endings).

Working clients so far: 

- [MailMate](https://freron.com)
- [ProtonMail](https://proton.me/mail)
- [mailbox.org](https://mailbox.org/en/)
- [GPG Mail (Apple Mail Plugin)](https://gpgtools.org)

Not working:

- [Canary Mail](https://canarymail.io) (contacted their support to see what the issue is)

## Example file

Can be found [here](https://github.com/the-pulli/pgp-mailer/blob/main/example.php).

## Contributing

Bug reports and pull requests are welcome on GitHub at https://github.com/the-pulli/pgp-mailer.

## License

The package is available as open source under the terms of the [MIT License](https://opensource.org/licenses/MIT).
