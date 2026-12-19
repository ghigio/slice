<?php

namespace App\Tests\Unit\Pizzeria;

use App\Pizzeria\Exception\MenuImportException;
use App\Pizzeria\MenuCsvParser;
use App\Pizzeria\MenuImportRow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MenuCsvParserTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function separators(): iterable
    {
        yield 'punto e virgola' => [';', "nome;prezzo;ingredienti\nDiavola;7,50;pomodoro|mozzarella|salame piccante\nMarinara;;pomodoro|aglio\n"];
        yield 'virgola' => [',', "nome,prezzo,ingredienti\nDiavola,\"7,50\",pomodoro|mozzarella|salame piccante\nMarinara,,pomodoro|aglio\n"];
        yield 'tabulazione' => ["\t", "nome\tprezzo\tingredienti\nDiavola\t7.50\tpomodoro|mozzarella|salame piccante\nMarinara\t\tpomodoro|aglio\n"];
    }

    #[DataProvider('separators')]
    public function testLeggeRigheConIlSeparatoreScelto(string $delimiter, string $csv): void
    {
        $import = MenuCsvParser::parse($csv, $delimiter);

        self::assertEquals([
            new MenuImportRow('Diavola', 750, ['pomodoro', 'mozzarella', 'salame piccante']),
            new MenuImportRow('Marinara', null, ['pomodoro', 'aglio']),
        ], $import->pizzas);
        self::assertSame(['pomodoro', 'mozzarella', 'salame piccante', 'aglio'], $import->ingredients);
    }

    public function testBomRigheVuoteEColonnaIngredientiFacoltativa(): void
    {
        $import = MenuCsvParser::parse("\u{FEFF}nome;prezzo;ingredienti\r\n\r\nFocaccia;4\r\n;;\r\n", ';');

        self::assertEquals([new MenuImportRow('Focaccia', 400, [])], $import->pizzas);
        self::assertSame([], $import->ingredients);
    }

    public function testIngredientiPulitiEUnificati(): void
    {
        $import = MenuCsvParser::parse("nome;prezzo;ingredienti\n  Quattro   formaggi ;8;  Mozzarella | | gorgonzola|MOZZARELLA \nWurstel;7;mozzarella|Würstel\nAltra;7;wurstel\n", ';');

        self::assertEquals([
            new MenuImportRow('Quattro formaggi', 800, ['Mozzarella', 'gorgonzola']),
            new MenuImportRow('Wurstel', 700, ['Mozzarella', 'Würstel']),
            new MenuImportRow('Altra', 700, ['Würstel']),
        ], $import->pizzas);
        self::assertSame(['Mozzarella', 'gorgonzola', 'Würstel'], $import->ingredients);
    }

    public function testFileWindows1252Convertito(): void
    {
        $import = MenuCsvParser::parse(mb_convert_encoding("nome;prezzo;ingredienti\nCapricciosa;8;funghi|würstel\n", 'Windows-1252', 'UTF-8'), ';');

        self::assertSame(['funghi', 'würstel'], $import->ingredients);
    }

    public function testRaccoglieTuttiGliErroriPerRiga(): void
    {
        $csv = implode("\n", [
            'nome;prezzo;ingredienti',
            ';7;pomodoro',
            str_repeat('a', 81).';7;',
            'Margherita;tanto;pomodoro',
            'Marinara;200;',
            'margherità;5;',
            'Margherita;5;',
            'Bufala;8;'.str_repeat('b', 61),
            'Troppe;8;x;y',
        ]);

        try {
            MenuCsvParser::parse($csv, ';');
            self::fail('Attesa MenuImportException');
        } catch (MenuImportException $e) {
            self::assertSame([
                'Riga 2: Il nome della pizza è obbligatorio.',
                'Riga 3: Il nome della pizza può avere al massimo 80 caratteri.',
                'Riga 4: Inserisci un prezzo valido, per esempio 7,50.',
                'Riga 5: Il prezzo deve essere tra 0,01 € e 100,00 €.',
                'Riga 7: «Margherita» compare già alla riga 6.',
                "Riga 8: Il nome dell'ingrediente può avere al massimo 60 caratteri.",
                'Riga 9: servono le colonne nome, prezzo e ingredienti.',
            ], $e->errors);
        }
    }

    public function testFileSenzaPizze(): void
    {
        $this->expectException(MenuImportException::class);
        $this->expectExceptionMessage('Il file non contiene pizze.');

        MenuCsvParser::parse("nome;prezzo;ingredienti\n\n", ';');
    }
}
