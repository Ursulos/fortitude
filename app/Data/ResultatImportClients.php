<?php
declare(strict_types=1);

namespace App\Data;

final readonly class ResultatImportClients
{
    /** @param list<array{ligne:int,code:string,motif:string}> $rejets */
    public function __construct(
        public int $importes,
        public int $rejetes,
        public array $rejets,
    ) {
    }
}
