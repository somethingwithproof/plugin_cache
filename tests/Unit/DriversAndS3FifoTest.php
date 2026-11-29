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

use PHPUnit\Framework\TestCase;
use Somethingwithproof\Cache\Cache\ApcuDriver;
use Somethingwithproof\Cache\Cache\CacheException;
use Somethingwithproof\Cache\Cache\MariaDbDriver;
use Somethingwithproof\Cache\Cache\MemoryDriver;
use Somethingwithproof\Cache\Cache\NativeApcuStore;
use Somethingwithproof\Cache\Cache\RedisDriver;

final class DriversAndS3FifoTest extends TestCase {
	public function testMemoryDriverS3FifoScanResistancePromotionAndGhostQueue(): void {
		$now    = 1700000000;
		$driver = new MemoryDriver(20, static function () use (&$now): int {
			return $now;
		});

		// Insert 2 hot items and hit them so freq > 0 before scanning.
		$driver->setRaw('hot', 'k1', '{"v":"hot1"}', 0);
		$driver->setRaw('hot', 'k2', '{"v":"hot2"}', 0);
		$this->assertSame('{"v":"hot1"}', $driver->getRaw('hot', 'k1'));
		$this->assertSame('{"v":"hot1"}', $driver->getRaw('hot', 'k1'));
		$this->assertSame('{"v":"hot2"}', $driver->getRaw('hot', 'k2'));

		// Run a sequential one-hit-wonder scan of 80 keys (4x capacity).
		for ($i = 0; $i < 80; $i++) {
			$driver->setRaw('scan', 'onehit_' . $i, '{"v":' . $i . '}', 0);
		}

		// Hot items promoted from S to M must survive the entire scan!
		$this->assertSame('{"v":"hot1"}', $driver->getRaw('hot', 'k1'));
		$this->assertSame('{"v":"hot2"}', $driver->getRaw('hot', 'k2'));

		$metrics = $driver->metrics();
		$this->assertTrue($metrics['healthy']);
		$this->assertSame('s3-fifo', $metrics['details']['policy']);
		$this->assertLessThanOrEqual(20, $metrics['entries']);
		$this->assertGreaterThan(0, $metrics['details']['evictions']);
		$this->assertGreaterThanOrEqual(2, $metrics['details']['promotions']);

		// Re-inserting a recently evicted scan key (in ghost queue G) admits directly into M,
		// while a newer scan key still within total capacity remains resident in S.
		$this->assertSame('{"v":70}', $driver->getRaw('scan', 'onehit_70'));
		$driver->setRaw('scan', 'onehit_55', '{"v":"reseen"}', 0);
		$this->assertGreaterThanOrEqual(1, $driver->metrics()['details']['ghostHits']);

		// Verify M second-chance eviction works when filling M completely.
		for ($j = 0; $j < 30; $j++) {
			$driver->setRaw('main_fill', 'm_' . $j, '{"v":' . $j . '}', 0);
			$driver->getRaw('main_fill', 'm_' . $j);
		}

		$this->assertLessThanOrEqual(20, $driver->metrics()['entries']);
		$this->assertTrue($driver->ping());

		// Verify lock expiry and token fencing.
		$this->assertTrue($driver->acquireLock('lk', 'tokA', 5));
		$this->assertFalse($driver->acquireLock('lk', 'tokB', 5));
		$this->assertFalse($driver->releaseLock('lk', 'tokB'));
		$now += 6;
		$this->assertTrue($driver->acquireLock('lk', 'tokB', 5));
		$this->assertTrue($driver->releaseLock('lk', 'tokB'));
		$this->assertFalse($driver->releaseLock('lk', 'tokB'));
	}

