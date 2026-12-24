<?php
/*
 * SPDX-FileCopyrightText: 2026 Thomas Vincent <thomasvincent@gmail.com>
 * SPDX-License-Identifier: GPL-2.0-or-later
 *
 * This file is part of plugin_cache, a plugin for Cacti.
 * https://github.com/somethingwithproof/plugin_cache
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License as published by the Free
 * Software Foundation; either version 2 of the License, or (at your option)
 * any later version.
 *
 * This program is distributed in the hope that it will be useful, but WITHOUT
 * ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or
 * FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for
 * more details.
 */

declare(strict_types=1);

namespace Somethingwithproof\Cache\Tests\Unit;

use Somethingwithproof\Cache\Cache\CacheDriver;
use Somethingwithproof\Cache\Cache\MemoryDriver;

/**
 * Forwards every call to a memory driver. Tests override only the calls
 * they need to interleave with concurrent work.
 */
abstract class DelegatingCacheDriver implements CacheDriver {
	protected MemoryDriver $inner;

	public function name(): string {
		return $this->inner->name();
	}

	public function getRaw(string $group, string $key): ?string {
		return $this->inner->getRaw($group, $key);
	}

	public function setRaw(string $group, string $key, string $payload, int $ttlSeconds, array $tags = []): bool {
		return $this->inner->setRaw($group, $key, $payload, $ttlSeconds, $tags);
	}

	public function setRawIfLockHeld(string $group, string $key, string $payload, int $ttlSeconds, string $lockKey, string $token, array $tags = []): bool {
		return $this->inner->setRawIfLockHeld($group, $key, $payload, $ttlSeconds, $lockKey, $token, $tags);
	}

	public function delete(string $group, string $key): bool {
		return $this->inner->delete($group, $key);
	}

	public function deleteIfMatches(string $group, string $key, string $expectedPayload): bool {
		return $this->inner->deleteIfMatches($group, $key, $expectedPayload);
	}

	public function flushGroup(string $group): int {
		return $this->inner->flushGroup($group);
	}

	public function flushAll(): int {
		return $this->inner->flushAll();
	}

	public function pruneExpired(?int $now = null): int {
		return $this->inner->pruneExpired($now);
	}

	public function getTagChecksums(array $tags): array {
		return $this->inner->getTagChecksums($tags);
	}

	public function incrementTags(array $tags): array {
		return $this->inner->incrementTags($tags);
	}

	public function acquireLock(string $lockKey, string $token, int $ttlSeconds): bool {
		return $this->inner->acquireLock($lockKey, $token, $ttlSeconds);
	}

	public function releaseLock(string $lockKey, string $token): bool {
		return $this->inner->releaseLock($lockKey, $token);
	}

	public function groupCounts(): array {
		return $this->inner->groupCounts();
	}

	public function metrics(): array {
		return $this->inner->metrics();
	}

	public function ping(): bool {
		return $this->inner->ping();
	}
}
