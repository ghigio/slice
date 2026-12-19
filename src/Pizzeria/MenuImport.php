<?php

namespace App\Pizzeria;

/** Menu completo letto da un file CSV, pronto per sostituire quello di una pizzeria. */
final readonly class MenuImport
{
    /**
     * @param list<MenuImportRow> $pizzas
     * @param list<string>        $ingredients ingredienti distinti, nell'ordine in cui compaiono
     */
    public function __construct(
        public array $pizzas,
        public array $ingredients,
    ) {
    }
}
