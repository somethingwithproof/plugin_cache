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

use Somethingwithproof\Cache\Db\DbAdapter;

/**
 * SQLite-backed DbAdapter translating MariaDB upsert/ignore clauses for unit testing.
 */
final class SqliteMariaDbCompatAdapter implements DbAdapter {
	/**
	 * In-memory SQLite PDO handle.
	 */
	private \PDO $pdo;

	/**
	 * Last statement affected row count.
	 */
	private int $affected = 0;

	/**
	 * Construct an in-memory SQLite schema matching plugin_cache tables.
	 */
	public function __construct() {
		$this->pdo = new \PDO('sqlite::memory:');
		$this->pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
		$this->pdo->exec(
			'CREATE TABLE plugin_cache_entries (
				cache_id TEXT PRIMARY KEY,
				cache_group TEXT NOT NULL,
				cache_key TEXT NOT NULL,
				payload_json TEXT NOT NULL,
				tags_json TEXT NOT NULL,
				created_at INTEGER NOT NULL,
				expires_at INTEGER NOT NULL,
				payload_bytes INTEGER NOT NULL,
				UNIQUE(cache_group, cache_key)
			)'
		);
		$this->pdo->exec(
			'CREATE TABLE plugin_cache_tags (
				tag TEXT PRIMARY KEY,
				invalidations INTEGER NOT NULL,
				updated_at INTEGER NOT NULL
			)'
		);
		$this->pdo->exec(
			'CREATE TABLE plugin_cache_queue (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				queue_name TEXT NOT NULL,
				payload_json TEXT NOT NULL,
				status TEXT NOT NULL,
				available_at INTEGER NOT NULL,
				lease_until INTEGER NOT NULL,
				lease_token TEXT NOT NULL,
				attempts INTEGER NOT NULL,
				max_attempts INTEGER NOT NULL,
				cursor_json TEXT NULL,
				idempotency_key TEXT NULL,
				last_error TEXT NOT NULL,
				created_at INTEGER NOT NULL,
				updated_at INTEGER NOT NULL,
				UNIQUE(queue_name, idempotency_key)
			)'
		);
		$this->pdo->exec(
			'CREATE TABLE plugin_cache_metrics (
				metric_name TEXT PRIMARY KEY,
				metric_value INTEGER NOT NULL,
				updated_at INTEGER NOT NULL
			)'
		);
	}

	/**
	 * Execute a SQL statement with minimal MariaDB-to-SQLite dialect adaptation.
	 *
	 * @param string $sql Parameterized SQL query.
	 * @param list<bool|float|int|string|null> $params Positional bindings.
	 * @return bool
	 */
	public function execute(string $sql, array $params = []): bool {
		$adapted        = $this->adaptSql($sql);
		$stmt           = $this->pdo->prepare($adapted);
		$ok             = $stmt->execute($params);
		$this->affected = $stmt->rowCount();

		return $ok;
	}

	/**
	 * Fetch a scalar cell.
	 *
	 * @param string $sql Parameterized SQL query.
	 * @param list<bool|float|int|string|null> $params Positional bindings.
	 * @return mixed
	 */
	public function fetchCell(string $sql, array $params = []): mixed {
		$stmt = $this->pdo->prepare($sql);
		$stmt->execute($params);

		return $stmt->fetchColumn();
	}

	/**
	 * Fetch a single associative row.
	 *
	 * @param string $sql Parameterized SQL query.
	 * @param list<bool|float|int|string|null> $params Positional bindings.
	 * @return array<string, mixed>|null
	 */
	public function fetchRow(string $sql, array $params = []): ?array {
		$stmt = $this->pdo->prepare($sql);
		$stmt->execute($params);
		$row = $stmt->fetch(\PDO::FETCH_ASSOC);

		return is_array($row) ? $row : null;
	}

	/**
	 * Fetch all matching associative rows.
	 *
	 * @param string $sql Parameterized SQL query.
	 * @param list<bool|float|int|string|null> $params Positional bindings.
	 * @return list<array<string, mixed>>
	 */
	public function fetchAssoc(string $sql, array $params = []): array {
		$stmt = $this->pdo->prepare($sql);
		$stmt->execute($params);
		/** @var list<array<string, mixed>> $rows */
		$rows = $stmt->fetchAll(\PDO::FETCH_ASSOC);

		return $rows;
	}

	/**
	 * Return last auto-increment insert ID.
	 *
	 * @return int
	 */
	public function lastInsertId(): int {
		return (int) $this->pdo->lastInsertId();
	}

	/**
	 * Return affected rows from the previous execute().
	 *
	 * @return int
	 */
	public function affectedRows(): int {
		return $this->affected;
	}

	/**
	 * Translate MariaDB-specific upsert/limit/timestamp syntax to SQLite equivalents for unit tests.
	 *
	 * @param string $sql MariaDB SQL query.
	 * @return string
	 */
	private function adaptSql(string $sql): string {
		$sql = str_replace('UNIX_TIMESTAMP()', "CAST(strftime('%s','now') AS INTEGER)", $sql);

		if (str_contains($sql, 'INSERT IGNORE INTO')) {
			return str_replace('INSERT IGNORE INTO', 'INSERT OR IGNORE INTO', $sql);
		}

		if (str_contains($sql, 'INSERT INTO plugin_cache_entries') && str_contains($sql, 'FROM plugin_cache_entries AS lock_row') && str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
			$prefix = preg_replace('/\s+LOCK IN SHARE MODE\s+ON DUPLICATE KEY UPDATE.*$/s', '', $sql) ?? $sql;

			return $prefix . ' ON CONFLICT(cache_id) DO UPDATE SET
				  payload_json = excluded.payload_json,
				  tags_json = excluded.tags_json,
				  created_at = excluded.created_at,
				  expires_at = excluded.expires_at,
				  payload_bytes = excluded.payload_bytes';
		}

		if (str_contains($sql, 'INSERT INTO plugin_cache_entries') && str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
			return 'INSERT INTO plugin_cache_entries (cache_id, cache_group, cache_key, payload_json, tags_json, created_at, expires_at, payload_bytes)
				VALUES (?, ?, ?, ?, ?, ?, ?, ?)
				ON CONFLICT(cache_id) DO UPDATE SET
				  payload_json = excluded.payload_json,
				  tags_json = excluded.tags_json,
				  created_at = excluded.created_at,
				  expires_at = excluded.expires_at,
				  payload_bytes = excluded.payload_bytes';
		}

		if (str_contains($sql, 'INSERT INTO plugin_cache_tags') && str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
			$prefix = preg_replace('/\s+ON DUPLICATE KEY UPDATE.*$/s', '', $sql) ?? $sql;

			return $prefix . ' ON CONFLICT(tag) DO UPDATE SET
				  invalidations = plugin_cache_tags.invalidations + 1,
				  updated_at = excluded.updated_at';
		}

		if (str_contains($sql, 'INSERT INTO plugin_cache_metrics') && str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
			$prefix = preg_replace('/\s+ON DUPLICATE KEY UPDATE.*$/s', '', $sql) ?? $sql;

			return $prefix . ' ON CONFLICT(metric_name) DO UPDATE SET
				  metric_value = plugin_cache_metrics.metric_value + excluded.metric_value,
				  updated_at = excluded.updated_at';
		}

		if (str_contains($sql, 'UPDATE plugin_cache_queue') && str_contains($sql, 'ORDER BY available_at ASC, id ASC')) {
			return 'UPDATE plugin_cache_queue
				SET status = ?, lease_until = ?, lease_token = ?, attempts = attempts + 1, updated_at = ?
				WHERE id = (
					SELECT id FROM plugin_cache_queue
					WHERE queue_name = ? AND status = ? AND available_at <= ?
					ORDER BY available_at ASC, id ASC
					LIMIT 1
				)';
		}

		return $sql;
	}
}
