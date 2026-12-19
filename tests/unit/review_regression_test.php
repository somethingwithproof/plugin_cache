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

use Somethingwithproof\Cache\Cache\ApcuDriver;
use Somethingwithproof\Cache\Cache\CacheDriver;
use Somethingwithproof\Cache\Cache\CacheException;
use Somethingwithproof\Cache\Cache\CacheKeyValidator;
use Somethingwithproof\Cache\Cache\CacheService;
use Somethingwithproof\Cache\Cache\JsonCodec;
use Somethingwithproof\Cache\Cache\MariaDbDriver;
use Somethingwithproof\Cache\Cache\MemoryDriver;
use Somethingwithproof\Cache\Cache\RedisDriver;
use Somethingwithproof\Cache\Db\DbAdapter;
use Somethingwithproof\Cache\Integration\McpAbilities;
use Somethingwithproof\Cache\Metrics\CacheMetricsCollector;
use Somethingwithproof\Cache\Queue\MariaDbQueueStorage;
use Somethingwithproof\Cache\Queue\MemoryQueueStorage;
use Somethingwithproof\Cache\Queue\QueueItem;
use Somethingwithproof\Cache\Queue\QueueService;

/**
 * Focused regression tests covering race conditions, fencing, Redis RESP2/SCAN
 * edge cases, S3-FIFO warm-up capacity, JSON depth parity, MCP pagination,
 * cross-process shared counters, queue bucket cleanup, and script-server safety.
 */

function wm_test_review_regression_test_parseRespCommands(string $wire) {
		$commands = [];
		$offset   = 0;
		$len      = strlen($wire);

		while ($offset < $len) {
			expect($wire[$offset])->toBe('*');
			$eol   = strpos($wire, "\r\n", $offset);
			expect($eol)->toBeInt();
			$count  = (int) substr($wire, $offset + 1, $eol - $offset - 1);
			$offset = $eol + 2;
			$args   = [];

			for ($i = 0; $i < $count; $i++) {
				expect($wire[$offset])->toBe('$');
				$lenEol = strpos($wire, "\r\n", $offset);
				expect($lenEol)->toBeInt();
				$argLen = (int) substr($wire, $offset + 1, $lenEol - $offset - 1);
				$offset = $lenEol + 2;
				$args[] = substr($wire, $offset, $argLen);
				$offset += $argLen + 2;
			}

			$commands[] = $args;
		}

		return $commands;
	}

it('tag invalidation during producer callback does not cache stale value', function () {
		$now     = 1700000000.0;
		$driver  = new MemoryDriver(100, static function () use (&$now): int {
			return (int) floor($now);
		});
		$service = new CacheService($driver, 300, 65536, 15, 1.0, 0, 1, static function () use (&$now): float {
			return $now;
		});

		$value = $service->remember('dev42', 300, static function () use ($service): array {
			// Another worker invalidates device:42 while this producer is running.
			$service->invalidateTags(['device:42']);

			return ['snapshot' => 'stale'];
		}, 'devices', ['device:42']);

		expect($value)->toBe(['snapshot' => 'stale']);
		// Stored checksum was captured BEFORE the callback, so the subsequent read detects mismatch and misses.
		expect($service->get('dev42', 'devices'))->toBeNull();
	});

it('maria db expired read delete does not remove concurrent replacement', function () {
		$now        = 1700000000;
		$db         = new SqliteMariaDbCompatAdapter();
		$intercept  = new class ($db, $now) implements DbAdapter {
			private bool $replaced = false;

			public function __construct(private readonly SqliteMariaDbCompatAdapter $inner, private int &$now) {
			}

			public function execute(string $sql, array $params = []): bool {
				return $this->inner->execute($sql, $params);
			}

			public function fetchCell(string $sql, array $params = []): mixed {
				return $this->inner->fetchCell($sql, $params);
			}

			public function fetchRow(string $sql, array $params = []): ?array {
				$row = $this->inner->fetchRow($sql, $params);

				// Simulate worker B writing a fresh replacement right after worker A reads the expired row.
				if (!$this->replaced && $row !== null && str_contains($sql, 'FROM plugin_cache_entries')) {
					$this->replaced = true;
					$this->inner->execute(
						'UPDATE plugin_cache_entries SET payload_json = ?, expires_at = ? WHERE cache_id = ?',
						['{"v":"fresh-from-B"}', $this->now + 300, $params[0]]
					);
				}

				return $row;
			}

			public function fetchAssoc(string $sql, array $params = []): array {
				return $this->inner->fetchAssoc($sql, $params);
			}

			public function lastInsertId(): int {
				return $this->inner->lastInsertId();
			}

			public function affectedRows(): int {
				return $this->inner->affectedRows();
			}
		};

		$driver = new MariaDbDriver($intercept, static function () use (&$now): int {
			return $now;
		});

		$driver->setRaw('g', 'k', '{"v":"old"}', 5);
		$now += 10;

		// Worker A observes expired row; its DELETE has expires_at <= $now so B's fresh replacement survives!
		expect($driver->getRaw('g', 'k'))->toBeNull();
		expect($driver->getRaw('g', 'k'))->toBe('{"v":"fresh-from-B"}');
	});

