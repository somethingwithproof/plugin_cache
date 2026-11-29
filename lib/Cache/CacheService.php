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

namespace Somethingwithproof\Cache\Cache;

/**
 * WordPress-style Object Cache and Transients service with Drupal Cache Tags,
 * single-flight stampede locking, and XFetch probabilistic early expiration.
 *
 * XFetch algorithm reference:
 * Vattani, A., Chierichetti, F., & Lowenstein, K. (2015). "Optimal Probabilistic
 * Cache Stampede Prevention." Proceedings of the VLDB Endowment, 8(8), 886-897.
 */
final class CacheService {
	/**
	 * Active storage driver.
	 */
	private readonly CacheDriver $driver;

	/**
	 * Default entry TTL in seconds when callers omit an explicit TTL.
	 */
	private readonly int $defaultTtl;

	/**
	 * Maximum permitted JSON payload size in bytes.
	 */
	private readonly int $maxPayloadBytes;

	/**
	 * Single-flight lock lease duration in seconds.
	 */
	private readonly int $lockTtl;

	/**
	 * XFetch early-recompute scaling factor (default 1.0; 0.0 disables early recompute).
	 */
	private readonly float $xfetchBeta;

	/**
	 * Microsecond spin delay while waiting for another worker holding a single-flight lock.
	 */
	private readonly int $lockWaitMicros;

	/**
	 * Maximum retry attempts while waiting for a single-flight lock holder.
	 */
	private readonly int $lockWaitRetries;

	/**
	 * Optional custom high-resolution clock callable returning current Unix time in float seconds.
	 *
	 * @var (callable(): float)|null
	 */
	private readonly mixed $microClock;

	/**
	 * Optional custom uniform random generator returning float in (0.0, 1.0] for XFetch decisions.
	 *
	 * @var (callable(): float)|null
	 */
	private readonly mixed $randomFloat;

	/**
	 * Count of successful cache hits in this service instance.
	 */
	private int $hits = 0;

	/**
	 * Count of cache misses in this service instance.
	 */
	private int $misses = 0;

	/**
	 * Count of cache write operations in this service instance.
	 */
	private int $writes = 0;

	/**
	 * Count of stale or tag-invalidated entries evicted on read or delete.
	 */
	private int $evictions = 0;

	/**
	 * Count of cache tags invalidated through invalidateTags().
	 */
	private int $tagInvalidations = 0;

	/**
	 * Count of probabilistic early recomputations triggered by XFetch.
	 */
	private int $earlyRecomputes = 0;

	/**
	 * Count of single-flight locks acquired during remember().
	 */
	private int $lockAcquisitions = 0;

	/**
	 * Count of single-flight lock contentions observed during remember().
	 */
	private int $lockContentions = 0;

	/**
	 * Unflushed counter deltas awaiting batched persistence to SharedCounterDriver backends.
	 *
	 * @var array<string, int>
	 */
	private array $pendingCounters = [
		'hits'             => 0,
		'misses'           => 0,
		'writes'           => 0,
		'evictions'        => 0,
		'tagInvalidations' => 0,
		'earlyRecomputes'  => 0,
		'lockAcquisitions' => 0,
		'lockContentions'  => 0,
	];

	/**
	 * Construct a CacheService around a CacheDriver.
	 *
	 * @param CacheDriver $driver Backend storage driver.
	 * @param int $defaultTtl Default TTL in seconds when callers pass null.
	 * @param int $maxPayloadBytes Maximum JSON payload size in bytes.
	 * @param int $lockTtl Single-flight lock TTL in seconds.
	 * @param float $xfetchBeta XFetch beta scaling factor (0.0 disables early recompute).
	 * @param int $lockWaitMicros Spin sleep duration in microseconds on lock contention.
	 * @param int $lockWaitRetries Maximum lock contention spin iterations.
	 * @param (callable(): float)|null $microClock Optional float clock for deterministic tests.
	 * @param (callable(): float)|null $randomFloat Optional uniform RNG returning (0.0, 1.0].
	 */
	public function __construct(
		CacheDriver $driver,
		int $defaultTtl = 300,
		int $maxPayloadBytes = 1048576,
		int $lockTtl = 15,
		float $xfetchBeta = 1.0,
		int $lockWaitMicros = 25000,
		int $lockWaitRetries = 5,
		?callable $microClock = null,
		?callable $randomFloat = null,
	) {
		$this->driver          = $driver;
		$this->defaultTtl      = max(1, $defaultTtl);
		$this->maxPayloadBytes = max(1024, $maxPayloadBytes);
		$this->lockTtl         = max(1, $lockTtl);
		$this->xfetchBeta      = max(0.0, $xfetchBeta);
		$this->lockWaitMicros  = max(0, $lockWaitMicros);
		$this->lockWaitRetries = max(0, $lockWaitRetries);
		$this->microClock      = $microClock;
		$this->randomFloat     = $randomFloat;
	}

