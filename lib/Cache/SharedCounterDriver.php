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

namespace Somethingwithproof\Cache\Cache;

/**
 * Optional capability for shared cache drivers that persist and aggregate
 * installation-wide telemetry counters across PHP processes (web, poller, CLI,
 * and Cacti script server).
 */
interface SharedCounterDriver {
	/**
	 * Atomically add positive counter deltas to shared installation-wide telemetry storage.
	 *
	 * @param array<string, int> $deltas Map of counter name to positive increment delta.
	 * @return void
	 */
	public function recordCounters(array $deltas): void;

	/**
	 * Read installation-wide aggregated telemetry counters from shared storage.
	 *
	 * @return array<string, int> Map of counter name to cumulative non-negative total.
	 */
	public function readCounters(): array;
}
