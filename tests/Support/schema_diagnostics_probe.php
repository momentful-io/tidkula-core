<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

// Load an isolated validator/schema pair; never edit a normative or bundled master.
require __DIR__ . '/../../vendor/autoload.php';
$path = $_SERVER['argv'][1] ?? throw new RuntimeException('Missing isolated validator path.');
require $path . '/src/Domain/Protocol/WireValidator.php';

use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Tests\Support\DateFixtures;

$p = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publications/39c3-opening.json'));
$p->record->{'future~field/name'} = 'private-value';
try {
    (new WireValidator())->validate(json_encode($p, JSON_THROW_ON_ERROR));
    throw new RuntimeException('The isolated schema did not reject its invalid field.');
} catch (InvalidDocument $error) {
    echo json_encode(['reason' => $error->reason, 'location' => $error->location], JSON_THROW_ON_ERROR);
}
