<?php
declare(strict_types = 1);
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
*/

use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Component\Mime\Part\File;

/**
 * The message Cacti prepares for either transport. Plugins call mailer() or send_mail().
 *
 * @internal
 */
final class CactiMailer {
	/** @var array<string, list<Address>> */
	private array $addresses = [];
	private array $labels    = [];
	private array $parts     = [];

	private function __construct(
		private string $subject,
		private string $body,
		private string $text,
		private readonly array $headers,
		private readonly bool $html
	) {
	}

	/** Apply Cacti settings and placeholders before rendering the message. */
	public static function prepare(array|string $from, array|string $to, null|array|string $cc,
		null|array|string $bcc, null|array|string $replyto, string $subject, string $body,
		string $text, null|array|string $attachments, array $headers, bool $html, bool $expandIds) : self|string {
		if (str_contains($subject, '|date_time|')) {
			$date = read_config_option('date');
			$time = !empty($date) ? strtotime($date) : time();

			$subject = str_replace('|date_time|', date(CACTI_DATE_TIME_FORMAT, (int) $time), $subject);
		}

		$mail = new self($subject, $body, $text, $headers, $html);
		$from = parse_email_details($from, 1);

		if (empty($from['name'])) {
			$from['name'] = (string) read_config_option('settings_from_name');
		}

		if (empty($from['email'])) {
			$from['email'] = read_config_option('settings_from_email');
		}

		if (empty($from['email'])) {
			$from['email'] = 'Cacti@' . ($_SERVER['HOSTNAME'] ?? 'cacti.net');

			if (empty($from['name'])) {
				$from['name'] = 'Cacti';
			}
		}

		$groups = [
			'from'    => [$from],
			'to'      => parse_email_details($to),
			'cc'      => parse_email_details($cc),
			'bcc'     => parse_email_details($bcc),
			'replyto' => parse_email_details($replyto),
		];

		foreach ($groups as $group => $entries) {
			$valid = true;
			$label = add_email_details($entries, $valid, static function (string $address, string $name) use ($mail, $group) : bool {
				$mail->addresses[$group][] = new Address($address, $name);

				return true;
			});

			if (!$valid) {
				return record_mailer_error($label, '');
			}

			if ($group !== 'bcc') {
				$mail->labels[$group] = $label;
			}
		}

		if (empty($mail->addresses['to']) && empty($mail->addresses['cc']) && empty($mail->addresses['bcc'])) {
			cacti_log('ERROR: No recipient address set!!', false, 'MAILER');
			cacti_debug_backtrace('MAILER ERROR');

			return __('Mailer Error: No recipient address set!!<br>If using the <i>Test Mail</i> link, please set the <b>Alert e-mail</b> setting.');
		}

		$substitutions = [
			'<SUBJECT>' => $subject,
			'<TO>'      => $mail->labels['to'],
			'<CC>'      => $mail->labels['cc'],
			'<FROM>'    => $mail->labels['from'],
			'<REPLYTO>' => $mail->labels['replyto'],
		];

		$mail->body = text_substitute($body, true, $expandIds, $substitutions);
		$mail->text = text_substitute($text, false, $expandIds, $substitutions);

		try {
			$mail->expandGraphs((array) $attachments);
		} catch (Throwable $e) {
			return __('Error attaching file: %s', $e->getMessage());
		}

		if ($html) {
			$mail->body .= '<br>';
		}

		if ($mail->text === '') {
			$mail->text = strip_tags(str_ireplace(['<br>', '<br />', '</br>'], "\n", $mail->body));

			if ($html) {
				$mail->text = html_entity_decode($mail->text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
			}
		}

		$width = read_config_option('settings_wordwrap');
		$width = $width == '' || $width < 0 ? 76 : min(9999, (int) $width);

		if ($width > 0) {
			$mail->text = wordwrap($mail->text, $width);
		}

		return $mail;
	}

	/** Keep explicit attachment disposition even when the report includes a matching graph tag. */
	private function expandGraphs(array $attachments) : void {
		$generic = str_contains($this->body, '<GRAPH>');
		$graphs  = $generic || str_contains($this->body, '<GRAPH:');

		foreach ($attachments as $attachment) {
			if (!is_array($attachment)) {
				$attachment = ['attachment' => $attachment];
			}

			if (empty($attachment['attachment'])) {
				continue;
			}

			$data = (string) $attachment['attachment'];

			if (is_base64_encoded($data)) {
				$data = (string) base64_decode($data, true);
			}

			// Binary graph data may contain NUL bytes, which cannot appear in a path.
			$file = !str_contains($data, "\0") && @is_file($data);

			if ($file && !is_readable($data)) {
				throw new RuntimeException($data);
			}

			$inline = ($attachment['inline'] ?? ($graphs ? 'inline' : 'attachment')) === 'inline';
			$cid    = $graphs && $inline ? getmypid() . '_' . count($this->parts) . '@localhost' : null;

			if ($graphs) {
				$tag   = $generic ? '<GRAPH>' : '<GRAPH:' . ($attachment['local_graph_id'] ?? '') . ':' . ($attachment['timespan'] ?? '') . '>';
				$image = $generic ? "<br><br><img src='cid:$cid'>" : "<img src='cid:$cid' >";

				$this->body = str_replace($tag, $inline ? $image : '', $this->body);
			}

			$this->parts[] = [
				'data'     => $data,
				'file'     => $file,
				'name'     => !empty($attachment['filename']) ? $attachment['filename'] : ($file ? $data : ''),
				'type'     => !empty($attachment['mime_type']) ? $attachment['mime_type'] : null,
				'inline'   => $inline,
				'cid'      => $cid,
			];
		}
	}

	/** Compose both SMTP variants and the local delivery methods with the same MIME writer. */
	public function render(Email $message) : void {
		$message->from(...$this->addresses['from']);
		$message->to(...($this->addresses['to'] ?? []));
		$message->cc(...($this->addresses['cc'] ?? []));
		$message->bcc(...($this->addresses['bcc'] ?? []));
		$message->replyTo(...($this->addresses['replyto'] ?? []));
		$message->subject($this->subject);

		foreach ($this->parts as $part) {
			$data = $part['file'] ? new File($part['data']) : $part['data'];
			$mime = new DataPart($data, $part['name'], $part['type']);

			if ($part['inline']) {
				$mime->asInline();
			}

			if ($part['cid'] !== null) {
				$mime->setContentId($part['cid']);
			}

			$message->addPart($mime);
		}

		foreach ($this->headers as $name => $value) {
			$message->getHeaders()->addTextHeader($name, $value);
		}

		if ($this->html) {
			$message->html($this->body);
		}

		if (!$this->html || $this->text !== '') {
			$message->text($this->text);
		}
	}

	/** Only the delivery envelope needs the private recipient addresses. */
	public function logDetails() : array {
		return [$this->labels['from'], $this->labels['to'], $this->labels['cc'], $this->subject];
	}
}
