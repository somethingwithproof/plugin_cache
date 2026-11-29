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

$pluginRoot = dirname(__DIR__);

if (defined('CACTI_VERSION') && function_exists('db_execute_prepared')) {
	require_once $pluginRoot . '/setup.php';
	cache_boot();

	return;
}

$cactiRoot = rtrim((string) getenv('CACTI_PATH'), '/');

if ($cactiRoot === '' || !is_file($cactiRoot . '/include/cli_check.php')) {
	fwrite(STDERR, "Set CACTI_PATH to a configured Cacti checkout for integration tests.\n");
	exit(2);
}

$previousCwd = getcwd();
chdir($cactiRoot);

/*
 * PHPUnit 11.5 includes bootstrap scripts inside Application::loadBootstrapScript()
 * (method scope) rather than global scope. Prefer tests/run-integration.php which
 * loads cli_check.php in genuine global scope; bind core Cacti globals here as a
 * fallback when phpunit is invoked directly.
 */
global $config,
	$no_http_headers,
	$cacti_version,
	$cacti_session_name,
	$cacti_country,
	$cacti_locale,
	$cacti_textdomains,
	$i18n,
	$i18n_date_placeholders,
	$lang2locale,
	$path2calendar,
	$path2colorpicker,
	$path2ms,
	$path2msfilter,
	$path2timepicker,
	$conn_mode,
	$is_request_ajax,
	$local_db_cnn_id,
	$remote_db_cnn_id,
	$url_path,
	$database_type,
	$database_default,
	$database_hostname,
	$database_username,
	$database_password,
	$database_port,
	$database_retries,
	$database_ssl,
	$database_ssl_key,
	$database_ssl_cert,
	$database_ssl_ca,
	$database_ssl_capath,
	$database_ssl_verify_server_cert,
	$database_persist,
	$database_sessions,
	$database_total_queries,
	$rdatabase_type,
	$rdatabase_default,
	$rdatabase_hostname,
	$rdatabase_username,
	$rdatabase_password,
	$rdatabase_port,
	$rdatabase_retries,
	$rdatabase_ssl,
	$rdatabase_ssl_key,
	$rdatabase_ssl_cert,
	$rdatabase_ssl_ca,
	$rdatabase_ssl_capath,
	$rdatabase_ssl_verify_server_cert,
	$cnn_id,
	$db_conn,
	$cacti_db_link,
	$settings,
	$menu,
	$tabs,
	$colors,
	$messages,
	$plugins,
	$plugins_integrated,
	$plugin_hooks,
	$plugin_architecture,
	$user_auth_realm_filenames;

$preDefinedVars = array_keys(get_defined_vars());

require_once $cactiRoot . '/include/cli_check.php';

foreach (get_defined_vars() as $varName => $varValue) {
	if ($varName !== 'preDefinedVars' && !in_array($varName, $preDefinedVars, true) && !array_key_exists($varName, $GLOBALS)) {
		$GLOBALS[$varName] = $varValue;
	}
}

require_once $pluginRoot . '/setup.php';
cache_boot();

if (is_string($previousCwd)) {
	chdir($previousCwd);
}
