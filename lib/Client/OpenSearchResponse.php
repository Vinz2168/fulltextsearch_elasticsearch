<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\FullTextSearch_Elasticsearch\Client;

use ArrayAccess;
use LogicException;

/**
 * Response of the OpenSearch REST API, exposing the same helpers as the
 * Elasticsearch client response (asArray(), asBool(), array access).
 *
 * @implements ArrayAccess<string, mixed>
 */
class OpenSearchResponse implements ArrayAccess {
	private ?array $decoded = null;

	public function __construct(
		private readonly int $statusCode,
		private readonly string $body,
	) {
	}

	public function getStatusCode(): int {
		return $this->statusCode;
	}

	public function getBody(): string {
		return $this->body;
	}

	public function asBool(): bool {
		return $this->statusCode >= 200 && $this->statusCode < 300;
	}

	public function asString(): string {
		return $this->body;
	}

	public function asArray(): array {
		if ($this->decoded === null) {
			$decoded = ($this->body === '') ? [] : json_decode($this->body, true);
			$this->decoded = is_array($decoded) ? $decoded : [];
		}

		return $this->decoded;
	}

	public function offsetExists(mixed $offset): bool {
		return array_key_exists($offset, $this->asArray());
	}

	public function offsetGet(mixed $offset): mixed {
		return $this->asArray()[$offset] ?? null;
	}

	public function offsetSet(mixed $offset, mixed $value): void {
		throw new LogicException('OpenSearchResponse is read-only');
	}

	public function offsetUnset(mixed $offset): void {
		throw new LogicException('OpenSearchResponse is read-only');
	}
}
