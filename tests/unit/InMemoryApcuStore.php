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

use Somethingwithproof\Cache\Cache\ApcuStore;

/**
 * In-memory APCu test double implementing ApcuStore.
 */
final class InMemoryApcuStore implements ApcuStore {
	/**
	 * Toggle to simulate disabled APCu runtime.
	 */
	public bool $enabled = true;

	/**
	 * Stored entries keyed by APCu key.
	 *
	 * @var array<string, mixed>
	 */
	private array $data = [];

	/**
	 * Return whether APCu simulation is enabled.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool {
		return $this->enabled;
	}

	/**
	 * Fetch a value from memory.
	 *
	 * @param string $key Key.
	 * @param bool $success Set to true on hit.
	 * @return mixed
	 */
	public function fetch(string $key, bool &$success): mixed {
		if (!$this->enabled || !array_key_exists($key, $this->data)) {
			$success = false;

			return false;
		}

		$success = true;

		return $this->data[$key];
	}

	/**
	 * Store a value in memory.
	 *
	 * @param string $key Key.
	 * @param mixed $value Value.
	 * @param int $ttl Unused in unit double.
	 * @return bool
	 */
	public function store(string $key, mixed $value, int $ttl = 0): bool {
		if (!$this->enabled) {
			return false;
		}

		$this->data[$key] = $value;

		return true;
	}

	/**
	 * Add a key only when absent.
	 *
	 * @param string $key Key.
	 * @param mixed $value Value.
	 * @param int $ttl Unused in unit double.
	 * @return bool
	 */
	public function add(string $key, mixed $value, int $ttl = 0): bool {
		if (!$this->enabled || array_key_exists($key, $this->data)) {
			return false;
		}

		$this->data[$key] = $value;

		return true;
	}

	/**
	 * Delete a key from memory.
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public function delete(string $key): bool {
		if (!$this->enabled || !array_key_exists($key, $this->data)) {
			return false;
		}

		unset($this->data[$key]);

		return true;
	}

	/**
	 * Increment an existing integer key.
	 *
	 * @param string $key Key.
	 * @param int $step Increment step.
	 * @return int|false
	 */
	public function inc(string $key, int $step = 1): int|false {
		if (!$this->enabled || !isset($this->data[$key]) || !is_int($this->data[$key])) {
			return false;
		}

		$this->data[$key] += $step;

		return $this->data[$key];
	}

	/**
	 * Return simulated APCu info stats.
	 *
	 * @return array<string, mixed>
	 */
	public function info(): array {
		return [
			'num_entries' => count($this->data),
			'mem_size'    => 4096,
		];
	}
}
