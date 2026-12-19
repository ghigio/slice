<?php

namespace App\Pizzeria\Exception;

/** File del menu non importabile; $errors elenca i problemi riga per riga, in italiano. */
final class MenuImportException extends CatalogRuleException
{
    /** @param list<string> $errors */
    public function __construct(public readonly array $errors)
    {
        parent::__construct(implode(' ', $errors));
    }
}