	/**
	 * Flush any pending telemetry counter deltas to shared storage on shutdown.
	 */
	public function __destruct() {
		try {
			$this->flushMetrics();
		} catch (\Throwable) {
			// Best-effort telemetry flush; never throw during PHP shutdown.
		}
	}

	/**
	 * Persist buffered counter deltas into shared backend storage when supported by the driver.
	 *
	 * @return void
	 */
	public function flushMetrics(): void {
		if (!$this->driver instanceof SharedCounterDriver) {
			return;
		}

		$deltas = [];

		foreach ($this->pendingCounters as $name => $delta) {
			if ($delta > 0) {
				$deltas[$name] = $delta;
			}
		}

		if ($deltas === []) {
			return;
		}

		$this->driver->recordCounters($deltas);

		foreach ($deltas as $name => $delta) {
			$this->pendingCounters[$name] = max(0, $this->pendingCounters[$name] - $delta);
		}
	}

	/**
	 * Return the active backend CacheDriver instance.
	 *
	 * @return CacheDriver
	 */
	public function driver(): CacheDriver {
		return $this->driver;
	}

	/**
	 * Retrieve a cached value or return $default on miss, expiry, or tag invalidation.
	 *
	 * @param string $key Validated cache key.
	 * @param string $group Validated cache group name.
	 * @param mixed $default Fallback value returned on cache miss.
	 * @return mixed
	 * @throws CacheException When key or group fails validation.
	 */
	public function get(string $key, string $group = 'default', mixed $default = null): mixed {
		$envelope = $this->readEnvelope($key, $group);

		if ($envelope === null) {
			$this->incrementCounter('misses');

			return $default;
		}

		$this->incrementCounter('hits');

		return $envelope['v'];
	}

	/**
	 * Determine whether a valid, unexpired, tag-fresh entry exists.
	 *
	 * @param string $key Validated cache key.
	 * @param string $group Validated cache group name.
	 * @return bool
	 * @throws CacheException When key or group fails validation.
	 */
	public function has(string $key, string $group = 'default'): bool {
		return $this->readEnvelope($key, $group) !== null;
	}

	/**
	 * Store a JSON-serializable value with optional TTL and Drupal-style cache tags.
	 *
	 * @param string $key Validated cache key.
	 * @param mixed $value JSON-encodable value (never PHP-serialized).
	 * @param int|null $ttl TTL in seconds (null = defaultTtl, 0 = no expiration).
	 * @param string $group Validated cache group name.
	 * @param list<string> $tags Optional Drupal-style cache tags (e.g. ['device:42']).
	 * @return bool True when written successfully.
	 * @throws CacheException When key, group, tags, TTL, or payload fail validation.
	 */
	public function set(
		string $key,
		mixed $value,
		?int $ttl = null,
		string $group = 'default',
		array $tags = [],
	): bool {
		return $this->writeEnvelope($key, $value, $ttl, $group, $tags, 0.0);
	}

	/**
	 * Delete a single entry from the cache backend.
	 *
	 * @param string $key Validated cache key.
	 * @param string $group Validated cache group name.
	 * @return bool
	 * @throws CacheException When key or group fails validation.
	 */
	public function delete(string $key, string $group = 'default'): bool {
		$validKey   = CacheKeyValidator::validateKey($key);
		$validGroup = CacheKeyValidator::validateGroup($group);
		$deleted    = $this->driver->delete($validGroup, $validKey);

		if ($deleted) {
			$this->incrementCounter('evictions');
		}

		return $deleted;
	}

