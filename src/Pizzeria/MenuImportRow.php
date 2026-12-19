<?php

namespace App\Pizzeria;

/** Pizza letta dal file del menu, già validata; gli ingredienti sono nella forma scelta per tutto il file. */
final readonly class MenuImportRow
{
    /** @param list<string> $ingredientNames */
    public function __construct(
        public string $name,
        public ?int $priceCents,
        public array $ingredientNames,
    ) {
    }
}
