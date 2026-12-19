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

use Somethingwithproof\Cache\Cache\CacheService;
use Somethingwithproof\Cache\Cache\MemoryDriver;
use Somethingwithproof\Cache\Cli\CliRunner;
use Somethingwithproof\Cache\Config\ConfigSchema;
use Somethingwithproof\Cache\Integration\ApiResources;
use Somethingwithproof\Cache\Integration\CascProvider;
use Somethingwithproof\Cache\Integration\DoctorChecks;
use Somethingwithproof\Cache\Integration\McpAbilities;
use Somethingwithproof\Cache\Log;
use Somethingwithproof\Cache\Pages;
use Somethingwithproof\Cache\Queue\MemoryQueueStorage;
use Somethingwithproof\Cache\Queue\QueueService;
use Somethingwithproof\Cache\Schema;
use Somethingwithproof\Cache\Settings;
use Somethingwithproof\Cache\Ui\CsrfGuard;
use Somethingwithproof\Cache\Ui\PagesRenderer;

afterEach(function () {
		cache_reset_runtime();
		$GLOBALS['__cache_options']        = [];
		$GLOBALS['__cache_allowed_realms'] = [];
		$GLOBALS['__cache_enabled']        = true;
		$GLOBALS['__cache_current_page']   = 'index.php';
	});

it('config schema settings pages and log', function () {
		$defaults = Settings::fromRow([]);
		expect($defaults->driver)->toBe('mariadb');
		expect($defaults->defaultTtl)->toBe(300);
		expect($defaults->xfetchBeta)->toBe(1.0);
		expect($defaults->memoryCapacity)->toBe(1000);
		expect(ConfigSchema::validate($defaults->toConfigArray()))->toBe([]);
		expect(ConfigSchema::stateTables())->toHaveCount(4);
		expect($defaults->toCactiSettingsMap())->toHaveKey('cache_driver');
		expect(Settings::form())->toHaveKey('cache_xfetch_beta');

		// Secret resolution supports env:VAR and ignores unconfigured refs.
		$withRef = Settings::fromRow(['cache_redis_secret_ref' => 'env:MY_REDIS_PASS', 'cache_redis_tls' => 'on']);
		expect($withRef->redisTls)->toBeTrue();
		expect($withRef->resolveRedisPassword(static fn (string $k): ?string => $k === 'MY_REDIS_PASS' ? 'top-secret' : null))->toBe('top-secret');
		expect($defaults->resolveRedisPassword())->toBeNull();

		// Validation rejects invalid types, ranges, enums, patterns, and unknown keys.
		$errors = ConfigSchema::validate([
			'cache_driver'           => 'invalid_driver',
			'cache_default_ttl'      => 0,
			'cache_xfetch_beta'      => 99.5,
			'cache_redis_tls'        => 'not-bool',
			'cache_redis_secret_ref' => 'raw-plaintext-password',
			'plugin_cache_entries'   => [],
		]);
		expect($errors)->toHaveCount(6);

		expect(Pages::realms())->toHaveCount(3);
		expect(Pages::files())->toHaveCount(3);
		expect(Pages::menu())->toHaveCount(3);
		expect(Pages::upgradeTriggers())->toHaveCount(4);
		expect(Pages::navigation())->toHaveCount(3);
		expect(Schema::tables())->toHaveCount(4);

		$beforeLogs = count($GLOBALS['__cache_log']);
		Log::info('i');
		Log::warning('w');
		Log::error('e');
		expect(count($GLOBALS['__cache_log']))->toBe($beforeLogs + 3);
	});