it('maria db increment tags propagates execute failure and service does not count failed tags', function () {
		$sqlite       = new SqliteMariaDbCompatAdapter();
		$failOnTagSql = new class ($sqlite) implements DbAdapter {
			public function __construct(private readonly SqliteMariaDbCompatAdapter $inner) {
			}

			public function execute(string $sql, array $params = []): bool {
				if (str_contains($sql, 'INSERT INTO plugin_cache_tags')) {
					return false;
				}

				return $this->inner->execute($sql, $params);
			}

			public function fetchCell(string $sql, array $params = []): mixed {
				return $this->inner->fetchCell($sql, $params);
			}

			public function fetchRow(string $sql, array $params = []): ?array {
				return $this->inner->fetchRow($sql, $params);
			}

			public function fetchAssoc(string $sql, array $params = []): array {
				return $this->inner->fetchAssoc($sql, $params);
			}

			public function lastInsertId(): int {
				return $this->inner->lastInsertId();
			}

			public function affectedRows(): int {
				return $this->inner->affectedRows();
			}
		};

		$service = new CacheService(new MariaDbDriver($failOnTagSql));

		try {
			$service->invalidateTags(['device:1', 'device:99']);
			$this->fail('Expected CacheException when atomic multi-row tag increment fails.');
		} catch (CacheException $error) {
			expect($error->getMessage())->toContain('atomically increment cache tags');
		}

		// Telemetry reads/writes use the real SQLite table, so any accidental counter increment would be visible here.
		expect($service->stats()['tagInvalidations'])->toBe(0);
		// Verify neither tag was partially incremented.
		expect($service->driver()->getTagChecksums(['device:1', 'device:99']))->toBe(['device:1' => 0, 'device:99' => 0]);

		// Disabled APCu driver returns 0 for tags; CacheService must count 0 invalidated tags.
		$disabledStore          = new InMemoryApcuStore();
		$disabledStore->enabled = false;
		$apcuService            = new CacheService(new ApcuDriver('t:', $disabledStore));
		expect($apcuService->invalidateTags(['device:1']))->toBe(0);
		expect($apcuService->stats()['tagInvalidations'])->toBe(0);
	});

it('memory driver does not evict during warmup before total capacity', function () {
		$driver = new MemoryDriver(20);

		for ($i = 0; $i < 20; $i++) {
			$driver->setRaw('warmup', 'k_' . $i, '{"v":' . $i . '}', 0);
		}

		$metrics = $driver->metrics();
		expect($metrics['entries'])->toBe(20);
		expect($metrics['details']['evictions'])->toBe(0);
		expect($driver->getRaw('warmup', 'k_0'))->toBe('{"v":0}');
		expect($driver->getRaw('warmup', 'k_19'))->toBe('{"v":19}');

		// 21st distinct key triggers eviction while keeping total resident count bounded at 20.
		$driver->setRaw('warmup', 'k_20', '{"v":20}', 0);
		$after = $driver->metrics();
		expect($after['entries'])->toBe(20);
		expect($after['details']['evictions'])->toBeGreaterThanOrEqual(1);
	});

