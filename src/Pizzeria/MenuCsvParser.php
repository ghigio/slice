<?php

namespace App\Pizzeria;

use App\Money\InvalidPriceException;
use App\Money\PriceParser;
use App\Pizzeria\Exception\MenuImportException;
use App\Text\NameNormalizer;

/**
 * Legge il menu di una pizzeria da CSV: colonne nome, prezzo (facoltativo) e ingredienti separati da «|».
 * La prima riga è l'intestazione e viene ignorata, come le righe vuote. Se una riga non è valida non si
 * importa nulla e si elencano tutti gli errori. Ingredienti uguali senza distinzione di maiuscole, accenti
 * e spazi diventano uno solo, con la prima forma incontrata.
 */
final class MenuCsvParser
{
    /** Separatori di colonna proposti nel form: chiave inviata dal browser → carattere. */
    public const array DELIMITERS = ['punto-e-virgola' => ';', 'virgola' => ',', 'tabulazione' => "\t"];

    public const int MAX_PIZZA_NAME_LENGTH = 80;
    public const int MAX_INGREDIENT_NAME_LENGTH = 60;

    public static function parse(string $content, string $delimiter): MenuImport
    {
        $records = self::records(self::utf8($content), $delimiter);
        array_shift($records);

        $errors = [];
        $pizzas = [];
        $pizzaLines = [];
        $ingredients = [];
        foreach ($records as $index => $cells) {
            $line = $index + 2;
            if ('' === implode('', array_map(fn (?string $cell) => NameNormalizer::clean((string) $cell), $cells))) {
                continue;
            }
            try {
                [$pizza, $priceCents, $rowIngredients] = self::row($cells);
            } catch (\DomainException $e) {
                $errors[] = sprintf('Riga %d: %s', $line, $e->getMessage());
                continue;
            }

            $key = NameNormalizer::normalize($pizza);
            if (isset($pizzaLines[$key])) {
                $errors[] = sprintf('Riga %d: «%s» compare già alla riga %d.', $line, $pizza, $pizzaLines[$key]);
                continue;
            }
            $pizzaLines[$key] = $line;

            $names = [];
            foreach ($rowIngredients as $ingredient) {
                $names[NameNormalizer::normalize($ingredient)] = $ingredients[NameNormalizer::normalize($ingredient)] ??= $ingredient;
            }
            $pizzas[] = new MenuImportRow($pizza, $priceCents, array_values($names));
        }

        if ([] !== $errors) {
            throw new MenuImportException($errors);
        }
        if ([] === $pizzas) {
            throw new MenuImportException(['Il file non contiene pizze.']);
        }

        return new MenuImport($pizzas, array_values($ingredients));
    }

    /**
     * @param list<string|null> $cells
     *
     * @return array{string, ?int, list<string>}
     */
    private static function row(array $cells): array
    {
        if (\count($cells) < 2 || \count($cells) > 3) {
            throw new \DomainException('servono le colonne nome, prezzo e ingredienti.');
        }

        $name = NameNormalizer::clean((string) $cells[0]);
        if ('' === $name) {
            throw new \DomainException('Il nome della pizza è obbligatorio.');
        }
        if (mb_strlen($name) > self::MAX_PIZZA_NAME_LENGTH) {
            throw new \DomainException(sprintf('Il nome della pizza può avere al massimo %d caratteri.', self::MAX_PIZZA_NAME_LENGTH));
        }

        $priceCents = self::price((string) $cells[1]);

        $ingredients = array_values(array_filter(array_map(NameNormalizer::clean(...), explode('|', (string) ($cells[2] ?? ''))), fn (string $i) => '' !== $i));
        foreach ($ingredients as $ingredient) {
            if (mb_strlen($ingredient) > self::MAX_INGREDIENT_NAME_LENGTH) {
                throw new \DomainException(sprintf("Il nome dell'ingrediente può avere al massimo %d caratteri.", self::MAX_INGREDIENT_NAME_LENGTH));
            }
        }

        return [$name, $priceCents, $ingredients];
    }

    private static function price(string $price): ?int
    {
        try {
            return PriceParser::parseOptionalCents($price);
        } catch (InvalidPriceException $e) {
            throw new \DomainException($e->getMessage(), 0, $e);
        }
    }

    /** Toglie il BOM; un file non UTF-8 (es. salvato da Excel) è letto come Windows-1252. */
    private static function utf8(string $content): string
    {
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }

        return str_starts_with($content, "\u{FEFF}") ? substr($content, 3) : $content;
    }

    /** @return list<list<string|null>> */
    private static function records(string $content, string $delimiter): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $content);
        rewind($stream);

        $records = [];
        while (false !== ($cells = fgetcsv($stream, null, $delimiter, '"', ''))) {
            $records[] = $cells;
        }
        fclose($stream);

        return $records;
    }
}
