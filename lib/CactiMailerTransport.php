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

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/** Once DATA has been sent, a lost reply is not evidence that retrying is safe. */
class CactiSmtpTransport extends EsmtpTransport {
	public static function unknownHandoff(?Throwable $previous = null) : TransportException {
		return new TransportException(__('SMTP delivery is uncertain. Check the relay before resending.'), 0, $previous);
	}

	/**
	 * @param int[] $codes
	 */
	public function executeCommand(string $command, array $codes) : string {
		try {
			return parent::executeCommand($command, $codes);
		} catch (TransportExceptionInterface $e) {
			if ($command === "\r\n.\r\n" && ($e->getCode() < 400 || $e->getCode() >= 600)) {
				throw self::unknownHandoff($e);
			}

			throw $e;
		}
	}
}

/** Enforce STARTTLS during EHLO, before authentication. The socket's implicit TLS flag stays false. */
class CactiRequireTlsEsmtpTransport extends CactiSmtpTransport {
	public function start() : void {
		$this->setRequireTls(true);
		parent::start();
	}
}

/** Do not opportunistically upgrade when the administrator explicitly selected none. */
class CactiNoTlsEsmtpTransport extends CactiSmtpTransport {
	public function start() : void {
		$this->setAutoTls(false);
		parent::start();
	}
}