it('cache service samples clock after read rechecks early refresh and fences publication', function () {
		$now     = 100.990;
		$randVal = 0.01;
		$inner   = new MemoryDriver(50, static function () use (&$now): int {
			return (int) floor($now);
		});

		// 1. Slow read crossing expiry boundary (100.990 -> 101.100) must treat expiresAt=101 as expired.
		$slowReadDriver = new class ($inner, $now) implements CacheDriver {
			public bool $advanceOnRead = false;

			public function __construct(private readonly MemoryDriver $inner, private float &$now) {
			}

			public function name(): string {
				return $this->inner->name();
			}

			public function getRaw(string $group, string $key): ?string {
				$raw = $this->inner->getRaw($group, $key);

				if ($this->advanceOnRead) {
					$this->now = 101.100;
				}

				return $raw;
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
		};

		// Store an envelope expiring at 101 while backend TTL is 5s (simulating Redis TTL > envelope expiry).
		$envelopeRaw = JsonCodec::encodeEnvelope('expired-val', [], 90, 101, 1.0, 65536);
		$inner->setRaw('default', 'boundary', $envelopeRaw, 5);
		$slowReadDriver->advanceOnRead = true;

		$service = new CacheService(
			$slowReadDriver,
			60,
			65536,
			15,
			1.0,
			0,
			1,
			static function () use (&$now): float {
				return $now;
			},
			static function () use (&$randVal): float {
				return $randVal;
			}
		);

		$recomputed = $service->remember('boundary', 60, static fn (): string => 'fresh-val');
		expect($recomputed)->toBe('fresh-val');

		// 2. Early-refresh branch rechecks envelope after acquiring lock and returns concurrent replacement.
		$now                           = 200.0;
		$slowReadDriver->advanceOnRead = false;
		$earlyDriver                   = new class ($now) implements CacheDriver {
			private MemoryDriver $inner;
			private bool $swapped = false;

			public function __construct(private float &$now) {
				$this->inner = new MemoryDriver(50, function (): int {
					return (int) floor($this->now);
				});
			}

			public function name(): string {
				return 'memory';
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
				$ok = $this->inner->acquireLock($lockKey, $token, $ttlSeconds);

				if ($ok && !$this->swapped) {
					$this->swapped = true;
					// Simulate worker A finishing refresh and publishing right before worker B acquired the lock.
					$fresh = JsonCodec::encodeEnvelope('from-worker-A', [], 298, 398, 1.0, 65536);
					$this->inner->setRaw('default', 'xf_key', $fresh, 100);
				}

				return $ok;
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
				return true;
			}
		};

		$earlyService = new CacheService(
			$earlyDriver,
			100,
			65536,
			15,
			1.0,
			0,
			1,
			static function () use (&$now): float {
				return $now;
			},
			static function () use (&$randVal): float {
				return $randVal;
			}
		);
		$seed = JsonCodec::encodeEnvelope('initial', [], 200, 300, 4.0, 65536);
		$earlyDriver->setRaw('default', 'xf_key', $seed, 100);
		$now           = 298.0;
		$producerCalls = 0;
		$result        = $earlyService->remember('xf_key', 100, static function () use (&$producerCalls): string {
			$producerCalls++;

			return 'from-worker-B';
		});
		expect($result)->toBe('from-worker-A');
		expect($producerCalls)->toBe(0);
		expect($earlyService->stats()['earlyRecomputes'])->toBe(0);

		// 3. Fenced publication: producer A pauses past lock TTL, B takes over and publishes; A must not clobber B.
		$now          = 500.0;
		$fencedDriver = new MemoryDriver(50, static function () use (&$now): int {
			return (int) floor($now);
		});
		$fencedService = new CacheService(
			$fencedDriver,
			100,
			65536,
			5,
			1.0,
			0,
			1,
			static function () use (&$now): float {
				return $now;
			}
		);

		$lockKey = CacheKeyValidator::entryId('default', 'fenced_key');
		$retA    = $fencedService->remember('fenced_key', 100, static function () use (&$now, $fencedDriver, $lockKey): string {
			// Pause past A's 5s lock TTL.
			$now += 10.0;
			// Worker B acquires the expired lock and publishes newer data.
			$fencedDriver->acquireLock($lockKey, 'worker-B-token', 15);
			$newer = JsonCodec::encodeEnvelope('newer-from-B', [], (int) floor($now), (int) floor($now) + 100, 0.5, 65536);
			$fencedDriver->setRawIfLockHeld('default', 'fenced_key', $newer, 100, $lockKey, 'worker-B-token');
			$fencedDriver->releaseLock($lockKey, 'worker-B-token');

			return 'older-from-A';
		});

		expect($retA)->toBe('older-from-A');
		expect($fencedService->get('fenced_key'))->toBe('newer-from-B');

		// 4. Snapshot-checked delete: reading a corrupt/expired snapshot never deletes a concurrent fresh replacement.
		$now             = 600.0;
		$raceMem         = new MemoryDriver(50, static function () use (&$now): int {
			return (int) floor($now);
		});
		$raceProxyDriver = new class ($raceMem) implements CacheDriver {
			public bool $swapOnGet = false;

			public function __construct(private readonly MemoryDriver $inner) {
			}

			public function name(): string {
				return 'memory';
			}

			public function getRaw(string $group, string $key): ?string {
				$raw = $this->inner->getRaw($group, $key);

				if ($this->swapOnGet) {
					$this->swapOnGet = false;
					$fresh           = JsonCodec::encodeEnvelope('replacement', [], 600, 700, 0.0, 65536);
					$this->inner->setRaw($group, $key, $fresh, 100);
				}

				return $raw;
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
				return true;
			}
		};

		$raceService = new CacheService($raceProxyDriver, 60, 65536, 15, 1.0, 0, 1, static function () use (&$now): float {
			return $now;
		});
		$raceMem->setRaw('default', 'racy', '{corrupt-json', 100);
		$raceProxyDriver->swapOnGet = true;

		// Reader A observes corrupt snapshot -> misses, but deleteIfMatches() preserves B's fresh replacement!
		expect($raceService->get('racy'))->toBeNull();
		expect($raceService->get('racy'))->toBe('replacement');
	});

it('redis atomic lock release fenced write glob prefix scan limit and bulk crlf validation', function () {
		// 1. Verify atomic Lua EVAL for releaseLock, setRawIfLockHeld, deleteIfMatches, and literal glob prefix escaping.
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair)->toBeArray();
		[$client, $server] = $pair;
		stream_set_blocking($server, false);

		$responses = ":1\r\n" // releaseLock EVAL
			. ":1\r\n"        // setRawIfLockHeld EVAL
			. ":0\r\n"        // deleteIfMatches EVAL mismatch
			// SCAN for flushAll with prefix "cache[1]:" returns BOTH matching "cache[1]:e:g:k1" and spoofed "cache1:e:g:k2"
			. "*2\r\n\$1\r\n0\r\n*2\r\n\$15\r\ncache[1]:e:g:k1\r\n\$13\r\ncache1:e:g:k2\r\n"
			. ":1\r\n"; // DEL only cache[1]:e:g:k1
		fwrite($server, $responses);

		$driver = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cache[1]:', static fn () => $client);

		expect($driver->releaseLock('lk', 'tok1'))->toBeTrue();
		expect($driver->setRawIfLockHeld('g', 'k1', '{"v":1}', 60, 'lk', 'tok1'))->toBeTrue();
		expect($driver->deleteIfMatches('g', 'k1', '{"v":"stale"}'))->toBeFalse();
		expect($driver->flushAll())->toBe(1);

		$wire     = (string) stream_get_contents($server);
		$commands = wm_test_review_regression_test_parseRespCommands($wire);

		// Command 0: releaseLock emits atomic EVAL with KEYS[1]=lock key, ARGV[1]=token.
		expect($commands[0][0])->toBe('EVAL');
		expect($commands[0][2])->toBe('1');
		expect($commands[0][3])->toBe('cache[1]:lock:lk');
		expect($commands[0][4])->toBe('tok1');

		// Command 1: setRawIfLockHeld emits atomic EVAL with KEYS[1]=lock key, KEYS[2]=entry key, ARGV[1]=token, ARGV[2]=payload, ARGV[3]=ttl.
		expect($commands[1][0])->toBe('EVAL');
		expect($commands[1][2])->toBe('2');
		expect($commands[1][3])->toBe('cache[1]:lock:lk');
		expect($commands[1][4])->toBe('cache[1]:e:g:k1');
		expect($commands[1][5])->toBe('tok1');
		expect($commands[1][6])->toBe('{"v":1}');
		expect($commands[1][7])->toBe('60');

		// Command 2: deleteIfMatches emits atomic EVAL with KEYS[1]=entry key, ARGV[1]=expected payload.
		expect($commands[2][0])->toBe('EVAL');
		expect($commands[2][2])->toBe('1');
		expect($commands[2][3])->toBe('cache[1]:e:g:k1');
		expect($commands[2][4])->toBe('{"v":"stale"}');

		// Command 3: SCAN uses escaped glob pattern cache\[1\]:e:*.
		expect($commands[3])->toBe(['SCAN', '0', 'MATCH', 'cache\\[1\\]:e:*', 'COUNT', '200']);

		// Command 4: DEL only deletes literal-prefix key, never spoofed cache1:e:g:k2.
		expect($commands[4])->toBe(['DEL', 'cache[1]:e:g:k1']);

		$driver->disconnect();
		fclose($server);

		// 2. SCAN hitting maxScanIterations with nonzero cursor throws CacheException (never reports partial flush).
		$pair2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair2)->toBeArray();
		fwrite($pair2[1], "*2\r\n\$2\r\n42\r\n*0\r\n*2\r\n\$2\r\n99\r\n*0\r\n");
		$boundedDriver = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => $pair2[0], 2);

		try {
			$boundedDriver->flushAll();
			$this->fail('Expected CacheException when SCAN does not reach cursor 0 within limit.');
		} catch (CacheException $error) {
			expect($error->getMessage())->toContain('did not complete');
		} finally {
			fclose($pair2[1]);
		}

		// 3. Bulk reply terminator validation: invalid terminator (XX) disconnects and throws CacheException.
		$pair3 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair3)->toBeArray();
		fwrite($pair3[1], "\$5\r\nhelloXX");
		$badTermDriver = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => $pair3[0]);

		try {
			$badTermDriver->getRaw('default', 'k');
			$this->fail('Expected CacheException on malformed bulk reply terminator.');
		} catch (CacheException $error) {
			expect($error->getMessage())->toContain('terminator');
		} finally {
			fclose($pair3[1]);
		}

		// 4. Bulk reply terminator split across separate socket writes is accepted cleanly.
		$pair4 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair4)->toBeArray();
		fwrite($pair4[1], "\$5\r\nhello\r");
		fwrite($pair4[1], "\n");
		$splitDriver = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => $pair4[0]);
		expect($splitDriver->getRaw('default', 'k'))->toBe('hello');
		$splitDriver->disconnect();
		fclose($pair4[1]);
	});