	public function testApcuDriverWithInMemoryStoreAndNativeFallback(): void {
		$store  = new InMemoryApcuStore();
		$driver = new ApcuDriver('test:', $store);

		$this->assertSame('apcu', $driver->name());
		$this->assertTrue($driver->ping());
		$this->assertTrue($driver->setRaw('devices', 'd1', '{"v":1}', 60, ['device:1']));
		$this->assertSame('{"v":1}', $driver->getRaw('devices', 'd1'));
		$this->assertSame(['devices' => 1], $driver->groupCounts());

		// Group flush advances generation in O(1) without affecting other groups.
		$driver->setRaw('other', 'o1', '{"v":2}', 60);
		$this->assertSame(1, $driver->flushGroup('devices'));
		$this->assertNull($driver->getRaw('devices', 'd1'));
		$this->assertSame('{"v":2}', $driver->getRaw('other', 'o1'));

		// Global flush advances namespace generation.
		$this->assertSame(1, $driver->flushAll());
		$this->assertNull($driver->getRaw('other', 'o1'));
		$this->assertSame(0, $driver->pruneExpired());

		// Tag counters and locks.
		$this->assertSame(['device:1' => 0], $driver->getTagChecksums(['device:1']));
		$this->assertSame(['device:1' => 1], $driver->incrementTags(['device:1']));
		$this->assertSame(['device:1' => 2], $driver->incrementTags(['device:1']));
		$this->assertTrue($driver->acquireLock('l1', 'tok1', 10));
		$this->assertFalse($driver->acquireLock('l1', 'tok2', 10));
		$this->assertFalse($driver->releaseLock('l1', 'tok2'));
		$this->assertTrue($driver->releaseLock('l1', 'tok1'));
		$this->assertTrue($driver->setRaw('g', 'k', '{"v":1}', 60));
		$this->assertTrue($driver->delete('g', 'k'));

		$metrics = $driver->metrics();
		$this->assertTrue($metrics['healthy']);
		$this->assertSame('apcu', $metrics['driver']);

		// Disabled APCu store degrades gracefully without throwing.
		$store->enabled = false;
		$this->assertFalse($driver->ping());
		$this->assertNull($driver->getRaw('g', 'k'));
		$this->assertFalse($driver->setRaw('g', 'k', '{}', 60));
		$this->assertFalse($driver->delete('g', 'k'));
		$this->assertSame(0, $driver->flushGroup('g'));
		$this->assertSame(0, $driver->flushAll());
		$this->assertSame(['t' => 0], $driver->incrementTags(['t']));
		$this->assertFalse($driver->acquireLock('l', 't', 5));
		$this->assertFalse($driver->releaseLock('l', 't'));
		$this->assertSame([], $driver->groupCounts());

		// NativeApcuStore safe behavior when ext-apcu is absent in CLI.
		$native = new NativeApcuStore();

		if (!$native->isEnabled()) {
			$ok = true;
			$this->assertFalse($native->fetch('k', $ok));
			$this->assertFalse($ok);
			$this->assertFalse($native->store('k', 'v'));
			$this->assertFalse($native->add('k', 'v'));
			$this->assertFalse($native->delete('k'));
			$this->assertFalse($native->inc('k'));
			$this->assertSame([], $native->info());
		}
	}

