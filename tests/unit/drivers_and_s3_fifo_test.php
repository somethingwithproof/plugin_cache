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
use Somethingwithproof\Cache\Cache\CacheException;
use Somethingwithproof\Cache\Cache\MariaDbDriver;
use Somethingwithproof\Cache\Cache\MemoryDriver;
use Somethingwithproof\Cache\Cache\NativeApcuStore;
use Somethingwithproof\Cache\Cache\RedisDriver;

it('memory driver s3 fifo scan resistance promotion and ghost queue', function () {
		$now    = 1700000000;
		$driver = new MemoryDriver(20, static function () use (&$now): int {
			return $now;
		});

		// Insert 2 hot items and hit them so freq > 0 before scanning.
		$driver->setRaw('hot', 'k1', '{"v":"hot1"}', 0);
		$driver->setRaw('hot', 'k2', '{"v":"hot2"}', 0);
		expect($driver->getRaw('hot', 'k1'))->toBe('{"v":"hot1"}');
		expect($driver->getRaw('hot', 'k1'))->toBe('{"v":"hot1"}');
		expect($driver->getRaw('hot', 'k2'))->toBe('{"v":"hot2"}');

		// Run a sequential one-hit-wonder scan of 80 keys (4x capacity).
		for ($i = 0; $i < 80; $i++) {
			$driver->setRaw('scan', 'onehit_' . $i, '{"v":' . $i . '}', 0);
		}

		// Hot items promoted from S to M must survive the entire scan!
		expect($driver->getRaw('hot', 'k1'))->toBe('{"v":"hot1"}');
		expect($driver->getRaw('hot', 'k2'))->toBe('{"v":"hot2"}');

		$metrics = $driver->metrics();
		expect($metrics['healthy'])->toBeTrue();
		expect($metrics['details']['policy'])->toBe('s3-fifo');
		expect($metrics['entries'])->toBeLessThanOrEqual(20);
		expect($metrics['details']['evictions'])->toBeGreaterThan(0);
		expect($metrics['details']['promotions'])->toBeGreaterThanOrEqual(2);

		// Re-inserting a recently evicted scan key (in ghost queue G) admits directly into M,
		// while a newer scan key still within total capacity remains resident in S.
		expect($driver->getRaw('scan', 'onehit_70'))->toBe('{"v":70}');
		$driver->setRaw('scan', 'onehit_55', '{"v":"reseen"}', 0);
		expect($driver->metrics()['details']['ghostHits'])->toBeGreaterThanOrEqual(1);

		// Verify M second-chance eviction works when filling M completely.
		for ($j = 0; $j < 30; $j++) {
			$driver->setRaw('main_fill', 'm_' . $j, '{"v":' . $j . '}', 0);
			$driver->getRaw('main_fill', 'm_' . $j);
		}

		expect($driver->metrics()['entries'])->toBeLessThanOrEqual(20);
		expect($driver->ping())->toBeTrue();

		// Verify lock expiry and token fencing.
		expect($driver->acquireLock('lk', 'tokA', 5))->toBeTrue();
		expect($driver->acquireLock('lk', 'tokB', 5))->toBeFalse();
		expect($driver->releaseLock('lk', 'tokB'))->toBeFalse();
		$now += 6;
		expect($driver->acquireLock('lk', 'tokB', 5))->toBeTrue();
		expect($driver->releaseLock('lk', 'tokB'))->toBeTrue();
		expect($driver->releaseLock('lk', 'tokB'))->toBeFalse();
	});