it('cli runner all commands and maintenance worker', function () {
		$cache  = new CacheService(new MemoryDriver(50), 300, 65536, 15, 1.0, 0, 1);
		$queue  = new QueueService(new MemoryQueueStorage());
		$runner = new CliRunner($cache, $queue);

		$help = $runner->run(['--help']);
		expect($help['exitCode'])->toBe(0);
		expect($help['stdout'])->toContain('queue-run');

		$cache->set('k1', ['a' => 1], 300, 'devices', ['device:10']);
		$statsText = $runner->run(['stats']);
		expect($statsText['exitCode'])->toBe(0);
		expect($statsText['stdout'])->toContain('Driver: memory');

		$statsJson = $runner->run(['stats', '--format=json']);
		expect($statsJson['exitCode'])->toBe(0);
		$decodedStats = json_decode($statsJson['stdout'], true, 16, JSON_THROW_ON_ERROR);
		expect($decodedStats['driver'])->toBe('memory');

		$inv = $runner->run(['invalidate-tag', 'device:10', '--format=json']);
		expect($inv['exitCode'])->toBe(0);
		expect($cache->get('k1', 'devices'))->toBeNull();
		expect($runner->run(['invalidate-tag'])['exitCode'])->toBe(1);

		$cache->set('k2', 'v2', 300, 'devices');
		expect($runner->run(['flush', '--group=devices'])['exitCode'])->toBe(0);
		expect($runner->run(['flush', '--all', '--format=json'])['exitCode'])->toBe(0);
		expect($runner->run(['flush'])['exitCode'])->toBe(1);

		expect($runner->run(['prune'])['exitCode'])->toBe(0);
		expect($runner->run(['prune', '--format=json'])['exitCode'])->toBe(0);
		expect($runner->run(['queue-status'])['exitCode'])->toBe(0);

		// Enqueue maintenance actions and execute through built-in cache_maintenance handler.
		$queue->enqueue('cache_maintenance', ['action' => 'flush_group', 'group' => 'devices']);
		$queue->enqueue('cache_maintenance', ['action' => 'invalidate_tags', 'tags' => ['device:1']]);
		$queue->enqueue('cache_maintenance', ['action' => 'prune']);
		$queue->enqueue('cache_maintenance', ['action' => 'unknown_op'], null, 1);

		$qStatus = $runner->run(['queue-status', '--queue=cache_maintenance', '--format=json']);
		expect($qStatus['exitCode'])->toBe(0);
		expect($qStatus['stdout'])->toContain('cache_maintenance');

		$qRun = $runner->run(['queue-run', '--queue=cache_maintenance', '--limit=10', '--format=json']);
		expect($qRun['exitCode'])->toBe(0);
		$runData = json_decode($qRun['stdout'], true, 16, JSON_THROW_ON_ERROR);
		expect($runData['completed'])->toBe(3);
		expect($runData['deadLettered'])->toBe(1);

		// Queue without custom handler reclaims expired leases cleanly.
		expect($runner->run(['queue-run', '--queue=custom_q'])['exitCode'])->toBe(0);
		expect($runner->run(['queue-run'])['exitCode'])->toBe(1);
		expect($runner->run(['stats', '--format=xml'])['exitCode'])->toBe(1);
		expect($runner->run(['nonexistent'])['exitCode'])->toBe(1);
	});

