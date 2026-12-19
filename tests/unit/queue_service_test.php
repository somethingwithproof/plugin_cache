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

use Somethingwithproof\Cache\Queue\MariaDbQueueStorage;
use Somethingwithproof\Cache\Queue\MemoryQueueStorage;
use Somethingwithproof\Cache\Queue\QueueItem;
use Somethingwithproof\Cache\Queue\QueueService;
use Somethingwithproof\Cache\Queue\QueueStorage;

function wm_test_queue_service_test_exerciseQueueLifecycle(QueueStorage $storage) {
		$now   = 1700000000;
		$queue = new QueueService($storage, 30, 3, 65536, 10, static function () use (&$now): int {
			return $now;
		});

		// Idempotent enqueue deduplicates on (queue_name, idempotency_key).
		$id1 = $queue->enqueue('fleet_sync', ['totalTargets' => 100000], 'fleet-2026-11-27');
		$id2 = $queue->enqueue('fleet_sync', ['totalTargets' => 100000], 'fleet-2026-11-27');
		expect($id2)->toBe($id1);

		// Claim and verify fenced lease token + heartbeat + resumable checkpoint.
		$claimed = $queue->claim('fleet_sync', 30);
		expect($claimed)->toBeInstanceOf(QueueItem::class);
		expect($claimed->id)->toBe($id1);
		expect($claimed->attempts)->toBe(1);
		expect($claimed->status)->toBe(QueueItem::STATUS_LEASED);
		expect($claimed->toArray(true)['id'])->toBe($id1);

		// Wrong token is rejected by fencing check.
		expect($queue->heartbeat($claimed->id, 'wrong-token', 60))->toBeFalse();
		expect($queue->heartbeat($claimed->id, $claimed->leaseToken, 60, ['offset' => 25000]))->toBeTrue();
		expect($queue->heartbeat($claimed->id, $claimed->leaseToken, 60))->toBeTrue();

		// Resumable batch runner processes remaining chunks via cursor checkpointing.
		expect($queue->checkpoint($claimed->id, $claimed->leaseToken, ['offset' => 50000]))->toBeTrue();

		$summary = $queue->runBatch('fleet_sync', static function (QueueItem $item): array {
			$offset = is_int($item->cursor['offset'] ?? null) ? $item->cursor['offset'] : 0;
			$next   = $offset + 25000;

			if ($next < 100000) {
				return ['status' => 'continue', 'cursor' => ['offset' => $next]];
			}

			return ['status' => 'completed'];
		}, 10, 10);

		expect($summary['claimed'])->toBe(2);
		expect($summary['checkpointed'])->toBe(1);
		expect($summary['completed'])->toBe(1);
		expect($summary['deadLettered'])->toBe(0);

		$finished = $queue->find($id1);
		expect($finished)->not->toBeNull();
		expect($finished->status)->toBe(QueueItem::STATUS_COMPLETED);

		// Exponential backoff retries and dead-letter transition.
		$failId = $queue->enqueue('redfish_poll', ['host' => 'bmc-01'], null, 2);

		$attempt1 = $queue->claim('redfish_poll', 20);
		expect($attempt1)->not->toBeNull();
		expect($queue->fail($attempt1->id, $attempt1->leaseToken, "timeout\nline2"))->toBe(QueueItem::STATUS_PENDING);
		expect($queue->claim('redfish_poll', 20))->toBeNull(); // Respects 10s backoff.

		$now += 11;
		$attempt2 = $queue->claim('redfish_poll', 20);
		expect($attempt2)->not->toBeNull();
		expect($queue->fail($attempt2->id, $attempt2->leaseToken, 'permanent error'))->toBe(QueueItem::STATUS_DEAD);

		$dead = $queue->deadLetters('redfish_poll');
		expect($dead)->toHaveCount(1);
		expect($dead[0]->id)->toBe($failId);
		expect($queue->deadLetters())->toHaveCount(1);

		// Retry dead-letter item, let its lease expire, and reclaim it.
		expect($queue->retryDeadLetter($failId))->toBeTrue();
		expect($queue->retryDeadLetter(0))->toBeFalse();
		expect($queue->retryDeadLetter($failId))->toBeFalse(); // Already pending.

		$leased = $queue->claim('redfish_poll', 10);
		expect($leased)->not->toBeNull();
		$now += 15;

		$statusBeforeReclaim = $queue->status('redfish_poll');
		expect($statusBeforeReclaim['redfish_poll']['expiredLeases'])->toBe(1);
		expect($queue->reclaimExpiredLeases('redfish_poll'))->toBe(1);

		// Exhaust remaining attempts via lease expiration reclaim -> moves to dead.
		$leased2 = $queue->claim('redfish_poll', 10);
		expect($leased2)->not->toBeNull();
		$now += 15;
		expect($queue->reclaimExpiredLeases())->toBe(1);
		expect($queue->status()['redfish_poll']['dead'])->toBe(1);

		// RunBatch exception handling path.
		$queue->enqueue('boom_q', ['x' => 1], null, 1);
		$boomSummary = $queue->runBatch('boom_q', static function (QueueItem $item): array {
			throw new \RuntimeException('simulated worker crash');
		}, 5, 10);
		expect($boomSummary['deadLettered'])->toBe(1);

		// Once a handler overruns its lease, only the next owner may change the item.
		foreach (['completed', 'continue', 'exception'] as $outcome) {
			$name = 'expired_' . $outcome;
			$id   = $queue->enqueue($name, ['batch' => 1]);
			$run  = $queue->runBatch($name, static function () use (&$now, $outcome): array {
				$now += 5;

				if ($outcome === 'exception') {
					throw new \RuntimeException('worker exceeded lease');
				}

				return ['status' => $outcome, 'cursor' => ['offset' => 10]];
			}, 1, 10, 5);

			expect($run['claimed'])->toBe(1);
			foreach (['completed', 'checkpointed', 'retried', 'deadLettered'] as $count) {
				expect($run[$count])->toBe(0);
			}
			expect($queue->reclaimExpiredLeases($name))->toBe(1);
			$nextOwner = $queue->claim($name);
			expect($nextOwner)->not->toBeNull();
			expect($nextOwner->id)->toBe($id);
			expect($nextOwner->cursor)->toBeNull();
		}

		// Purge dead letters and completed items.
		expect($queue->purgeDeadLetters('boom_q'))->toBe(1);
		expect($queue->purgeDeadLetters())->toBe(1);
		$now += 100;
		expect($queue->purgeCompleted(50))->toBe(1);
	}

it('memory queue full lifecycle resumable batch and dead letter', function () {
		wm_test_queue_service_test_exerciseQueueLifecycle(new MemoryQueueStorage());
	});

it('maria db queue storage full lifecycle against sqlite', function () {
		wm_test_queue_service_test_exerciseQueueLifecycle(new MariaDbQueueStorage(new SqliteMariaDbCompatAdapter()));
	});