it('apcu driver with in memory store and native fallback', function () {
		$store  = new InMemoryApcuStore();
		$driver = new ApcuDriver('test:', $store);

		expect($driver->name())->toBe('apcu');
		expect($driver->ping())->toBeTrue();
		expect($driver->setRaw('devices', 'd1', '{"v":1}', 60, ['device:1']))->toBeTrue();
		expect($driver->getRaw('devices', 'd1'))->toBe('{"v":1}');
		expect($driver->groupCounts())->toBe(['devices' => 1]);

		// Group flush advances generation in O(1) without affecting other groups.
		$driver->setRaw('other', 'o1', '{"v":2}', 60);
		expect($driver->flushGroup('devices'))->toBe(1);
		expect($driver->getRaw('devices', 'd1'))->toBeNull();
		expect($driver->getRaw('other', 'o1'))->toBe('{"v":2}');

		// Global flush advances namespace generation.
		expect($driver->flushAll())->toBe(1);
		expect($driver->getRaw('other', 'o1'))->toBeNull();
		expect($driver->pruneExpired())->toBe(0);

		// Tag counters and locks.
		expect($driver->getTagChecksums(['device:1']))->toBe(['device:1' => 0]);
		expect($driver->incrementTags(['device:1']))->toBe(['device:1' => 1]);
		expect($driver->incrementTags(['device:1']))->toBe(['device:1' => 2]);
		expect($driver->acquireLock('l1', 'tok1', 10))->toBeTrue();
		expect($driver->acquireLock('l1', 'tok2', 10))->toBeFalse();
		expect($driver->releaseLock('l1', 'tok2'))->toBeFalse();
		expect($driver->releaseLock('l1', 'tok1'))->toBeTrue();
		expect($driver->setRaw('g', 'k', '{"v":1}', 60))->toBeTrue();
		expect($driver->delete('g', 'k'))->toBeTrue();

		$metrics = $driver->metrics();
		expect($metrics['healthy'])->toBeTrue();
		expect($metrics['driver'])->toBe('apcu');

		// Disabled APCu store degrades gracefully without throwing.
		$store->enabled = false;
		expect($driver->ping())->toBeFalse();
		expect($driver->getRaw('g', 'k'))->toBeNull();
		expect($driver->setRaw('g', 'k', '{}', 60))->toBeFalse();
		expect($driver->delete('g', 'k'))->toBeFalse();
		expect($driver->flushGroup('g'))->toBe(0);
		expect($driver->flushAll())->toBe(0);
		expect($driver->incrementTags(['t']))->toBe(['t' => 0]);
		expect($driver->acquireLock('l', 't', 5))->toBeFalse();
		expect($driver->releaseLock('l', 't'))->toBeFalse();
		expect($driver->groupCounts())->toBe([]);

		// NativeApcuStore safe behavior when ext-apcu is absent in CLI.
		$native = new NativeApcuStore();

		if (!$native->isEnabled()) {
			$ok = true;
			expect($native->fetch('k', $ok))->toBeFalse();
			expect($ok)->toBeFalse();
			expect($native->store('k', 'v'))->toBeFalse();
			expect($native->add('k', 'v'))->toBeFalse();
			expect($native->delete('k'))->toBeFalse();
			expect($native->inc('k'))->toBeFalse();
			expect($native->info())->toBe([]);
		}
	});

it('maria db driver against sqlite adapter', function () {
		$now    = 1700000000;
		$db     = new SqliteMariaDbCompatAdapter();
		$driver = new MariaDbDriver($db, static function () use (&$now): int {
			return $now;
		});

		expect($driver->name())->toBe('mariadb');
		expect($driver->ping())->toBeTrue();
		expect($driver->setRaw('devices', 'd1', '{"v":"alpha"}', 30, ['device:1']))->toBeTrue();
		expect($driver->getRaw('devices', 'd1'))->toBe('{"v":"alpha"}');
		expect($driver->setRaw('devices', 'd1', '{"v":"beta"}', 30, ['device:1']))->toBeTrue();
		expect($driver->getRaw('devices', 'd1'))->toBe('{"v":"beta"}');
		expect($driver->setRaw('sites', 's1', '{"v":"sjc1"}', 0))->toBeTrue();
		expect($driver->groupCounts())->toBe(['devices' => 1, 'sites' => 1]);

		// Tag counters.
		expect($driver->getTagChecksums([]))->toBe([]);
		expect($driver->incrementTags([]))->toBe([]);
		expect($driver->getTagChecksums(['device:1']))->toBe(['device:1' => 0]);
		expect($driver->incrementTags(['device:1']))->toBe(['device:1' => 1]);
		expect($driver->incrementTags(['device:1']))->toBe(['device:1' => 2]);

		// Locks and expiry.
		expect($driver->acquireLock('l1', 't1', 10))->toBeTrue();
		expect($driver->acquireLock('l1', 't2', 10))->toBeFalse();
		expect($driver->releaseLock('l1', 't2'))->toBeFalse();
		expect($driver->releaseLock('l1', 't1'))->toBeTrue();

		// Expired row metrics & pruning.
		$now += 35;
		$metrics = $driver->metrics();
		expect($metrics['healthy'])->toBeTrue();
		expect($metrics['entries'])->toBe(1);
		expect($metrics['expired'])->toBe(1);
		expect($driver->pruneExpired())->toBe(1);

		// Expired read eviction.
		$driver->setRaw('tmp', 'k', '{"v":1}', 5);
		$now += 6;
		expect($driver->getRaw('tmp', 'k'))->toBeNull();

		// Delete, flushGroup, flushAll.
		$driver->setRaw('g1', 'a', '{"v":1}', 0);
		$driver->setRaw('g2', 'b', '{"v":2}', 0);
		expect($driver->delete('g1', 'a'))->toBeTrue();
		expect($driver->delete('g1', 'a'))->toBeFalse();
		expect($driver->flushGroup('g2'))->toBe(1);
		expect($driver->flushAll())->toBeGreaterThanOrEqual(1);
	});

