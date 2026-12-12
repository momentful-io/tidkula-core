<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api The complete unchanged original plus typed readonly discovery views. */
final readonly class Publication
{
    /**
     * @param list<string>|null $requiredExtensions
     */
    public function __construct(
        public string $id,
        public string $publisher,
        public int $revision,
        public string $updated,
        public PublicationStatus $status,
        public string $canonicalJson,
        public ?Record $record = null,
        public ?string $expires = null,
        public ?WithdrawalReason $reason = null,
        public ?OpaqueJson $extensions = null,
        public ?array $requiredExtensions = null,
    ) {}
}
