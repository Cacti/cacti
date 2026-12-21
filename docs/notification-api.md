# Notification API

Cacti provides a plugin-extensible notification API backed by Symfony
Notifier. The API uses Cacti's existing mail settings for the built-in email
channel, including native mail, sendmail, SMTP, and OAuth2 delivery.

This is an internal PHP API for Cacti core and plugins. It is not an HTTP
endpoint.

## Send a notification

Load the API and pass a subject, content, and one or more recipients:

```php
require_once(CACTI_PATH_LIBRARY . '/api_notification.php');

$sent = api_notification_send(
	'Device unavailable',
	'The core router is not responding.',
	'Operations <ops@example.com>'
);
```

The recipient argument accepts the same email forms as Cacti's mailer, a
Symfony `RecipientInterface`, or a list of Symfony recipients. The function
returns `true` when every selected channel accepts every recipient.

Each channel is delivered on its own, so a failing channel does not stop the
others. Each failure is logged to the `NOTIFIER` facility with its channel
name, and the function returns `false`. To learn what each channel did, pass a
variable for the optional `$delivered` argument. It is set to an array keyed by
channel name; each entry has `delivered` (`true` or `false`) and any details the
channel reported, such as the PagerDuty `dedup_key`:

```php
$sent = api_notification_send($subject, $body, $to, ['email', 'webhook'], $options, delivered: $delivered);

if ($delivered['webhook']['delivered']) {
	$key = $delivered['webhook']['dedup_key'] ?? null;
}
```

Email-specific options preserve the capabilities of Cacti's mailer:

```php
use Symfony\Component\Notifier\Notification\Notification;

api_notification_send(
	'Nightly report',
	'<h1>Report complete</h1>',
	'reports@example.com',
	options: [
		'importance' => Notification::IMPORTANCE_LOW,
		'email' => [
			'html'        => true,
			'text'        => 'Report complete',
			'cc'          => 'audit@example.com',
			'reply_to'    => 'noreply@example.com',
			'attachments' => $attachments,
			'headers'     => ['X-Cacti-Source' => 'reports'],
		],
	]
);
```

Supported email options are `from`, `to`, `cc`, `bcc`, `reply_to`, `html`,
`text`, `attachments`, `headers`, and `expand_ids`.

Symfony calls a channel once per recipient, so passing several recipients
sends several messages. When one message has to reach several people, pass one
recipient and put the rest in the `to` option:

```php
api_notification_send(
	'Devices rebooted',
	$body,
	'first@example.com',
	options: ['email' => ['to' => 'second@example.com,third@example.com']]
);
```

Addresses matching the recipient are dropped, so the recipient is never listed
twice. Matching compares the domain without regard to case and the local part
exactly, because RFC 5321 leaves local part case to the receiving host.

Cores released before this option ignore it and deliver to the recipient only.
Probe for it before joining addresses:

```php
if (function_exists('api_notification_email_supports_multiple_to')
	&& api_notification_email_supports_multiple_to()) {
	// safe to pass the 'to' option
}
```

## Send a webhook

The built-in `webhook` channel posts one JSON request per send to the URL in
the `webhook` options, whatever the number of recipients:

```php
api_notification_send(
	'Device unavailable',
	'The core router is not responding.',
	new Symfony\Component\Notifier\Recipient\NoRecipient(),
	['webhook'],
	[
		'webhook' => [
			'url'    => 'https://hooks.example.com/cacti',
			'format' => 'slack',
			'secret' => $secret,
		],
	]
);
```

Supported webhook options are `url`, `format` (`generic`, `slack` or
`pagerduty`), `timeout` (1 to 30 seconds), `secret` (adds an
`X-Cacti-Signature-256` HMAC-SHA256 header), `event` and `metadata` for the
generic format, and `routing_key`, `event_action`, `dedup_key` and `source`
for PagerDuty.

PagerDuty `event_action` is `trigger` (the default), `acknowledge` or
`resolve`. A trigger sends a `dedup_key` only when you pass one; otherwise
PagerDuty opens a new alert and returns its key, which `$delivered['webhook']['dedup_key']`
reports. Store that key: `acknowledge` and `resolve` must pass the `dedup_key` of
the alert they act on. An empty `source` falls back to the host name.

Requests go through `cacti_http()`, which refuses loopback, private,
link-local and reserved addresses and does not follow redirects. Two settings
under Mail/Reporting/DNS/Proxy, both off by default, widen that:
*Allow Unencrypted Webhooks* accepts `http` URLs, and *Allow Webhooks to
Private Networks* accepts private and loopback addresses. A notification cannot
change either one.

## Add a plugin channel

Plugins can register the `notification_channels` hook. The hook receives and
must return an array keyed by channel name. Each value must implement Symfony's
`ChannelInterface`:

```php
function plugin_name_notification_channels(array $channels) : array {
	$channels['chat'] = new PluginChatChannel();

	return $channels;
}
```

Call the API with the registered channel name and an appropriate Symfony
recipient:

```php
api_notification_send(
	'Device unavailable',
	'The core router is not responding.',
	$recipient,
	['email', 'chat']
);
```

Channel implementations control their own credentials and configuration.
Secrets must remain in Cacti settings or another protected runtime store, not
in notification content or source files.
