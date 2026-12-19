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
use Somethingwithproof\Cache\Config\ConfigSchema;
use Somethingwithproof\Cache\Db\DbAdapter;
use Somethingwithproof\Cache\Integration\CascProvider;
use Somethingwithproof\Cache\Integration\DoctorChecks;
use Somethingwithproof\Cache\Queue\MemoryQueueStorage;
use Somethingwithproof\Cache\Queue\QueueService;
use Somethingwithproof\Cache\Settings;
use Somethingwithproof\Cache\Ui\PagesRenderer;

afterEach(function () {
		cache_reset_runtime();
		$GLOBALS['__cache_options']        = [];
		$GLOBALS['__cache_allowed_realms'] = [];
		$GLOBALS['__cache_enabled']        = true;
		$GLOBALS['__cache_current_page']   = 'index.php';
	});

it('doctor checks warning and critical branches', function () {
		$unhealthyDriver = new class () implements CacheDriver {
			public function name(): string {
				return 'redis';
			}

			public function getRaw(string $group, string $key): ?string {
				return null;
			}

			public function setRaw(string $group, string $key, string $payload, int $ttlSeconds, array $tags = []): bool {
				return false;
			}

			public function setRawIfLockHeld(
				string $group,
				string $key,
				string $payload,
				int $ttlSeconds,
				string $lockKey,
				string $token,
				array $tags = [],
			): bool {
				return false;
			}

			public function delete(string $group, string $key): bool {
				return false;
			}

			public function deleteIfMatches(string $group, string $key, string $expectedPayload): bool {
				return false;
			}

			public function flushGroup(string $group): int {
				return 0;
			}

			public function flushAll(): int {
				return 0;
			}

			public function pruneExpired(?int $now = null): int {
				return 0;
			}

			public function getTagChecksums(array $tags): array {
				return [];
			}

			public function incrementTags(array $tags): array {
				return [];
			}

			public function acquireLock(string $lockKey, string $token, int $ttlSeconds): bool {
				return false;
			}

			public function releaseLock(string $lockKey, string $token): bool {
				return false;
			}

			public function groupCounts(): array {
				return [];
			}

			public function metrics(): array {
				return [
					'driver'  => 'redis',
					'healthy' => false,
					'entries' => 100,
					'expired' => 1500,
					'bytes'   => 1024,
					'details' => [],
				];
			}

			public function ping(): bool {
				return false;
			}
		};

		$cache = new CacheService($unhealthyDriver);
		$queue = new QueueService(new MemoryQueueStorage());

		// One dead-letter item triggers warning.
		$queue->enqueue('q1', ['a' => 1], null, 1);
		$item = $queue->claim('q1', 10);
		expect($item)->not->toBeNull();
		$queue->fail($item->id, $item->leaseToken, 'boom');

		$checks = DoctorChecks::buildChecks(static fn (): CacheService => $cache, static fn (): QueueService => $queue);
		expect($checks[0]['status'])->toBe('fail');
		expect($checks[1]['status'])->toBe('warn');
		expect($checks[2]['status'])->toBe('warn');

		// 50+ dead-letter items escalate queue health to fail.
		for ($i = 0; $i < 50; $i++) {
			$queue->enqueue('q1', ['i' => $i], null, 1);
			$next = $queue->claim('q1', 10);
			expect($next)->not->toBeNull();
			$queue->fail($next->id, $next->leaseToken, 'fail');
		}

		$escalatedChecks = DoctorChecks::buildChecks(static fn (): CacheService => $cache, static fn (): QueueService => $queue);
		expect($escalatedChecks[2]['status'])->toBe('fail');

		// Exception during driver ping or queue status is caught and reported as fail.
		$throwingChecks = DoctorChecks::buildChecks(
			static function (): CacheService {
				throw new \RuntimeException('connection refused');
			},
			static function (): QueueService {
				throw new \RuntimeException('queue table unavailable');
			}
		);
		expect($throwingChecks[0]['status'])->toBe('fail');
		expect($throwingChecks[1]['status'])->toBe('fail');
		expect($throwingChecks[2]['status'])->toBe('fail');
	});