	/**
	 * Stampede-safe read-through cache helper combining single-flight locking
	 * with XFetch probabilistic early expiration (Vattani et al., VLDB 2015).
	 *
	 * When a cached entry is still valid, XFetch evaluates:
	 *   now - delta * beta * ln(rand) >= expiresAt
	 * where delta is the recorded recomputation duration in seconds, beta is the
	 * configurable aggressiveness multiplier, and rand is uniform in (0, 1]. If
	 * triggered, this caller attempts to acquire the single-flight lock and
	 * refresh the entry early; if another worker already holds the lock, this
	 * caller immediately returns the still-fresh cached value with zero blocking.
	 *
	 * @param string $key Validated cache key.
	 * @param int|null $ttl TTL in seconds (null = defaultTtl, 0 = no expiration).
	 * @param callable(): mixed $callback Producer invoked on miss or XFetch early refresh.
	 * @param string $group Validated cache group name.
	 * @param list<string> $tags Optional Drupal-style cache tags.
	 * @param float|null $beta Optional per-call XFetch beta override (null uses configured beta).
	 * @return mixed Cached or newly computed value.
	 * @throws CacheException When key, group, tags, TTL, or computed payload fail validation.
	 */
	public function remember(
		string $key,
		?int $ttl,
		callable $callback,
		string $group = 'default',
		array $tags = [],
		?float $beta = null,
	): mixed {
		$validKey   = CacheKeyValidator::validateKey($key);
		$validGroup = CacheKeyValidator::validateGroup($group);
		$validTags  = CacheKeyValidator::validateTags($tags);
		$validTtl   = CacheKeyValidator::validateTtl($ttl ?? $this->defaultTtl);
		$activeBeta = $beta !== null ? max(0.0, $beta) : $this->xfetchBeta;

		$initial = $this->readEnvelopeWithMeta($validKey, $validGroup);

		if ($initial !== null) {
			if ($this->shouldEarlyRecompute($initial['envelope'], $initial['nowFloat'], $activeBeta)) {
				$lockKey = CacheKeyValidator::entryId($validGroup, $validKey);
				$token   = bin2hex(random_bytes(16));

				if ($this->driver->acquireLock($lockKey, $token, $this->lockTtl)) {
					$this->incrementCounter('lockAcquisitions');

					try {
						$recheck = $this->readEnvelopeWithMeta($validKey, $validGroup);

						if ($recheck !== null && $recheck['raw'] !== $initial['raw']) {
							$this->incrementCounter('hits');

							return $recheck['envelope']['v'];
						}

						$this->incrementCounter('earlyRecomputes');

						return $this->computeAndStore(
							$validKey,
							$validGroup,
							$validTtl,
							$validTags,
							$callback,
							$lockKey,
							$token
						);
					} finally {
						$this->driver->releaseLock($lockKey, $token);
					}
				}

				$this->incrementCounter('lockContentions');

				if ($initial['envelope']['e'] > 0 && $initial['envelope']['e'] <= (int) floor($this->nowFloat())) {
					$initial = null;
				}
			}

			if ($initial !== null) {
				$this->incrementCounter('hits');

				return $initial['envelope']['v'];
			}
		}

		$this->incrementCounter('misses');

		$lockKey = CacheKeyValidator::entryId($validGroup, $validKey);
		$token   = bin2hex(random_bytes(16));

		if ($this->driver->acquireLock($lockKey, $token, $this->lockTtl)) {
			$this->incrementCounter('lockAcquisitions');

			try {
				$recheck = $this->readEnvelopeWithMeta($validKey, $validGroup);

				if ($recheck !== null) {
					return $recheck['envelope']['v'];
				}

				return $this->computeAndStore(
					$validKey,
					$validGroup,
					$validTtl,
					$validTags,
					$callback,
					$lockKey,
					$token
				);
			} finally {
				$this->driver->releaseLock($lockKey, $token);
			}
		}

		$this->incrementCounter('lockContentions');

		for ($attempt = 0; $attempt < $this->lockWaitRetries; $attempt++) {
			if ($this->lockWaitMicros > 0) {
				usleep($this->lockWaitMicros);
			}

			$waited = $this->readEnvelopeWithMeta($validKey, $validGroup);

			if ($waited !== null) {
				$this->incrementCounter('hits');

				return $waited['envelope']['v'];
			}
		}

		// Lock remains held by another producer; return freshly computed value without overwriting their publication.
		return $callback();
	}

	/**
	 * Flush all cache entries belonging to a single validated cache group.
	 *
	 * @param string $group Validated cache group name.
	 * @return int Number of flushed entries (or generation bump count).
	 * @throws CacheException When group name is invalid or reserved.
	 */
	public function flushGroup(string $group): int {
		$validGroup = CacheKeyValidator::validateGroup($group);
		$removed    = $this->driver->flushGroup($validGroup);
		$this->incrementCounter('evictions', $removed);

		return $removed;
	}

