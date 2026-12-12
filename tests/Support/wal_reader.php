<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

// A fresh process and independent connection; no lock wait may hide a blocked read.
$path = $_SERVER['argv'][1] ?? throw new RuntimeException('Missing database path.');
$pdo = new PDO('sqlite:' . $path);
$pdo->exec('PRAGMA busy_timeout = 0');
$started = hrtime(true);
$statement = $pdo->query('SELECT COUNT(*) FROM tidkula_publication WHERE hidden_reason IS NULL');
if (false === $statement) {
    throw new RuntimeException('The independent reader failed.');
}
$count = $statement->fetchColumn();
echo json_encode(['count' => (int) $count, 'seconds' => (hrtime(true) - $started) / 1e9], JSON_THROW_ON_ERROR);