it('redis driver resp2 protocol over real socket pair', function () {
		expect(RedisDriver::encodeCommand(['PING', 'hi']))->toBe("*2\r\n\$4\r\nPING\r\n\$2\r\nhi\r\n");

		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair)->toBeArray();
		[$client, $server] = $pair;

		// Pre-populate scripted RESP2 responses for:
		// 1. AUTH secret -> +OK
		// 2. SELECT 2 -> +OK
		// 3. PING -> +PONG
		// 4. SET cacti:e:g:k ... EX 60 -> +OK
		// 5. GET cacti:e:g:k -> $12\r\n{"v":"pong"}\r\n
		// 6. DEL cacti:e:g:k -> :1
		// 7. MGET cacti:tag:t1 cacti:tag:t2 -> *2\r\n$1\r\n3\r\n$-1\r\n
		// 8. EVAL atomic incrementTags cacti:tag:t1 -> *1\r\n:4\r\n
		// 9. SET cacti:lock:lk tok NX EX 15 -> +OK
		// 10. EVAL compare-and-delete cacti:lock:lk tok -> :1
		// 11. SCAN 0 MATCH cacti:e:* COUNT 200 -> *2\r\n$1\r\n0\r\n*2\r\n$13\r\ncacti:e:g1:k1\r\n$13\r\ncacti:e:g1:k2\r\n
		// 12. SCAN 0 MATCH cacti:e:g1:* COUNT 200 -> *2\r\n$1\r\n0\r\n*1\r\n$13\r\ncacti:e:g1:k1\r\n
		// 13. DEL cacti:e:g1:k1 -> :1
		// 14. SCAN 0 MATCH cacti:e:* COUNT 200 -> *2\r\n$1\r\n0\r\n*0\r\n
		// 15. PING -> +PONG (metrics)
		// 16. DBSIZE -> :42 (metrics)
		$responses = "+OK\r\n"
			. "+OK\r\n"
			. "+PONG\r\n"
			. "+OK\r\n"
			. "\$12\r\n{\"v\":\"pong\"}\r\n"
			. ":1\r\n"
			. "*2\r\n\$1\r\n3\r\n\$-1\r\n"
			. "*1\r\n:4\r\n"
			. "+OK\r\n"
			. ":1\r\n"
			. "*2\r\n\$1\r\n0\r\n*2\r\n\$13\r\ncacti:e:g1:k1\r\n\$13\r\ncacti:e:g1:k2\r\n"
			. "*2\r\n\$1\r\n0\r\n*1\r\n\$13\r\ncacti:e:g1:k1\r\n"
			. ":1\r\n"
			. "*2\r\n\$1\r\n0\r\n*0\r\n"
			. "+PONG\r\n"
			. ":42\r\n";

		fwrite($server, $responses);

		$capturedUri     = '';
		$capturedOptions = [];
		$driver          = new RedisDriver(
			'redis.internal',
			6380,
			true,
			2,
			1.5,
			'secret-pw',
			'cacti:',
			static function (string $uri, float $timeout, $context) use ($client, &$capturedUri, &$capturedOptions) {
				$capturedUri     = $uri;
				$capturedOptions = stream_context_get_options($context);

				return $client;
			}
		);

		expect($driver->name())->toBe('redis');
		expect($driver->ping())->toBeTrue();
		expect($capturedUri)->toBe('tls://redis.internal:6380');
		expect($capturedOptions['ssl']['verify_peer'] ?? false)->toBeTrue();
		expect($capturedOptions['ssl']['verify_peer_name'] ?? false)->toBeTrue();

		expect($driver->setRaw('g', 'k', '{"v":"pong"}', 60))->toBeTrue();
		expect($driver->getRaw('g', 'k'))->toBe('{"v":"pong"}');
		expect($driver->delete('g', 'k'))->toBeTrue();
		expect($driver->getTagChecksums(['t1', 't2']))->toBe(['t1' => 3, 't2' => 0]);
		expect($driver->incrementTags(['t1']))->toBe(['t1' => 4]);
		expect($driver->acquireLock('lk', 'tok', 15))->toBeTrue();
		expect($driver->releaseLock('lk', 'tok'))->toBeTrue();
		expect($driver->groupCounts())->toBe(['g1' => 2]);
		expect($driver->flushGroup('g1'))->toBe(1);
		expect($driver->flushAll())->toBe(0);
		expect($driver->pruneExpired())->toBe(0);

		$metrics = $driver->metrics();
		expect($metrics['healthy'])->toBeTrue();
		expect($metrics['entries'])->toBe(42);
		expect($metrics['details'])->not->toHaveKey('password');

		$driver->disconnect();
		fclose($server);
	});

it('redis driver error handling', function () {
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair)->toBeArray();
		[$client, $server] = $pair;

		fwrite($server, "-ERR NOAUTH Authentication required\r\n");

		$driver = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => $client);

		try {
			expect(static function () use ($driver): void {
				$driver->getRaw('default', 'k');
			})->toThrow(CacheException::class, 'NOAUTH');
		} finally {
			fclose($server);
		}
	});