	/**
	 * Flush all cache entries managed by the active driver.
	 *
	 * @return int Number of flushed entries (or generation bump count).
	 */
	public function flushAll(): int {
		$removed = $this->driver->flushAll();
		$this->incrementCounter('evictions', $removed);

		return $removed;
	}

	/**
	 * Prune expired entries from backend storage.
	 *
	 * @return int Number of expired entries removed.
	 */
	public function pruneExpired(): int {
		$removed = $this->driver->pruneExpired((int) floor($this->nowFloat()));
		$this->incrementCounter('evictions', $removed);

		return $removed;
	}

	/**
	 * Invalidate all cache entries associated with one or more Drupal-style cache tags.
	 *
	 * @param list<string> $tags Tag strings such as ['device:42', 'plugin:redfish'].
	 * @return int Number of distinct tags actually incremented by the backend.
	 * @throws CacheException When any tag fails validation or backend increment fails.
	 */
	public function invalidateTags(array $tags): int {
		$validTags = CacheKeyValidator::validateTags($tags);

		if ($validTags === []) {
			return 0;
		}

		$updated = $this->driver->incrementTags($validTags);
		$count   = 0;

		foreach ($validTags as $tag) {
			if (($updated[$tag] ?? 0) > 0) {
				$count++;
			}
		}

		$this->incrementCounter('tagInvalidations', $count);

		return $count;
	}

	/**
	 * Return active entry counts grouped by cache group.
	 *
	 * @return array<string, int>
	 */
	public function groups(): array {
		return $this->driver->groupCounts();
	}

	/**
	 * Return combined service counters (installation-wide for shared drivers) and live backend metrics.
	 *
	 * @return array{
	 *   driver: string,
	 *   healthy: bool,
	 *   hits: int,
	 *   misses: int,
	 *   hitRatio: float,
	 *   writes: int,
	 *   evictions: int,
	 *   tagInvalidations: int,
	 *   earlyRecomputes: int,
	 *   lockAcquisitions: int,
	 *   lockContentions: int,
	 *   entries: int,
	 *   expired: int,
	 *   bytes: int,
	 *   groups: array<string, int>,
	 *   details: array<string, mixed>
	 * }
	 */
	public function stats(): array {
		$metrics = $this->driver->metrics();
		$counters = [
			'hits'             => $this->hits,
			'misses'           => $this->misses,
			'writes'           => $this->writes,
			'evictions'        => $this->evictions,
			'tagInvalidations' => $this->tagInvalidations,
			'earlyRecomputes'  => $this->earlyRecomputes,
			'lockAcquisitions' => $this->lockAcquisitions,
			'lockContentions'  => $this->lockContentions,
		];

		if ($metrics['healthy'] && $this->driver instanceof SharedCounterDriver) {
			try {
				$this->flushMetrics();
				$shared = $this->driver->readCounters();

				foreach ($counters as $name => $_local) {
					$counters[$name] = max(0, ($shared[$name] ?? 0) + $this->pendingCounters[$name]);
				}
			} catch (\Throwable) {
				// Fall back to process counters if shared counter read fails transiently.
			}
		}

		$lookups  = $counters['hits'] + $counters['misses'];
		$hitRatio = $lookups > 0 ? round($counters['hits'] / $lookups, 4) : 0.0;

		return [
			'driver'           => $metrics['driver'],
			'healthy'          => $metrics['healthy'],
			'hits'             => $counters['hits'],
			'misses'           => $counters['misses'],
			'hitRatio'         => $hitRatio,
			'writes'           => $counters['writes'],
			'evictions'        => $counters['evictions'],
			'tagInvalidations' => $counters['tagInvalidations'],
			'earlyRecomputes'  => $counters['earlyRecomputes'],
			'lockAcquisitions' => $counters['lockAcquisitions'],
			'lockContentions'  => $counters['lockContentions'],
			'entries'          => $metrics['entries'],
			'expired'          => $metrics['expired'],
			'bytes'            => $metrics['bytes'],
			'groups'           => $this->driver->groupCounts(),
			'details'          => $metrics['details'],
		];
	}

	/**
	 * Return current Unix time in float seconds using the configured clock or native microtime(true).
	 *
	 * @return float
	 */
	private function nowFloat(): float {
		return $this->microClock !== null ? ($this->microClock)() : microtime(true);
	}

