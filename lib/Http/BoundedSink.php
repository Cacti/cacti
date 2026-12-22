<?php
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

declare(strict_types = 1);

namespace Cacti\Http;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/**
 * A response body sink that stops a transfer once it holds a given number of
 * bytes.
 *
 * Pass it as the sink option, and checkDeclaredLength() as the on_headers
 * option, so a body that announces its size is refused before it is read and
 * one that does not is cut off as it arrives. A write past the limit stores
 * nothing and reports no bytes written, which makes cURL abandon the transfer.
 */
final class BoundedSink implements StreamInterface {
	use StreamDecoratorTrait;

	private StreamInterface $stream;

	private bool $exceeded = false;

	/**
	 * @param int $maxBytes The largest body accepted, in bytes as sent.
	 */
	public function __construct(private readonly int $maxBytes) {
		$this->stream = Utils::streamFor(Utils::tryFopen('php://temp', 'r+'));
	}

	public function write($string) : int {
		if ($this->exceeded || (int) $this->stream->getSize() + strlen($string) > $this->maxBytes) {
			$this->exceeded = true;

			return 0;
		}

		return $this->stream->write($string);
	}

	/**
	 * Refuse a response whose Content-Length is over the limit.
	 *
	 * @param mixed $response The response. Guzzle's mock handler passes a queued
	 *                        failure here too, which has no length to check.
	 *
	 * @throws \LengthException When the declared length is over the limit.
	 */
	public function checkDeclaredLength(mixed $response) : void {
		if (!$response instanceof ResponseInterface) {
			return;
		}

		$length = $response->getHeaderLine('Content-Length');

		if (ctype_digit($length) && (strlen(ltrim($length, '0')) > 18 || (int) $length > $this->maxBytes)) {
			$this->exceeded = true;

			throw new \LengthException('Response exceeds ' . $this->maxBytes . ' bytes');
		}
	}

	/**
	 * Whether the body went over the limit.
	 */
	public function exceeded() : bool {
		return $this->exceeded;
	}
}
