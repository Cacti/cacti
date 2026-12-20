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

namespace Cacti\Psr;

use GuzzleHttp\Psr7\HttpFactory as GuzzleHttpFactory;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Message\UriInterface;

/**
 * PSR-17 HTTP factory facade for Cacti.
 */
final class HttpFactory implements
	RequestFactoryInterface,
	ResponseFactoryInterface,
	ServerRequestFactoryInterface,
	StreamFactoryInterface,
	UploadedFileFactoryInterface,
	UriFactoryInterface {
	private GuzzleHttpFactory $inner;

	public function __construct() {
		$this->inner = new GuzzleHttpFactory();
	}

	public function createRequest(string $method, mixed $uri) : RequestInterface {
		return $this->inner->createRequest($method, $uri);
	}

	public function createResponse(int $code = 200, string $reasonPhrase = '') : ResponseInterface {
		return $this->inner->createResponse($code, $reasonPhrase);
	}

	/**
	 * @param array<string, mixed> $serverParams
	 */
	public function createServerRequest(string $method, mixed $uri, array $serverParams = []) : ServerRequestInterface {
		return $this->inner->createServerRequest($method, $uri, $serverParams);
	}

	public function createStream(string $content = '') : StreamInterface {
		return $this->inner->createStream($content);
	}

	public function createStreamFromFile(string $filename, string $mode = 'r') : StreamInterface {
		return $this->inner->createStreamFromFile($filename, $mode);
	}

	public function createStreamFromResource(mixed $resource) : StreamInterface {
		return $this->inner->createStreamFromResource($resource);
	}

	public function createUploadedFile(StreamInterface $stream, ?int $size = null, int $error = UPLOAD_ERR_OK,
		?string $clientFilename = null, ?string $clientMediaType = null) : UploadedFileInterface {
		return $this->inner->createUploadedFile($stream, $size, $error, $clientFilename, $clientMediaType);
	}

	public function createUri(string $uri = '') : UriInterface {
		return $this->inner->createUri($uri);
	}
}