	/**
	 * Evaluate the XFetch early-expiration inequality on a fresh cache envelope.
	 *
	 * @param array{v: mixed, t: array<string, int>, c: int, e: int, d: float} $envelope Decoded cache envelope.
	 * @param float $now Current Unix timestamp in float seconds.
	 * @param float $beta XFetch beta scaling factor.
	 * @return bool True when probabilistic early recomputation should trigger.
	 */
	private function shouldEarlyRecompute(array $envelope, float $now, float $beta): bool {
		if ($beta <= 0.0 || $envelope['e'] <= 0 || $envelope['d'] <= 0.0) {
			return false;
		}

		// Probabilistic XFetch threshold does not require cryptographic entropy (lock tokens use random_bytes).
		$rawRand = $this->randomFloat !== null ? ($this->randomFloat)() : (mt_rand(1, 1000000) / 1000000.0);
		$rand    = max(1e-12, min(1.0, $rawRand));

		return ($now - ($envelope['d'] * $beta * log($rand))) >= (float) $envelope['e'];
	}

	/**
	 * Capture tag checksums, invoke the producer callback, measure delta, and publish fenced by lock.
	 *
	 * @param string $validKey Validated cache key.
	 * @param string $validGroup Validated cache group name.
	 * @param int $validTtl Validated TTL in seconds.
	 * @param list<string> $validTags Validated cache tags.
	 * @param callable(): mixed $callback Producer callback.
	 * @param string|null $lockKey Single-flight lock key when publishing under a held lock.
	 * @param string|null $lockToken Single-flight lock token when publishing under a held lock.
	 * @return mixed Produced value.
	 */
	private function computeAndStore(
		string $validKey,
		string $validGroup,
		int $validTtl,
		array $validTags,
		callable $callback,
		?string $lockKey = null,
		?string $lockToken = null,
	): mixed {
		$tagChecksums = $validTags !== [] ? $this->driver->getTagChecksums($validTags) : [];
		$started      = $this->nowFloat();
		$value        = $callback();
		$ended        = $this->nowFloat();
		$delta        = max(0.0, $ended - $started);

		$this->writeEnvelopeValidated(
			$validKey,
			$value,
			$validTtl,
			$validGroup,
			$validTags,
			$delta,
			(int) floor($ended),
			$tagChecksums,
			$lockKey,
			$lockToken
		);

		return $value;
	}

	/**
	 * Validate inputs, then encode and persist a cache envelope.
	 *
	 * @param string $key Cache key.
	 * @param mixed $value JSON-encodable value.
	 * @param int|null $ttl TTL in seconds (null = defaultTtl, 0 = no expiry).
	 * @param string $group Cache group name.
	 * @param list<string> $tags Cache tags.
	 * @param float $deltaSeconds Measured computation duration in seconds.
	 * @return bool
	 * @throws CacheException When validation or encoding fails.
	 */
	private function writeEnvelope(
		string $key,
		mixed $value,
		?int $ttl,
		string $group,
		array $tags,
		float $deltaSeconds,
	): bool {
		$validKey   = CacheKeyValidator::validateKey($key);
		$validGroup = CacheKeyValidator::validateGroup($group);
		$validTags  = CacheKeyValidator::validateTags($tags);
		$validTtl   = CacheKeyValidator::validateTtl($ttl ?? $this->defaultTtl);

		return $this->writeEnvelopeValidated(
			$validKey,
			$value,
			$validTtl,
			$validGroup,
			$validTags,
			$deltaSeconds,
			(int) floor($this->nowFloat())
		);
	}

	/**
	 * Encode and persist a cache envelope whose key, group, tags, and TTL are already validated.
	 *
	 * @param string $validKey Validated cache key.
	 * @param mixed $value JSON-encodable value.
	 * @param int $validTtl Validated TTL in seconds.
	 * @param string $validGroup Validated cache group name.
	 * @param list<string> $validTags Validated cache tags.
	 * @param float $deltaSeconds Measured computation duration in seconds.
	 * @param int $now Current Unix timestamp in seconds.
	 * @param array<string, int>|null $tagChecksums Pre-captured tag checksums (null fetches current checksums).
	 * @param string|null $lockKey Single-flight lock key for fenced writes.
	 * @param string|null $lockToken Single-flight lock token for fenced writes.
	 * @return bool
	 * @throws CacheException When JSON encoding fails or exceeds payload bounds.
	 */
	private function writeEnvelopeValidated(
		string $validKey,
		mixed $value,
		int $validTtl,
		string $validGroup,
		array $validTags,
		float $deltaSeconds,
		int $now,
		?array $tagChecksums = null,
		?string $lockKey = null,
		?string $lockToken = null,
	): bool {
		$expiresAt         = $validTtl > 0 ? $now + $validTtl : 0;
		$resolvedChecksums = $tagChecksums ?? ($validTags !== [] ? $this->driver->getTagChecksums($validTags) : []);

		$encoded = JsonCodec::encodeEnvelope(
			$value,
			$resolvedChecksums,
			$now,
			$expiresAt,
			$deltaSeconds,
			$this->maxPayloadBytes
		);

		if ($lockKey !== null && $lockToken !== null) {
			$ok = $this->driver->setRawIfLockHeld($validGroup, $validKey, $encoded, $validTtl, $lockKey, $lockToken, $validTags);
		} else {
			$ok = $this->driver->setRaw($validGroup, $validKey, $encoded, $validTtl, $validTags);
		}

		if ($ok) {
			$this->incrementCounter('writes');
		}

		return $ok;
	}

