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

namespace Somethingwithproof\Cache\Tests\Integration;

use Somethingwithproof\Cache\Pages;
use Somethingwithproof\Cache\Queue\QueueItem;
use Somethingwithproof\Cache\Schema;
use Somethingwithproof\Cache\Settings;

it('schema hooks cache tags queue and integrations on live maria db', function () {
		$schema = new Schema(false);
		expect($schema->isCurrent())->toBeTrue();
		expect($schema->hooksRegistered())->toBeTrue();

		$realmCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', ['cache']);
		expect($realmCount)->toBe(count(Pages::realms()));

		cache_reset_runtime();
		$cache = cache_service();
		$queue = cache_queue_service();
		expect($cache->driver()->name())->toBe('mariadb');
		expect($cache->driver()->ping())->toBeTrue();

		// Procedural soft-coupling helpers + Drupal cache tags on live MariaDB.
		expect(cacti_cache_set('device:42:summary', ['hostname' => 'edge-01', 'up' => true], 120, 'devices', ['device:42', 'plugin:redfish']))->toBeTrue();
		expect(cacti_cache_get('device:42:summary', 'devices'))->toBe(['hostname' => 'edge-01', 'up' => true]);

		$remembered = cacti_cache_remember('computed:1', 120, static fn (): array => ['v' => 99], 'reports', ['report:1']);
		expect($remembered)->toBe(['v' => 99]);
		expect(cacti_cache_get('computed:1', 'reports'))->toBe(['v' => 99]);

		expect(cacti_cache_invalidate_tags(['device:42']))->toBe(1);
		expect(cacti_cache_get('device:42:summary', 'devices'))->toBeNull();
		expect(cacti_cache_get('computed:1', 'reports'))->toBe(['v' => 99]);
		expect(cacti_cache_delete('computed:1', 'reports'))->toBeTrue();

		// Case-sensitive identity isolation in MariaDB (utf8mb4_bin collations).
		expect(cacti_cache_set('Foo', 'upper-val', 120, 'CaseGroup', ['Tag:Upper']))->toBeTrue();
		expect(cacti_cache_set('foo', 'lower-val', 120, 'CaseGroup', ['tag:upper']))->toBeTrue();
		expect(cacti_cache_get('Foo', 'CaseGroup'))->toBe('upper-val');
		expect(cacti_cache_get('foo', 'CaseGroup'))->toBe('lower-val');
		expect(cacti_cache_invalidate_tags(['Tag:Upper']))->toBe(1);
		expect(cacti_cache_get('Foo', 'CaseGroup'))->toBeNull();
		expect(cacti_cache_get('foo', 'CaseGroup'))->toBe('lower-val');

		// Atomic lock-fenced write and snapshot-checked delete on live MariaDB.
		$lockKey = \Somethingwithproof\Cache\Cache\CacheKeyValidator::entryId('CaseGroup', 'fenced');
		expect($cache->driver()->acquireLock($lockKey, 'tok-live-1', 30))->toBeTrue();
		expect($cache->driver()->setRawIfLockHeld('CaseGroup', 'fenced', '{"v":"stale"}', 60, $lockKey, 'tok-wrong'))->toBeFalse();
		expect($cache->driver()->setRawIfLockHeld('CaseGroup', 'fenced', '{"v":"fresh"}', 60, $lockKey, 'tok-live-1'))->toBeTrue();
		expect($cache->driver()->deleteIfMatches('CaseGroup', 'fenced', '{"v":"other"}'))->toBeFalse();
		expect($cache->driver()->deleteIfMatches('CaseGroup', 'fenced', '{"v":"fresh"}'))->toBeTrue();
		expect($cache->driver()->releaseLock($lockKey, 'tok-live-1'))->toBeTrue();

		// Cross-process installation-wide telemetry counters persisted in plugin_cache_metrics.
		$cache->flushMetrics();
		$separateCache = new \Somethingwithproof\Cache\Cache\CacheService(
			new \Somethingwithproof\Cache\Cache\MariaDbDriver(new \Somethingwithproof\Cache\Db\CactiDbAdapter(false))
		);
		$separateStats = $separateCache->stats();
		expect($separateStats['hits'])->toBeGreaterThanOrEqual(4);
		expect($separateStats['misses'])->toBeGreaterThanOrEqual(2);

		// Resumable batch queue on live MariaDB plugin_cache_queue (including case-sensitive names/idempotency).
		$id1 = $queue->enqueue('ci_fleet', ['batch' => 'nightly'], 'ci-idem-1', 2);
		$id2 = $queue->enqueue('ci_fleet', ['batch' => 'nightly'], 'ci-idem-1', 2);
		expect($id2)->toBe($id1);

		$idCaseUpper = $queue->enqueue('Sync', ['case' => 'upper'], 'Job-A', 2);
		$idCaseLower = $queue->enqueue('Sync', ['case' => 'lower'], 'job-a', 2);
		$idQueueLower = $queue->enqueue('sync', ['case' => 'lower-q'], 'Job-A', 2);
		expect($idCaseLower)->not->toBe($idCaseUpper);
		expect($idQueueLower)->not->toBe($idCaseUpper);
		$claimedLowerQ = $queue->claim('sync', 30);
		expect($claimedLowerQ)->not->toBeNull();
		expect($claimedLowerQ->id)->toBe($idQueueLower);
		expect($queue->complete($claimedLowerQ->id, $claimedLowerQ->leaseToken))->toBeTrue();
		$claimedUpper1 = $queue->claim('Sync', 30);
		$claimedUpper2 = $queue->claim('Sync', 30);
		expect($claimedUpper1)->not->toBeNull();
		expect($claimedUpper2)->not->toBeNull();
		expect($queue->complete($claimedUpper1->id, $claimedUpper1->leaseToken))->toBeTrue();
		expect($queue->complete($claimedUpper2->id, $claimedUpper2->leaseToken))->toBeTrue();

		$item = $queue->claim('ci_fleet', 30);
		expect($item)->toBeInstanceOf(QueueItem::class);
		expect($item->id)->toBe($id1);
		expect($queue->checkpoint($item->id, $item->leaseToken, ['offset' => 5000]))->toBeTrue();

		$resumed = $queue->claim('ci_fleet', 30);
		expect($resumed)->not->toBeNull();
		expect($resumed->cursor)->toBe(['offset' => 5000]);
		expect($queue->complete($resumed->id, $resumed->leaseToken))->toBeTrue();

		// Verify settings persistence and ecosystem hooks.
		$updated = Settings::fromRow(['cache_driver' => 'mariadb', 'cache_default_ttl' => 600, 'cache_xfetch_beta' => 1.5]);
		expect(cache_save_settings($updated))->toBeTrue();
		expect(cache_settings()->defaultTtl)->toBe(600);
		expect(cache_settings()->xfetchBeta)->toBe(1.5);

		$checks = cache_doctor_register_checks(['mode' => 'run', 'plugin' => 'cache']);
		expect($checks)->toHaveCount(3);

		foreach ($checks as $check) {
			expect((string) ($check['id'] ?? ''))->toStartWith('cache.');
			expect($check['plugin'] ?? null)->toBe('cache');
			expect($check['status'] ?? null)->toBe('ok');
		}

		$debug = cache_doctor_register_debug_info(['plugin' => 'cache']);
		expect($debug)->toHaveCount(1);
		expect($debug[0]['id'] ?? null)->toBe('cache.overview');
		expect($debug[0]['plugin'] ?? null)->toBe('cache');

		$resources = cache_api_register_resources([]);
		expect($resources)->toHaveCount(2);
		expect($resources[0]['collection'] ?? null)->toBe('cacheGroups');
		expect($resources[1]['collection'] ?? null)->toBe('cacheQueues');
		expect($resources[0]['realm_read'] ?? null)->toBe('cache_view.php');
		expect($resources[0]['handlers'] ?? null)->toBeArray();

		// Clean up CI test rows.
		$cache->flushAll();
		$queue->purgeCompleted(0);
	});