it('casc provider error paths and setup driver factories', function () {
		$settings = Settings::fromRow([]);
		expect(CascProvider::register(new \stdClass(), static fn (): Settings => $settings, static fn (): bool => true))->toBeFalse();

		$desc     = CascProvider::descriptor(static fn (): Settings => $settings, static fn (): bool => true);
		$badPlan  = ($desc['plan'])(['cache_driver' => 'bogus'], []);
		expect($badPlan[0]['operation'])->toBe('error');
		$badApply = ($desc['apply'])(['cache_driver' => 'bogus'], 'h', []);
		expect($badApply['ok'])->toBeFalse();

		// Test setup.php driver factory for all 4 driver types + default singleton wiring.
		expect(cache_driver(Settings::fromRow(['cache_driver' => 'memory'])))->toBeInstanceOf(MemoryDriver::class);
		expect(cache_driver(Settings::fromRow(['cache_driver' => 'apcu'])))->toBeInstanceOf(ApcuDriver::class);
		expect(cache_driver(Settings::fromRow(['cache_driver' => 'redis'])))->toBeInstanceOf(RedisDriver::class);
		expect(cache_driver(Settings::fromRow(['cache_driver' => 'mariadb'])))->toBeInstanceOf(MemoryDriver::class);

		cache_reset_runtime();
		expect(cache_service())->toBeInstanceOf(CacheService::class);
		expect(cache_queue_service())->toBeInstanceOf(QueueService::class);

		// Exercise setup.php ecosystem hooks with mock registrars and non-objects.
		cache_casc_register_providers('not-an-object');
		cache_abilities_register('not-an-object');

		$cascCaptured = null;
		$cascReg      = new class ($cascCaptured) {
			/** @var mixed */
			public mixed $d;

			/** @param mixed $ref */
			public function __construct(mixed &$ref) {
				$this->d = &$ref;
			}

			/** @param mixed $desc */
			public function register(mixed $desc): void {
				$this->d = $desc;
			}
		};
		cache_casc_register_providers($cascReg);
		expect($cascCaptured)->toBeArray();

		$mcpCount = 0;
		$mcpReg   = new class ($mcpCount) {
			/** @var int */
			public int $c;

			/** @param int $ref */
			public function __construct(int &$ref) {
				$this->c = &$ref;
			}

			/** @param string $name @param array<string, mixed> $def */
			public function register(string $name, array $def): void {
				$this->c++;
			}
		};
		cache_abilities_register($mcpReg);
		expect($mcpCount)->toBe(3);

		// Exercise Operator realm inheritance and cache_page_start().
		$GLOBALS['user_auth_realm_filenames'] = [
			'cache_view.php'     => 201,
			'cache_operator.php' => 202,
			'cache_admin.php'    => 203,
		];
		$_SESSION                          = ['sess_user_id' => 9];
		$GLOBALS['__cache_allowed_realms'] = [202];
		$GLOBALS['__cache_current_page']   = 'cache_view.php';
		expect(cache_page_start())->toBeTrue();

		$GLOBALS['__cache_current_page'] = 'cache_admin.php';
		expect(cache_page_start())->toBeFalse();
		$_SESSION = [];
	});

it('redis driver error modes and unhealthy maria db driver', function () {
		// Stream factory failure.
		$failConn = new RedisDriver('::1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => false);
		expect($failConn->ping())->toBeFalse();
		expect($failConn->metrics()['healthy'])->toBeFalse();
		expect($failConn->getTagChecksums([]))->toBe([]);

		// AUTH non-OK failure.
		$pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair)->toBeArray();
		fwrite($pair[1], "+NOPE\r\n");
		$badAuth = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, 'pw', 'cacti:', static fn () => $pair[0]);
		expect($badAuth->ping())->toBeFalse();
		fclose($pair[1]);

		// SELECT non-OK failure.
		$pair2 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair2)->toBeArray();
		fwrite($pair2[1], "+NOPE\r\n");
		$badSel = new RedisDriver('127.0.0.1', 6379, false, 3, 1.0, null, 'cacti:', static fn () => $pair2[0]);
		expect($badSel->ping())->toBeFalse();
		fclose($pair2[1]);

		// Unexpected RESP2 prefix byte and wrong-token atomic releaseLock (EVAL returns :0).
		$pair3 = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
		expect($pair3)->toBeArray();
		fwrite($pair3[1], ":0\r\n!bad\r\n");
		$proto = new RedisDriver('127.0.0.1', 6379, false, 0, 1.0, null, 'cacti:', static fn () => $pair3[0]);
		expect($proto->releaseLock('lk', 'mine'))->toBeFalse();

		try {
			$proto->getRaw('default', 'k');
			$this->fail('Expected CacheException for invalid RESP2 prefix.');
		} catch (CacheException $error) {
			expect($error->getMessage())->toContain('Unexpected RESP2 prefix');
		} finally {
			fclose($pair3[1]);
		}

		// MariaDbDriver unhealthy branch when DB returns false/null.
		$deadDb = new class () implements DbAdapter {
			public function execute(string $sql, array $params = []): bool {
				return false;
			}

			public function fetchCell(string $sql, array $params = []): mixed {
				return false;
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
		$mdb = new MariaDbDriver($deadDb);
		expect($mdb->ping())->toBeFalse();
		expect($mdb->metrics()['healthy'])->toBeFalse();
		expect($mdb->delete('g', 'k'))->toBeFalse();
		expect($mdb->releaseLock('lk', 'tok'))->toBeFalse();
	});

it('json codec validators queue errors and dashboard tables', function () {
		try {
			JsonCodec::decodeArray('{invalid');
			$this->fail('Expected CacheException for malformed JSON.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}

		try {
			JsonCodec::decodeArray('"just-a-string"');
			$this->fail('Expected CacheException for non-array JSON.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}

		try {
			CacheKeyValidator::validateQueueName('bad queue!');
			$this->fail('Expected CacheException for invalid queue name.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}

		try {
			CacheKeyValidator::validateIdempotencyKey("bad\nkey");
			$this->fail('Expected CacheException for invalid idempotency key.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}

		$queue = new QueueService(new MemoryQueueStorage());

		try {
			$queue->enqueue('q', ['a' => 1], null, null, -5);
			$this->fail('Expected CacheException for negative delay.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}

		try {
			$queue->checkpoint(1, 'tok', ['a' => 1], -1);
			$this->fail('Expected CacheException for negative checkpoint delay.');
		} catch (CacheException) {
			$this->addToAssertionCount(1);
		}

		// Render View dashboard with non-empty groups and queues.
		$cache = new CacheService(new MemoryDriver(50));
		$cache->set('k', 'v', 60, 'devices');
		$queue->enqueue('sync', ['a' => 1]);
		$html = PagesRenderer::renderViewDashboard($cache->stats(), $queue->status());
		expect($html)->toContain('devices');
		expect($html)->toContain('sync');

		// ConfigSchema non-string and non-int type errors.
		$errs = ConfigSchema::validate([
			'cache_default_ttl' => 'not-int',
			'cache_xfetch_beta' => 'not-number',
			'cache_key_prefix'  => 123,
		]);
		expect($errs)->toHaveCount(3);
	});