	public function testMariaDbDriverAgainstSqliteAdapter(): void {
		$now    = 1700000000;
		$db     = new SqliteMariaDbCompatAdapter();
		$driver = new MariaDbDriver($db, static function () use (&$now): int {
			return $now;
		});

		$this->assertSame('mariadb', $driver->name());
		$this->assertTrue($driver->ping());
		$this->assertTrue($driver->setRaw('devices', 'd1', '{"v":"alpha"}', 30, ['device:1']));
		$this->assertSame('{"v":"alpha"}', $driver->getRaw('devices', 'd1'));
		$this->assertTrue($driver->setRaw('devices', 'd1', '{"v":"beta"}', 30, ['device:1']));
		$this->assertSame('{"v":"beta"}', $driver->getRaw('devices', 'd1'));
		$this->assertTrue($driver->setRaw('sites', 's1', '{"v":"sjc1"}', 0));
		$this->assertSame(['devices' => 1, 'sites' => 1], $driver->groupCounts());

		// Tag counters.
		$this->assertSame([], $driver->getTagChecksums([]));
		$this->assertSame([], $driver->incrementTags([]));
		$this->assertSame(['device:1' => 0], $driver->getTagChecksums(['device:1']));
		$this->assertSame(['device:1' => 1], $driver->incrementTags(['device:1']));
		$this->assertSame(['device:1' => 2], $driver->incrementTags(['device:1']));

		// Locks and expiry.
		$this->assertTrue($driver->acquireLock('l1', 't1', 10));
		$this->assertFalse($driver->acquireLock('l1', 't2', 10));
		$this->assertFalse($driver->releaseLock('l1', 't2'));
		$this->assertTrue($driver->releaseLock('l1', 't1'));

		// Expired row metrics & pruning.
		$now += 35;
		$metrics = $driver->metrics();
		$this->assertTrue($metrics['healthy']);
		$this->assertSame(1, $metrics['entries']);
		$this->assertSame(1, $metrics['expired']);
		$this->assertSame(1, $driver->pruneExpired());

		// Expired read eviction.
		$driver->setRaw('tmp', 'k', '{"v":1}', 5);
		$now += 6;
		$this->assertNull($driver->getRaw('tmp', 'k'));

		// Delete, flushGroup, flushAll.
		$driver->setRaw('g1', 'a', '{"v":1}', 0);
		$driver->setRaw('g2', 'b', '{"v":2}', 0);
		$this->assertTrue($driver->delete('g1', 'a'));
		$this->assertFalse($driver->delete('g1', 'a'));
		$this->assertSame(1, $driver->flushGroup('g2'));
		$this->assertGreaterThanOrEqual(1, $driver->flushAll());
	}

	public function testRedisDriverResp2ProtocolOverRealSocketPair(): void {
		$this->assertSame("*2\r\n\$4\r\nPING\r\n\$2\r\nhi\r\n", RedisDriver::encodeCommand(['PING', 'hi']));

		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		$this->assertIsArray($pair);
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

		$this->assertSame('redis', $driver->name());
		$this->assertTrue($driver->ping());
		$this->assertSame('tls://redis.internal:6380', $capturedUri);
		$this->assertTrue($capturedOptions['ssl']['verify_peer'] ?? false);
		$this->assertTrue($capturedOptions['ssl']['verify_peer_name'] ?? false);

		$this->assertTrue($driver->setRaw('g', 'k', '{"v":"pong"}', 60));
		$this->assertSame('{"v":"pong"}', $driver->getRaw('g', 'k'));
		$this->assertTrue($driver->delete('g', 'k'));
		$this->assertSame(['t1' => 3, 't2' => 0], $driver->getTagChecksums(['t1', 't2']));
		$this->assertSame(['t1' => 4], $driver->incrementTags(['t1']));
		$this->assertTrue($driver->acquireLock('lk', 'tok', 15));
		$this->assertTrue($driver->releaseLock('lk', 'tok'));
		$this->assertSame(['g1' => 2], $driver->groupCounts());
		$this->assertSame(1, $driver->flushGroup('g1'));
		$this->assertSame(0, $driver->flushAll());
		$this->assertSame(0, $driver->pruneExpired());

		$metrics = $driver->metrics();
		$this->assertTrue($metrics['healthy']);
		$this->assertSame(42, $metrics['entries']);
		$this->assertArrayNotHasKey('password', $metrics['details']);

		$driver->disconnect();
		fclose($server);
	}

	public function testRedisDriverErrorHandling(): void {
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		$this->assertIsArray($pair);
		[$client, $server] = $pair;

		fwrite($server, "-ERR NOAUTH Authentication required\r\n");

		$driver = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => $client);

		$this->expectException(CacheException::class);
		$this->expectExceptionMessage('NOAUTH');

		try {
			$driver->getRaw('default', 'k');
		} finally {
			fclose($server);
		}
	}
}