it('ecosystem hooks casc doctor mcp and api', function () {
		$settings = Settings::fromRow(['cache_driver' => 'memory', 'cache_redis_secret_ref' => 'env:REDIS_PW']);
		$cache    = new CacheService(new MemoryDriver(50), 300, 65536, 15, 1.0, 0, 1);
		$queue    = new QueueService(new MemoryQueueStorage());

		$cache->set('secret_entry', ['token' => 'never-export-this'], 300, 'devices');
		$queue->enqueue('sync_jobs', ['payload_secret' => 'never-leak']);

		// 1. CasC provider (config-only export, validate, plan, apply).
		$captured = null;
		$registrar = new class ($captured) {
			/** @var mixed */
			public mixed $registered;

			/** @param mixed $ref */
			public function __construct(mixed &$ref) {
				$this->registered = &$ref;
			}

			/** @param mixed $descriptor */
			public function register(mixed $descriptor): void {
				$this->registered = $descriptor;
			}
		};

		$saved = null;
		expect(CascProvider::register(
			$registrar,
			static fn (): Settings => $settings,
			static function (Settings $next) use (&$saved): bool {
				$saved = $next;

				return true;
			}
		))->toBeTrue();
		expect($captured)->toBeArray();
		expect($captured['slug'])->toBe('cache');

		$exported = ($captured['export'])([]);
		expect($exported['cache_driver'])->toBe('memory');
		expect($exported['cache_redis_secret_ref'])->toBe('env:REDIS_PW');
		expect($exported)->not->toHaveKey('plugin_cache_entries');

		expect(($captured['validate'])(['cache_default_ttl' => 600]))->toBe([]);
		$plan = ($captured['plan'])(['cache_default_ttl' => 600], []);
		expect($plan)->toHaveCount(1);
		expect($plan[0]['operation'])->toBe('update');

		$applied = ($captured['apply'])(['cache_default_ttl' => 600], 'hash123', []);
		expect($applied['ok'])->toBeTrue();
		expect($saved)->toBeInstanceOf(Settings::class);
		expect($saved->defaultTtl)->toBe(600);

		// 2. Doctor checks (mode=list and mode=run) & debug info.
		$factoryCalls = 0;
		$listChecks   = DoctorChecks::buildChecks(
			static function () use ($cache, &$factoryCalls): CacheService {
				$factoryCalls++;

				return $cache;
			},
			static function () use ($queue, &$factoryCalls): QueueService {
				$factoryCalls++;

				return $queue;
			},
			['mode' => 'list', 'plugin' => 'cache']
		);
		expect($factoryCalls)->toBe(0);
		expect($listChecks)->toHaveCount(3);

		foreach ($listChecks as $check) {
			expect($check['id'])->toStartWith('cache.');
			expect($check['plugin'])->toBe('cache');
			expect($check['status'])->toBe('info');
		}

		$checks = DoctorChecks::buildChecks(
			static fn (): CacheService => $cache,
			static fn (): QueueService => $queue,
			['mode' => 'run', 'plugin' => 'cache']
		);
		expect($checks)->toHaveCount(3);

		foreach ($checks as $check) {
			expect($check['id'])->toStartWith('cache.');
			expect($check['plugin'])->toBe('cache');
			expect($check['category'])->toBe('Cache');
			expect($check['title'])->not->toBe('');
			expect($check['status'])->toBe('ok', $check['id']);
			expect($check['message'])->not->toBe('');
			expect($check['details'])->toBeArray();
			expect($check['remediation'])->toBeString();
		}

		$debug = DoctorChecks::buildDebugInfo(
			static fn (): CacheService => $cache,
			static fn (): QueueService => $queue,
			static fn (): Settings => $settings,
			'0.1.0'
		);
		expect($debug)->toHaveCount(1);
		expect($debug[0]['id'])->toBe('cache.overview');
		expect($debug[0]['plugin'])->toBe('cache');
		expect($debug[0]['fields']['redis_secret_ref']['value'])->toBe('configured');

		foreach ($debug[0]['fields'] as $fieldKey => $field) {
			expect($field['label'])->toBeString();
			expect(is_scalar($field['value']))->toBeTrue();
		}

		expect(json_encode($debug, JSON_THROW_ON_ERROR))->not->toContain('never-export-this');
		expect(json_encode($debug, JSON_THROW_ON_ERROR))->not->toContain('never-leak');

		// 3. MCP abilities.
		$abilities    = [];
		$mcpRegistrar = new class ($abilities) {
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

		McpAbilities::register(
			$mcpRegistrar,
			static fn (): CacheService => $cache,
			static fn (): QueueService => $queue,
			static fn (int $uid): bool => $uid > 0
		);
		expect($abilities)->toHaveKey('cache-get-stats');
		expect($abilities)->toHaveKey('cache-list-groups');
		expect($abilities)->toHaveKey('cache-queue-status');

		// Every type: array in input_schema/output_schema must define both items and maxItems.
		foreach ($abilities as $abilityId => $spec) {
			foreach (['input_schema', 'output_schema'] as $schemaKey) {
				$schema = $spec[$schemaKey] ?? [];

				if (is_array($schema) && is_array($schema['properties'] ?? null)) {
					foreach ($schema['properties'] as $propName => $propSchema) {
						if (is_array($propSchema) && ($propSchema['type'] ?? null) === 'array') {
							expect($propSchema)->toHaveKey('items');
							expect($propSchema['maxItems'] ?? null)->toBeInt();
						}
					}
				}
			}
		}

		expect($abilities['cache-list-groups']['output_schema']['properties']['groups']['maxItems'])->toBe(256);
		expect($abilities['cache-queue-status']['output_schema']['properties']['queues']['maxItems'])->toBe(256);

		$mcpStats  = ($abilities['cache-get-stats']['execute'])(1, new \stdClass());
		$mcpGroups = ($abilities['cache-list-groups']['execute'])(1, new \stdClass());
		$mcpQueues = ($abilities['cache-queue-status']['execute'])(1, new \stdClass());
		expect($mcpStats['driver'])->toBe('memory');
		expect($mcpGroups['groups'][0]['group'])->toBe('devices');
		expect($mcpQueues['queues'][0]['queue'])->toBe('sync_jobs');
		expect(McpAbilities::userHasViewRealm(0))->toBeFalse();

		// 4. API resources (canonical plugin_rest descriptors).
		$resources = ApiResources::build(static fn (): CacheService => $cache, static fn (): QueueService => $queue);
		expect($resources)->toHaveCount(2);
		expect($resources[0]['plugin'])->toBe('cache');
		expect($resources[0]['collection'])->toBe('cacheGroups');
		expect($resources[0]['realm_read'])->toBe('cache_view.php');
		expect(($resources[0]['handlers']['list'])(['user_id' => 1]))->toHaveCount(1);
		expect(($resources[0]['handlers']['get'])('devices', ['user_id' => 1])['group'])->toBe('devices');
		expect(($resources[0]['handlers']['get'])('missing', ['user_id' => 1]))->toBeNull();

		expect($resources[1]['plugin'])->toBe('cache');
		expect($resources[1]['collection'])->toBe('cacheQueues');
		expect($resources[1]['realm_read'])->toBe('cache_view.php');
		expect(($resources[1]['handlers']['list'])(['user_id' => 1]))->toHaveCount(1);
		expect(($resources[1]['handlers']['get'])('sync_jobs', ['user_id' => 1])['queue'])->toBe('sync_jobs');
		expect(($resources[1]['handlers']['get'])('missing', ['user_id' => 1]))->toBeNull();
	});

it('procedural setup helpers hooks and ui renderers', function () {
		expect(cache_php_supported())->toBeTrue();
		expect(cache_boot())->toBeTrue();
		expect(cache_refuse_unsupported_php())->toBeFalse();

		$info = plugin_cache_version();
		expect($info['name'])->toBe('cache');
		expect($info['longname'])->toBe('Object Cache & Batch Queue');
		expect($info['compat'])->toBe('1.2.31');

		$cache = new CacheService(new MemoryDriver(50), 300, 65536, 15, 1.0, 0, 1);
		$queue = new QueueService(new MemoryQueueStorage());
		cache_reset_runtime($cache, $queue);

		expect(cacti_cache_set('k', ['hello' => 'world'], 60, 'default', ['tag:1']))->toBeTrue();
		expect(cacti_cache_get('k'))->toBe(['hello' => 'world']);
		expect(cacti_cache_remember('r1', 60, static fn (): string => 'rem'))->toBe('rem');
		expect(cacti_cache_invalidate_tags(['tag:1']))->toBe(1);
		expect(cacti_cache_get('k'))->toBeNull();
		expect(cacti_cache_delete('r1'))->toBeTrue();

		// Exercise setup.php hooks.
		$GLOBALS['menu']     = [];
		$GLOBALS['tabs']     = [];
		$GLOBALS['settings'] = [];
		cache_config_arrays();
		cache_config_settings();
		expect($GLOBALS['tabs'])->toHaveKey('cache');
		$nav = cache_draw_navigation_text([]);
		expect($nav)->toHaveKey('cache_view.php:');
		cache_poller_bottom();

		$checks = cache_doctor_register_checks(['mode' => 'run', 'plugin' => 'cache']);
		expect($checks)->toHaveCount(3);
		expect($checks)->not->toHaveKey('mode');
		expect($checks[0]['id'])->toBe('cache.driver_connectivity');

		$debug = cache_doctor_register_debug_info(['plugin' => 'cache']);
		expect($debug)->toHaveCount(1);
		expect($debug)->not->toHaveKey('plugin');
		expect($debug[0]['id'])->toBe('cache.overview');
		expect($debug[0]['plugin'])->toBe('cache');

		$resources = cache_api_register_resources([]);
		expect($resources)->toHaveCount(2);
		expect($resources[0]['collection'])->toBe('cacheGroups');
		expect($resources[1]['collection'])->toBe('cacheQueues');
		expect($resources[0]['realm_read'])->toBe('cache_view.php');

		// Exercise PagesRenderer for all 3 console views.
		$session = [];
		$csrf    = CsrfGuard::hiddenField($session);
		$view    = PagesRenderer::renderViewDashboard($cache->stats(), $queue->status());
		$oper    = PagesRenderer::renderOperatorConsole($csrf, [], ['ok'], ['err']);
		$admin   = PagesRenderer::renderAdminConsole($csrf, Settings::fromRow([]), $cache->driver()->metrics(), ['ok'], []);

		expect($view)->toContain('Object Cache Overview');
		expect($oper)->toContain(CsrfGuard::FIELD_NAME);
		expect($admin)->toContain('Driver &amp; Policy Configuration');
	});
