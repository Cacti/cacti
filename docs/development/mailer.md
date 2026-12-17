# Mail delivery in Cacti 2.0

Plugins continue to call `send_mail()` or `mailer()` after Cacti bootstrap.
Both return an empty string on successful submission and a diagnostic string
on failure. A successful submission does not guarantee delivery to the inbox.

## Plugin examples

These examples assume the caller has authorized the recipients and the
message content. The configured sender is used when omitted by `send_mail()`.

```php
$error = send_mail(to: 'user@example.org', from: 'sender@example.org', subject: 'Notice', body: 'Hello');
```

For inline images, match each graph's ID and timespan to a tag in the HTML
body. Pass PNG bytes or their base64 encoding. Give a file such as the CSV
an explicit attachment disposition when the message contains graphs.

```php
$parts = [
    ['attachment' => $png1, 'filename' => 'a.png', 'mime_type' => 'image/png', 'local_graph_id' => 1, 'timespan' => 2, 'inline' => 'inline'],
    ['attachment' => base64_encode($png2), 'filename' => 'b.png', 'mime_type' => 'image/png', 'local_graph_id' => 3, 'timespan' => 2, 'inline' => 'inline'],
    ['attachment' => $file, 'filename' => 'report.csv', 'mime_type' => 'text/csv', 'inline' => 'attachment'],
];

$error = mailer('from@example.org', ['ops@example.org' => 'Operations'],
    'copy@example.org', 'hidden@example.org', 'reply@example.org', 'Report |date_time|',
    '<h1>Report</h1><GRAPH:1:2><GRAPH:3:2>', 'Report text', $parts, ['X-Test' => 'Report']);
```

Bcc recipients receive the message through the envelope. The transmitted MIME
headers and the delivery summary omit the Bcc list. The caller must select
graphs and files visible to the current user and collector. Neither helper
performs authorization or fetches data from other collectors. Sending runs
synchronously. Bound report size and recipient counts to the relay limits and
the sending PHP process's available memory. Encoded input and inline bytes can
remain in memory while composing the message.

## Evaluating cURL

The default transport remains Symfony Mailer. PHP mail and Sendmail use the
existing local transports. Keep the Composer dependencies installed, including
Symfony Mailer and Mime. No schema or mail settings migration is needed.

For an isolated SMTP or OAuth2 trial, add this line to `include/config.php`
on the sending installation.

```php
$config['smtp_transport'] = 'curl';
```

The selected runtime checks its own PHP cURL extension on each SMTP send.
Check the web runtime with Test Mail and the poller runtime with a scheduled
report sent to the same test sink. A successful CLI check alone cannot confirm
the web configuration. Test Mail's optional connection probe continues to use
Symfony. The actual submission uses the selected backend.

| Existing security setting | Required cURL capabilities |
| --- | --- |
| None | SMTP |
| TLS | SMTP and TLS, with STARTTLS required before authentication |
| SSL | SMTPS and TLS, encrypted from connection setup |

The pilot has only been checked with ASCII local parts. Verify SMTPUTF8 support
with your relay and cURL build before using internationalized addresses.

Use an encrypted mode with authentication. Ensure the relay certificate is
trusted by each runtime. OAuth2 uses the configured Cacti provider to refresh
the token and requires SMTP XOAUTH2 support. The cURL transport streams Symfony
Mime output and applies the SMTP timeout to the entire transfer. Symfony uses
a socket timeout. The default is five seconds for missing or invalid values,
and the configurable range is one through 300 seconds.

A refused recipient stops submission before the body. An explicit negative
reply after DATA is a rejection. When the final acknowledgement is lost,
delivery is uncertain. Check the relay logs before retrying to avoid duplicate
messages. There is no automatic retry through a second backend.

For rollback, remove the setting and reload long-running senders. This affects
future submissions only. Before considering a default change, separately
verify provider accounts, client rendering, clean installs and upgrades.

## Loopback tests

Run the following from a development checkout with the locked dependencies.
The SMTP fixture uses one ephemeral loopback listener per submission and
temporary TLS certificates. Authentication uses synthetic values.

```sh
php include/vendor/bin/pest --configuration=tests/phpunit.xml tests/Unit/Core/Mailer tests/Integration/MailerBinaryAttachmentTest.php tests/Integration/MailerSmtpTest.php
```
