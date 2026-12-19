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
use Somethingwithproof\Cache\Cache\CacheService;
use Somethingwithproof\Cache\Cache\MemoryDriver;
use Somethingwithproof\Cache\Cache\RedisDriver;
use Somethingwithproof\Cache\Metrics\CacheMetricsCollector;
use Somethingwithproof\Cache\Queue\MemoryQueueStorage;
use Somethingwithproof\Cache\Queue\QueueItem;
use Somethingwithproof\Cache\Queue\QueueService;

/**
 * Unit tests for CacheMetricsCollector, script-server entry point, buffered
 * RESP2 parsing, and indexed MemoryQueueStorage ordering invariants.
 */

it('cache metrics collector formats all fields and handles unhealthy backend', function () {
		$now     = 1700000000.0;
		$randVal = 0.01;
		$driver  = new MemoryDriver(10, static function () use (&$now): int {
			return (int) floor($now);
		});
		$cache = new CacheService(
			$driver,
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
		$queue = new QueueService(new MemoryQueueStorage(), 30, 1, 65536, 10, static function () use (&$now): int {
			return (int) floor($now);
		});

		// Trigger hits, misses, S3-FIFO evictions, and an XFetch refresh.
		$cache->get('missing');
		$cache->remember('xf', 100, static function () use (&$now): string {
			$now += 3.0;

			return 'v1';
		});
		$now += 99.0;
		$cache->remember('xf', 100, static function () use (&$now): string {
			$now += 1.0;

			return 'v2';
		});

		for ($i = 0; $i < 15; $i++) {
			$cache->set('k_' . $i, ['idx' => $i], 300);
		}

		$cache->get('k_14');

		// Populate pending, leased, and dead-letter queue states.
		$queue->enqueue('q1', ['a' => 1]);
		$queue->enqueue('q1', ['a' => 2]);
		$leased = $queue->claim('q1', 60);
		expect($leased)->not->toBeNull();

		$queue->enqueue('q2', ['b' => 1], null, 1);
		$toDead = $queue->claim('q2', 60);
		expect($toDead)->not->toBeNull();
		$queue->fail($toDead->id, $toDead->leaseToken, 'fatal');

		$collector = new CacheMetricsCollector($cache, $queue);
		$metrics   = $collector->collect();

		expect($metrics['healthy'])->toBeTrue();
		expect($metrics['hits'])->toBeGreaterThanOrEqual(1);
		expect($metrics['misses'])->toBeGreaterThanOrEqual(2);
		expect($metrics['hit_ratio_pct'])->toBeGreaterThan(0.0);
		expect($metrics['evictions'])->toBeGreaterThan(0);
		expect($metrics['xfetch_refreshes'])->toBe(1);
		expect($metrics['entries_count'])->toBeGreaterThan(0);
		expect($metrics['queue_pending'])->toBe(1);
		expect($metrics['queue_leased'])->toBe(1);
		expect($metrics['queue_dead_letter'])->toBe(1);
		expect($metrics['memory_bytes'])->toBeGreaterThan(0);

		$line = $collector->render();
		expect($line)->toContain('hits:' . $metrics['hits']);
		expect($line)->toContain('misses:' . $metrics['misses']);
		expect($line)->toContain('hit_ratio_pct:' . sprintf('%.2f', $metrics['hit_ratio_pct']));
		expect($line)->toContain('evictions:' . $metrics['evictions']);
		expect($line)->toContain('xfetch_refreshes:1');
		expect($line)->toContain('entries_count:' . $metrics['entries_count']);
		expect($line)->toContain('queue_pending:1');
		expect($line)->toContain('queue_leased:1');
		expect($line)->toContain('queue_dead_letter:1');
		expect($line)->toContain('memory_bytes:' . $metrics['memory_bytes']);

		// Single metric selection and unknown field fallback.
		expect($collector->render('queue_dead_letter'))->toBe('1');
		expect($collector->render('not_a_real_metric'))->toBe('U');

		// Unhealthy backend must emit RRDtool unknown ('U') values rather than false zeros.
		$disabledStore          = new InMemoryApcuStore();
		$disabledStore->enabled = false;
		$unhealthyCache         = new CacheService(new ApcuDriver('test:', $disabledStore));
		$unhealthyCollector     = new CacheMetricsCollector($unhealthyCache, $queue);

		expect($unhealthyCollector->render())->toBe('hits:U misses:U hit_ratio_pct:U evictions:U xfetch_refreshes:U entries_count:U queue_pending:U queue_leased:U queue_dead_letter:U memory_bytes:U');
		expect($unhealthyCollector->render('hits'))->toBe('U');
	});

it('script server entry point function and no secrets', function () {
		$beforeErrorReporting    = error_reporting();
		$called_by_script_server = true;
		require_once dirname(__DIR__, 2) . '/scripts/ss_cache_stats.php';
		expect(error_reporting())->toBe($beforeErrorReporting);
		expect(function_exists('ss_cache_stats'))->toBeTrue();

		$cache = new CacheService(new MemoryDriver(50));
		$queue = new QueueService(new MemoryQueueStorage());
		cache_reset_runtime($cache, $queue);

		try {
			$cache->set('sample', ['ok' => true], 60);
			$cache->get('sample');
			$output = ss_cache_stats();

			expect($output)->toContain('hits:1');
			expect($output)->toContain('entries_count:1');
			expect($output)->toContain('queue_dead_letter:0');
			expect(strtolower($output))->not->toContain('password');
			expect(strtolower($output))->not->toContain('secret');
			expect(ss_cache_stats('hits'))->toBe('1');
		} finally {
			cache_reset_runtime(null, null);
		}
	});

it('memory queue heap ordering and idempotency purge', function () {
		$now   = 1700000000;
		$queue = new QueueService(new MemoryQueueStorage(), 30, 3, 65536, 10, static function () use (&$now): int {
			return $now;
		});

		$idDelayed = $queue->enqueue('q', ['order' => 3], 'k-delayed', 3, 20);
		$idFirst   = $queue->enqueue('q', ['order' => 1], 'k-first', 3, 0);
		$idSecond  = $queue->enqueue('q', ['order' => 2], 'k-second', 3, 0);

		$c1 = $queue->claim('q');
		expect($c1)->toBeInstanceOf(QueueItem::class);
		expect($c1->id)->toBe($idFirst);
		$queue->complete($c1->id, $c1->leaseToken);

		$c2 = $queue->claim('q');
		expect($c2)->toBeInstanceOf(QueueItem::class);
		expect($c2->id)->toBe($idSecond);
		$queue->complete($c2->id, $c2->leaseToken);

		// Delayed item is not claimable until $now advances.
		expect($queue->claim('q'))->toBeNull();
		$now += 25;
		$c3   = $queue->claim('q');
		expect($c3)->toBeInstanceOf(QueueItem::class);
		expect($c3->id)->toBe($idDelayed);
		$queue->complete($c3->id, $c3->leaseToken);

		// Purging completed items clears idempotency index so key can be re-enqueued cleanly.
		expect($queue->purgeCompleted(0))->toBe(3);
		$reId = $queue->enqueue('q', ['order' => 4], 'k-first', 3, 0);
		expect($reId)->toBeGreaterThan($idSecond);
	});

it('redis driver buffered multi bulk and compaction', function () {
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair)->toBeArray();
		[$client, $server] = $pair;
		stream_set_blocking($server, false);

		$driver = new RedisDriver('127.0.0.1', 6379, false, 0, 2.0, null, 'cacti:', static fn () => $client);

		// Send 200 bulk strings (~12 KiB) exceeding the 8 KiB compaction threshold.
		$tags = [];
		$resp = "*64\r\n";

		for ($i = 0; $i < 64; $i++) {
			$tags[] = 'dev:' . $i;
			$val    = (string) ($i + 1);
			$resp  .= '$' . strlen($val) . "\r\n" . $val . "\r\n";
		}

		for ($round = 0; $round < 3; $round++) {
			fwrite($server, $resp);
			$checksums = $driver->getTagChecksums($tags);
			expect($checksums)->toHaveCount(64);
			expect($checksums['dev:63'])->toBe(64);

			while (($drained = fread($server, 65536)) !== '' && $drained !== false) {
			}
		}

		$driver->disconnect();
		fclose($server);
	});
