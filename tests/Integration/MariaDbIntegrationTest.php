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

use PHPUnit\Framework\TestCase;
use Somethingwithproof\Cache\Pages;
use Somethingwithproof\Cache\Queue\QueueItem;
use Somethingwithproof\Cache\Schema;
use Somethingwithproof\Cache\Settings;

final class MariaDbIntegrationTest extends TestCase {
	public function testSchemaHooksCacheTagsQueueAndIntegrationsOnLiveMariaDb(): void {
		$schema = new Schema(false);
		$this->assertTrue($schema->isCurrent());
		$this->assertTrue($schema->hooksRegistered());

		$realmCount = (int) db_fetch_cell_prepared('SELECT COUNT(*) FROM plugin_realms WHERE plugin = ?', ['cache']);
		$this->assertSame(count(Pages::realms()), $realmCount);

		cache_reset_runtime();
		$cache = cache_service();
		$queue = cache_queue_service();
		$this->assertSame('mariadb', $cache->driver()->name());
		$this->assertTrue($cache->driver()->ping());

		// Procedural soft-coupling helpers + Drupal cache tags on live MariaDB.
		$this->assertTrue(cacti_cache_set('device:42:summary', ['hostname' => 'edge-01', 'up' => true], 120, 'devices', ['device:42', 'plugin:redfish']));
		$this->assertSame(['hostname' => 'edge-01', 'up' => true], cacti_cache_get('device:42:summary', 'devices'));

		$remembered = cacti_cache_remember('computed:1', 120, static fn (): array => ['v' => 99], 'reports', ['report:1']);
		$this->assertSame(['v' => 99], $remembered);
		$this->assertSame(['v' => 99], cacti_cache_get('computed:1', 'reports'));

		$this->assertSame(1, cacti_cache_invalidate_tags(['device:42']));
		$this->assertNull(cacti_cache_get('device:42:summary', 'devices'));
		$this->assertSame(['v' => 99], cacti_cache_get('computed:1', 'reports'));
		$this->assertTrue(cacti_cache_delete('computed:1', 'reports'));

		// Case-sensitive identity isolation in MariaDB (utf8mb4_bin collations).
		$this->assertTrue(cacti_cache_set('Foo', 'upper-val', 120, 'CaseGroup', ['Tag:Upper']));
		$this->assertTrue(cacti_cache_set('foo', 'lower-val', 120, 'CaseGroup', ['tag:upper']));
		$this->assertSame('upper-val', cacti_cache_get('Foo', 'CaseGroup'));
		$this->assertSame('lower-val', cacti_cache_get('foo', 'CaseGroup'));
		$this->assertSame(1, cacti_cache_invalidate_tags(['Tag:Upper']));
		$this->assertNull(cacti_cache_get('Foo', 'CaseGroup'));
		$this->assertSame('lower-val', cacti_cache_get('foo', 'CaseGroup'));

		// Atomic lock-fenced write and snapshot-checked delete on live MariaDB.
		$lockKey = \Somethingwithproof\Cache\Cache\CacheKeyValidator::entryId('CaseGroup', 'fenced');
		$this->assertTrue($cache->driver()->acquireLock($lockKey, 'tok-live-1', 30));
		$this->assertFalse($cache->driver()->setRawIfLockHeld('CaseGroup', 'fenced', '{"v":"stale"}', 60, $lockKey, 'tok-wrong'));
		$this->assertTrue($cache->driver()->setRawIfLockHeld('CaseGroup', 'fenced', '{"v":"fresh"}', 60, $lockKey, 'tok-live-1'));
		$this->assertFalse($cache->driver()->deleteIfMatches('CaseGroup', 'fenced', '{"v":"other"}'));
		$this->assertTrue($cache->driver()->deleteIfMatches('CaseGroup', 'fenced', '{"v":"fresh"}'));
		$this->assertTrue($cache->driver()->releaseLock($lockKey, 'tok-live-1'));

		// Cross-process installation-wide telemetry counters persisted in plugin_cache_metrics.
		$cache->flushMetrics();
		$separateCache = new \Somethingwithproof\Cache\Cache\CacheService(
			new \Somethingwithproof\Cache\Cache\MariaDbDriver(new \Somethingwithproof\Cache\Db\CactiDbAdapter(false))
		);
		$separateStats = $separateCache->stats();
		$this->assertGreaterThanOrEqual(4, $separateStats['hits']);
		$this->assertGreaterThanOrEqual(2, $separateStats['misses']);

		// Resumable batch queue on live MariaDB plugin_cache_queue (including case-sensitive names/idempotency).
		$id1 = $queue->enqueue('ci_fleet', ['batch' => 'nightly'], 'ci-idem-1', 2);
		$id2 = $queue->enqueue('ci_fleet', ['batch' => 'nightly'], 'ci-idem-1', 2);
		$this->assertSame($id1, $id2);

		$idCaseUpper = $queue->enqueue('Sync', ['case' => 'upper'], 'Job-A', 2);
		$idCaseLower = $queue->enqueue('Sync', ['case' => 'lower'], 'job-a', 2);
		$idQueueLower = $queue->enqueue('sync', ['case' => 'lower-q'], 'Job-A', 2);
		$this->assertNotSame($idCaseUpper, $idCaseLower);
		$this->assertNotSame($idCaseUpper, $idQueueLower);
		$claimedLowerQ = $queue->claim('sync', 30);
		$this->assertNotNull($claimedLowerQ);
		$this->assertSame($idQueueLower, $claimedLowerQ->id);
		$this->assertTrue($queue->complete($claimedLowerQ->id, $claimedLowerQ->leaseToken));
		$claimedUpper1 = $queue->claim('Sync', 30);
		$claimedUpper2 = $queue->claim('Sync', 30);
		$this->assertNotNull($claimedUpper1);
		$this->assertNotNull($claimedUpper2);
		$this->assertTrue($queue->complete($claimedUpper1->id, $claimedUpper1->leaseToken));
		$this->assertTrue($queue->complete($claimedUpper2->id, $claimedUpper2->leaseToken));

		$item = $queue->claim('ci_fleet', 30);
		$this->assertInstanceOf(QueueItem::class, $item);
		$this->assertSame($id1, $item->id);
		$this->assertTrue($queue->checkpoint($item->id, $item->leaseToken, ['offset' => 5000]));

		$resumed = $queue->claim('ci_fleet', 30);
		$this->assertNotNull($resumed);
		$this->assertSame(['offset' => 5000], $resumed->cursor);
		$this->assertTrue($queue->complete($resumed->id, $resumed->leaseToken));

		// Verify settings persistence and ecosystem hooks.
		$updated = Settings::fromRow(['cache_driver' => 'mariadb', 'cache_default_ttl' => 600, 'cache_xfetch_beta' => 1.5]);
		$this->assertTrue(cache_save_settings($updated));
		$this->assertSame(600, cache_settings()->defaultTtl);
		$this->assertSame(1.5, cache_settings()->xfetchBeta);

		$checks = cache_doctor_register_checks(['mode' => 'run', 'plugin' => 'cache']);
		$this->assertCount(3, $checks);

		foreach ($checks as $check) {
			$this->assertStringStartsWith('cache.', (string) ($check['id'] ?? ''));
			$this->assertSame('cache', $check['plugin'] ?? null);
			$this->assertSame('ok', $check['status'] ?? null);
		}

		$debug = cache_doctor_register_debug_info(['plugin' => 'cache']);
		$this->assertCount(1, $debug);
		$this->assertSame('cache.overview', $debug[0]['id'] ?? null);
		$this->assertSame('cache', $debug[0]['plugin'] ?? null);

		$resources = cache_api_register_resources([]);
		$this->assertCount(2, $resources);
		$this->assertSame('cacheGroups', $resources[0]['collection'] ?? null);
		$this->assertSame('cacheQueues', $resources[1]['collection'] ?? null);
		$this->assertSame('cache_view.php', $resources[0]['realm_read'] ?? null);
		$this->assertIsArray($resources[0]['handlers'] ?? null);

		// Clean up CI test rows.
		$cache->flushAll();
		$queue->purgeCompleted(0);
	}
}
