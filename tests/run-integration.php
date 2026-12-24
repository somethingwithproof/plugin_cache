#!/usr/bin/env php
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

/*
 * Loads Cacti's cli_check.php in genuine top-level global scope before handing
 * control to Pest (whose --bootstrap runs inside a method scope where
 * Cacti's top-level globals such as $database_* and $lang2locale would be local).
 */

$cactiRoot = rtrim((string) getenv('CACTI_PATH'), '/');

if ($cactiRoot === '' || !is_file($cactiRoot . '/include/cli_check.php')) {
	fwrite(STDERR, "Set CACTI_PATH to a configured Cacti checkout for integration tests.\n");
	exit(2);
}

$pluginRoot  = dirname(__DIR__);
$previousCwd = getcwd();
chdir($cactiRoot);

require_once $cactiRoot . '/include/cli_check.php';
require_once $pluginRoot . '/setup.php';
cache_boot();

if (is_string($previousCwd)) {
	chdir($previousCwd);
}

$runner = $pluginRoot . '/vendor/bin/pest';
$_SERVER['argv'] = array_merge(
	[$runner, '--configuration', $pluginRoot . '/phpunit-integration.xml'],
	array_slice($argv ?? [], 1)
);
$_SERVER['argc'] = count($_SERVER['argv']);

require $runner;