	/**
	 * Validate key and group, then read, decode, expiry-check, and tag-verify a cache envelope.
	 *
	 * @param string $key Cache key.
	 * @param string $group Cache group name.
	 * @return array{v: mixed, t: array<string, int>, c: int, e: int, d: float}|null
	 * @throws CacheException When key or group fails validation.
	 */
	private function readEnvelope(string $key, string $group): ?array {
		$validKey   = CacheKeyValidator::validateKey($key);
		$validGroup = CacheKeyValidator::validateGroup($group);
		$result     = $this->readEnvelopeWithMeta($validKey, $validGroup);

		return $result !== null ? $result['envelope'] : null;
	}

	/**
	 * Read, decode, expiry-check, and tag-verify an envelope using a post-read clock sample.
	 *
	 * @param string $validKey Validated cache key.
	 * @param string $validGroup Validated cache group name.
	 * @return array{envelope: array{v: mixed, t: array<string, int>, c: int, e: int, d: float}, raw: string, nowFloat: float}|null
	 */
	private function readEnvelopeWithMeta(string $validKey, string $validGroup): ?array {
		$raw = $this->driver->getRaw($validGroup, $validKey);

		if ($raw === null) {
			return null;
		}

		$nowFloat = $this->nowFloat();
		$envelope = JsonCodec::decodeEnvelope($raw);

		if ($envelope === null) {
			if ($this->driver->deleteIfMatches($validGroup, $validKey, $raw)) {
				$this->incrementCounter('evictions');
			}

			return null;
		}

		if ($envelope['e'] > 0 && $envelope['e'] <= (int) floor($nowFloat)) {
			if ($this->driver->deleteIfMatches($validGroup, $validKey, $raw)) {
				$this->incrementCounter('evictions');
			}

			return null;
		}

		if ($envelope['t'] !== []) {
			$tagNames = array_map('strval', array_keys($envelope['t']));
			$current  = $this->driver->getTagChecksums($tagNames);

			foreach ($envelope['t'] as $tag => $storedChecksum) {
				$tagKey = (string) $tag;

				if (($current[$tagKey] ?? 0) !== $storedChecksum) {
					if ($this->driver->deleteIfMatches($validGroup, $validKey, $raw)) {
						$this->incrementCounter('evictions');
					}

					return null;
				}
			}

			$nowFloat = $this->nowFloat();

			if ($envelope['e'] > 0 && $envelope['e'] <= (int) floor($nowFloat)) {
				if ($this->driver->deleteIfMatches($validGroup, $validKey, $raw)) {
					$this->incrementCounter('evictions');
				}

				return null;
			}
		}

		return [
			'envelope' => $envelope,
			'raw'      => $raw,
			'nowFloat' => $nowFloat,
		];
	}

	/**
	 * Increment both the process-local counter field and its unflushed shared-metrics delta.
	 *
	 * @param string $name Canonical counter name.
	 * @param int $by Non-negative increment amount.
	 * @return void
	 */
	private function incrementCounter(string $name, int $by = 1): void {
		if ($by <= 0) {
			return;
		}

		match ($name) {
			'hits'             => $this->hits += $by,
			'misses'           => $this->misses += $by,
			'writes'           => $this->writes += $by,
			'evictions'        => $this->evictions += $by,
			'tagInvalidations' => $this->tagInvalidations += $by,
			'earlyRecomputes'  => $this->earlyRecomputes += $by,
			'lockAcquisitions' => $this->lockAcquisitions += $by,
			'lockContentions'  => $this->lockContentions += $by,
			default            => null,
		};

		if (array_key_exists($name, $this->pendingCounters)) {
			$this->pendingCounters[$name] += $by;
		}
	}
}