it('json codec depth parity across queue enqueue heartbeat and checkpoint', function () {
		// Depth 31 (ENCODE_DEPTH) succeeds on encode AND decodes cleanly via both storage backends.
		$depth31 = ['leaf' => 'ok'];

		for ($i = 1; $i < JsonCodec::ENCODE_DEPTH; $i++) {
			$depth31 = ['n' => $depth31];
		}

		foreach ([new MemoryQueueStorage(), new MariaDbQueueStorage(new SqliteMariaDbCompatAdapter())] as $storage) {
			$queue = new QueueService($storage);
			$id    = $queue->enqueue('deep_q', $depth31, null, 3, 0, $depth31);
			$item  = $queue->claim('deep_q', 30);
			expect($item)->toBeInstanceOf(QueueItem::class);
			expect($item->id)->toBe($id);
			expect($item->payload)->toBe($depth31);
			expect($item->cursor)->toBe($depth31);
			expect($queue->heartbeat($item->id, $item->leaseToken, 30, $depth31))->toBeTrue();
			expect($queue->checkpoint($item->id, $item->leaseToken, $depth31))->toBeTrue();
		}

		// Depth 32 (exceeding ENCODE_DEPTH = 31) is rejected upfront on enqueue, heartbeat, and checkpoint.
		$depth32 = ['n' => $depth31];
		$queue   = new QueueService(new MemoryQueueStorage());

		try {
			$queue->enqueue('deep_q', $depth32);
			$this->fail('Expected CacheException for depth-32 payload.');
		} catch (CacheException $error) {
			expect($error->getMessage())->toContain('JSON encoding failed');
		}

		$okId    = $queue->enqueue('deep_q', ['ok' => true]);
		$claimed = $queue->claim('deep_q', 30);
		expect($claimed)->not->toBeNull();

		try {
			$queue->heartbeat($okId, $claimed->leaseToken, 30, $depth32);
			$this->fail('Expected CacheException for depth-32 heartbeat cursor.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}

		try {
			$queue->checkpoint($okId, $claimed->leaseToken, $depth32);
			$this->fail('Expected CacheException for depth-32 checkpoint cursor.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}
	});

it('mcp abilities pagination boundaries256 and257', function () {
		$cache = new CacheService(new MemoryDriver(500));
		$queue = new QueueService(new MemoryQueueStorage());

		for ($i = 1; $i <= 256; $i++) {
			$cache->set('k', 'v', 300, sprintf('g_%03d', $i));
			$queue->enqueue(sprintf('q_%03d', $i), ['i' => $i]);
		}

		$abilities = [];
		$registrar = new class ($abilities) {
			/** @var array<string, array<string, mixed>> */
			public array $items;

			/** @param array<string, array<string, mixed>> $ref */
			public function __construct(array &$ref) {
				$this->items = &$ref;
			}

			/** @param string $name @param array<string, mixed> $def */
			public function register(string $name, array $def): void {
				$this->items[$name] = $def;
			}
		};

		McpAbilities::register($registrar, static fn (): CacheService => $cache, static fn (): QueueService => $queue, static fn (int $u): bool => true);

		// Exactly 256 records: fits in 1 page, hasMore = false.
		$g256 = ($abilities['cache-list-groups']['execute'])(1, new \stdClass());
		expect($g256['groups'])->toHaveCount(256);
		expect($g256['total'])->toBe(256);
		expect($g256['hasMore'])->toBeFalse();

		$q256 = ($abilities['cache-queue-status']['execute'])(1, new \stdClass());
		expect($q256['queues'])->toHaveCount(256);
		expect($q256['total'])->toBe(256);
		expect($q256['hasMore'])->toBeFalse();

		// 257th record: first page capped at 256 with hasMore = true; offset 256 returns record #257!
		$cache->set('k', 'v', 300, 'g_257');
		$queue->enqueue('q_257', ['i' => 257]);

		$gPage1 = ($abilities['cache-list-groups']['execute'])(1, new \stdClass());
		expect($gPage1['groups'])->toHaveCount(256);
		expect($gPage1['total'])->toBe(257);
		expect($gPage1['hasMore'])->toBeTrue();

		$gPage2 = ($abilities['cache-list-groups']['execute'])(1, (object) ['offset' => 256, 'limit' => 256]);
		expect($gPage2['groups'])->toHaveCount(1);
		expect($gPage2['groups'][0]['group'])->toBe('g_257');
		expect($gPage2['hasMore'])->toBeFalse();

		$qPage1 = ($abilities['cache-queue-status']['execute'])(1, new \stdClass());
		expect($qPage1['queues'])->toHaveCount(256);
		expect($qPage1['total'])->toBe(257);
		expect($qPage1['hasMore'])->toBeTrue();

		$qPage2 = ($abilities['cache-queue-status']['execute'])(1, (object) ['offset' => 256, 'limit' => 256]);
		expect($qPage2['queues'])->toHaveCount(1);
		expect($qPage2['queues'][0]['queue'])->toBe('q_257');
		expect($qPage2['hasMore'])->toBeFalse();
	});

it('shared cross process metrics aggregation across maria db apcu and redis', function () {
		// 1. MariaDB (SQLite adapter) cross-process aggregation.
		$db      = new SqliteMariaDbCompatAdapter();
		$webProc = new CacheService(new MariaDbDriver($db));
		$webProc->set('k1', 'v1', 300);
		$webProc->get('k1');
		$webProc->get('k1');
		$webProc->get('missing');
		$webProc->flushMetrics();

		$scriptServerProc = new CacheService(new MariaDbDriver($db));
		$collector        = new CacheMetricsCollector($scriptServerProc, new QueueService(new MemoryQueueStorage()));
		$collected        = $collector->collect();
		expect($collected['hits'])->toBe(2);
		expect($collected['misses'])->toBe(1);
		expect($collected['hit_ratio_pct'])->toBeGreaterThan(66.0);

		// 2. APCu cross-process aggregation.
		$store      = new InMemoryApcuStore();
		$apcuWeb    = new CacheService(new ApcuDriver('shared:', $store));
		$apcuWeb->set('a', 1, 60);
		$apcuWeb->get('a');
		$apcuWeb->flushMetrics();

		$apcuReader = new CacheService(new ApcuDriver('shared:', $store));
		expect($apcuReader->stats()['hits'])->toBe(1);
		expect($apcuReader->stats()['writes'])->toBe(1);

		// 3. Redis cross-process counter write/read (atomic EVAL + HGETALL).
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair)->toBeArray();
		fwrite($pair[1], ":1\r\n*4\r\n\$4\r\nhits\r\n\$1\r\n3\r\n\$6\r\nmisses\r\n\$1\r\n1\r\n");
		$redisDriver = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => $pair[0]);
		$redisDriver->recordCounters(['hits' => 3, 'misses' => 1]);
		expect($redisDriver->readCounters())->toBe(['hits' => 3, 'misses' => 1]);
		$redisDriver->disconnect();
		fclose($pair[1]);
	});

it('maria db queue reclaim surfaces update failure', function () {
		$failingDb = new class () implements DbAdapter {
			public function execute(string $sql, array $params = []): bool {
				return false;
			}

			public function fetchCell(string $sql, array $params = []): mixed {
				return null;
			}

			public function fetchRow(string $sql, array $params = []): ?array {
				return null;
			}

			public function fetchAssoc(string $sql, array $params = []): array {
				return [];
			}

			public function lastInsertId(): int {
				return 0;
			}

			public function affectedRows(): int {
				return 0;
			}
		};

		$storage = new MariaDbQueueStorage($failingDb);

		try {
			$storage->reclaimExpiredLeases('q1', 1700000000);
			$this->fail('Expected CacheException on scoped reclaim failure.');
		} catch (CacheException $error) {
			expect($error->getMessage())->toContain('q1');
		}

		try {
			$storage->reclaimExpiredLeases(null, 1700000000);
			$this->fail('Expected CacheException on global reclaim failure.');
		} catch (CacheException $error) {
			expect($error->getMessage())->toContain('reclaim expired');
		}
	});

it('memory queue numeric names and empty bucket cleanup', function () {
		$now     = 1700000000;
		$storage = new MemoryQueueStorage();
		$queue   = new QueueService($storage, 10, 3, 65536, 5, static function () use (&$now): int {
			return $now;
		});

		// Numeric queue names '42' and '042' remain distinct and global reclaim does not throw TypeError.
		$id42  = $queue->enqueue('42', ['q' => '42']);
		$id042 = $queue->enqueue('042', ['q' => '042']);
		$c42   = $queue->claim('42', 5);
		$c042  = $queue->claim('042', 5);
		expect($c42)->not->toBeNull();
		expect($c042)->not->toBeNull();
		expect($c42->id)->toBe($id42);
		expect($c042->id)->toBe($id042);

		$now += 10;
		expect($queue->reclaimExpiredLeases())->toBe(2);

		// Numeric cache tags stay strings through validateTags().
		expect(CacheKeyValidator::validateTags(['42', '042']))->toBe(['042', '42']);

		// Drain both queues and confirm empty leasedByQueue and pendingHeaps buckets are removed.
		$r1 = $queue->claim('42', 10);
		$r2 = $queue->claim('042', 10);
		expect($r1)->not->toBeNull();
		expect($r2)->not->toBeNull();
		expect($queue->complete($r1->id, $r1->leaseToken))->toBeTrue();
		expect($queue->complete($r2->id, $r2->leaseToken))->toBeTrue();

		$refLeased = new \ReflectionProperty(MemoryQueueStorage::class, 'leasedByQueue');
		$refHeaps  = new \ReflectionProperty(MemoryQueueStorage::class, 'pendingHeaps');
		expect($refLeased->getValue($storage))->toBe([]);
		expect($refHeaps->getValue($storage))->toBe([]);
	});

it('script server preserves caller error reporting', function () {
		$script = dirname(__DIR__, 2) . '/scripts/ss_cache_stats.php';
		$code   = sprintf(
			'error_reporting(E_ALL); $called_by_script_server = true; require %s; echo error_reporting();',
			var_export($script, true)
		);
		$proc = proc_open(
			[PHP_BINARY, '-r', $code],
			[1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
			$pipes
		);
		expect($proc)->toBeResource();
		$stdout = (string) stream_get_contents($pipes[1]);
		$stderr = (string) stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		$exitCode = proc_close($proc);

		expect($exitCode)->toBe(0, $stderr);
		expect(trim($stdout))->toBe((string) E_ALL);
	});

it('maria db and apcu fenced writes and queue public error codes', function () {
		$now = 1700000000;
		$db  = new SqliteMariaDbCompatAdapter();
		$mdb = new MariaDbDriver($db, static function () use (&$now): int {
			return $now;
		});

		expect($mdb->acquireLock('lk', 'tok1', 10))->toBeTrue();
		expect($mdb->setRawIfLockHeld('g', 'k', '{"v":"bad"}', 60, 'lk', 'wrong-tok'))->toBeFalse();
		expect($mdb->setRawIfLockHeld('g', 'k', '{"v":"ok"}', 60, 'lk', 'tok1'))->toBeTrue();
		expect($mdb->deleteIfMatches('g', 'k', '{"v":"other"}'))->toBeFalse();
		expect($mdb->deleteIfMatches('g', 'k', '{"v":"ok"}'))->toBeTrue();

		// Expired unreclaimed lock row must reject setRawIfLockHeld even with matching token.
		$now += 15;
		expect($mdb->setRawIfLockHeld('g', 'k', '{"v":"after-expiry"}', 60, 'lk', 'tok1'))->toBeFalse();
		expect($mdb->getRaw('g', 'k'))->toBeNull();

		// Numeric cache tags ('42' and '042') survive decodeEnvelope() and invalidate independently even with TTL 0.
		$tagCache = new CacheService(new MemoryDriver(50));
		expect($tagCache->set('num_a', 'val-42', 0, 'default', ['42']))->toBeTrue();
		expect($tagCache->set('num_b', 'val-042', 0, 'default', ['042']))->toBeTrue();
		expect($tagCache->get('num_a'))->toBe('val-42');
		expect($tagCache->get('num_b'))->toBe('val-042');
		expect($tagCache->invalidateTags(['42']))->toBe(1);
		expect($tagCache->get('num_a'))->toBeNull();
		expect($tagCache->get('num_b'))->toBe('val-042');

		// Heartbeat at or after lease expiry must be rejected on both MemoryQueueStorage and MariaDbQueueStorage.
		foreach ([new MemoryQueueStorage(), new MariaDbQueueStorage(new SqliteMariaDbCompatAdapter())] as $storage) {
			$qNow = 1700000000;
			$q    = new QueueService($storage, 10, 1, 65536, 5, static function () use (&$qNow): int {
				return $qNow;
			});
			$itemId = $q->enqueue('exp_hb', ['x' => 1], null, 1);
			$leased = $q->claim('exp_hb', 10);
			expect($leased)->not->toBeNull();
			$qNow += 10; // Exactly at lease_until
			expect($q->heartbeat($itemId, $leased->leaseToken, 30, ['step' => 2]))->toBeFalse();
			expect($q->reclaimExpiredLeases('exp_hb'))->toBe(1);
			$deadItem = $q->find($itemId);
			expect($deadItem)->not->toBeNull();
			expect($deadItem->status)->toBe(QueueItem::STATUS_DEAD);
		}

		$store = new InMemoryApcuStore();
		$apcu  = new ApcuDriver('f:', $store);
		expect($apcu->acquireLock('lk', 'tok1', 10))->toBeTrue();
		expect($apcu->setRawIfLockHeld('g', 'k', '{"v":"bad"}', 60, 'lk', 'wrong'))->toBeFalse();
		expect($apcu->setRawIfLockHeld('g', 'k', '{"v":"ok"}', 60, 'lk', 'tok1'))->toBeTrue();
		expect($apcu->deleteIfMatches('g', 'k', '{"v":"ok"}'))->toBeFalse();
		$store->enabled = false;
		expect($apcu->setRawIfLockHeld('g', 'k', '{"v":"ok"}', 60, 'lk', 'tok1'))->toBeFalse();

		// Verify all allowlisted exception mappings in QueueService::runBatch().
		$queue = new QueueService(new MemoryQueueStorage(), 30, 1, 65536, 5);
		$cases = [
			[new CacheException('secret1'), 'CACHE_ERROR'],
			[new \InvalidArgumentException('secret2'), 'INVALID_ARGUMENT'],
			[new \DomainException('secret3'), 'DOMAIN_ERROR'],
			[new \LogicException('secret4'), 'LOGIC_ERROR'],
			[new \Error('secret5'), 'INTERNAL_ERROR'],
			[new \Exception('secret6'), 'HANDLER_EXCEPTION'],
		];

		foreach ($cases as $idx => [$throwable, $expectedCode]) {
			$qName = 'err_q_' . $idx;
			$id    = $queue->enqueue($qName, ['i' => $idx], null, 1);
			$queue->runBatch($qName, static function (QueueItem $item) use ($throwable): array {
				throw $throwable;
			}, 1, 5);
			$dead = $queue->find($id);
			expect($dead)->not->toBeNull();
			expect($dead->lastError)->toBe($expectedCode);
		}
	});
