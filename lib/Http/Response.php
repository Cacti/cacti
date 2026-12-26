<?php
/*
 +-------------------------------------------------------------------------+
 | Copyright (C) 2004-2026 The Cacti Group                                 |
 |                                                                         |
 | This program is free software; you can redistribute it and/or           |
 | modify it under the terms of the GNU General Public License             |
 | as published by the Free Software Foundation; either version 2          |
 | of the License, or (at your option) any later version.                  |
 |                                                                         |
 | This program is distributed in the hope that it will be useful,         |
 | but WITHOUT ANY WARRANTY; without even the implied warranty of          |
 | MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the           |
 | GNU General Public License for more details.                            |
 +-------------------------------------------------------------------------+
 | Cacti: The Complete RRDtool-based Graphing Solution                     |
 +-------------------------------------------------------------------------+
 */

declare(strict_types = 1);

namespace Cacti\Http;

/**
 * Cacti-idiomatic immutable HTTP response value object.
 */
final class Response {
	private int $status;

	/** @var array<string, string> */
	private array $headers;

	private string $body;

	/**
	 * @param array<string, string> $headers
	 */
	public function __construct(string $body = '', int $status = 200, array $headers = []) {
		$this->body    = $body;
		$this->status  = $status;
		$this->headers = $headers;
	}

	/**
	 * @param array<string, string> $headers
	 */
	public static function text(string $body, int $status = 200, array $headers = []) : self {
		$headers += ['Content-Type' => 'text/plain; charset=UTF-8'];

		return new self($body, $status, $headers);
	}

	/**
	 * @param array<string, string> $headers
	 */
	public static function json(mixed $data, int $status = 200, array $headers = []) : self {
		$encoded = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
		$headers += ['Content-Type' => 'application/json'];

		return new self($encoded, $status, $headers);
	}

	/**
	 * @param array<string, string> $headers
	 */
	public static function empty(int $status = 204, array $headers = []) : self {
		return new self('', $status, $headers);
	}

	public function withStatus(int $status) : self {
		$clone         = clone $this;
		$clone->status = $status;

		return $clone;
	}

	public function withHeader(string $name, string $value) : self {
		$clone                 = clone $this;
		$clone->headers[$name] = $value;

		return $clone;
	}

	public function status() : int {
		return $this->status;
	}

	/**
	 * @return array<string, string>
	 */
	public function headers() : array {
		return $this->headers;
	}

	public function header(string $name) : ?string {
		foreach ($this->headers as $k => $v) {
			if (strcasecmp($k, $name) === 0) {
				return $v;
			}
		}

		return null;
	}

	public function body() : string {
		return $this->body;
	}

	public function send() : void {
		if (!headers_sent()) {
			http_response_code($this->status);

			foreach ($this->headers as $name => $value) {
				header($name . ': ' . $value);
			}
		}

		print $this->body;
	}
}
