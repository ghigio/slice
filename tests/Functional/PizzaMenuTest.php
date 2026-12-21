<?php

namespace App\Tests\Functional;

use App\Entity\Eater;
use App\Entity\Evening;
use App\Entity\Ingredient;
use App\Entity\MenuPizza;
use App\Entity\Pizza;
use App\Entity\Pizzeria;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

/**
 * Pagina del gruppo con una pizzeria nota: scelta dal menu con filtro per ingrediente.
 */
final class PizzaMenuTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private EntityManagerInterface $em;
    private Evening $evening;
    private Eater $rossi;
    private Pizzeria $gino;
    /** @var array<string, Ingredient> */
    private array $ingredients = [];
    /** @var array<string, MenuPizza> */
    private array $menu = [];

    protected function setUp(): void
    {
        self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->gino = new Pizzeria('Da Gino');
        foreach (['Pomodoro', 'Mozzarella', 'Salamino piccante', 'Basilico'] as $name) {
            $this->ingredients[$name] = new Ingredient($this->gino, $name);
        }
        foreach ([
            'Margherita' => [700, ['Pomodoro', 'Mozzarella', 'Basilico']],
            'Diavola' => [800, ['Pomodoro', 'Mozzarella', 'Salamino piccante']],
            'Marinara' => [null, ['Pomodoro']],
        ] as $name => [$price, $ingredients]) {
            $this->menu[$name] = new MenuPizza($this->gino, $name, $price);
            $this->menu[$name]->setIngredients(array_map(fn (string $i) => $this->ingredients[$i], $ingredients));
        }
        $this->evening = new Evening('Serata', new \DateTimeImmutable('2026-10-19'), 'Org');
        $this->evening->setKnownPizzeria($this->gino);
        $this->rossi = new Eater($this->evening, 'Famiglia Rossi');
        $this->em->persist($this->gino);
        $this->em->persist($this->evening);
        $this->em->flush();
    }

    public function testSenzaPizzeriaNotaNessunMenu(): void
    {
        $evening = new Evening('Altra', new \DateTimeImmutable('2026-10-19'), 'Org', 'Bella Napoli');
        $eater = new Eater($evening, 'Famiglia Bianchi');
        $this->em->persist($evening);
        $this->em->flush();

        $crawler = $this->createLiveComponent('PizzaOrder', ['eater' => $eater])->render()->crawler();

        self::assertCount(0, $crawler->filter('button:contains("Scegli dal menu")'));
        self::assertCount(0, $crawler->filter('[data-menu]'));
    }

    public function testMenuSempreVisibileConIngredientiEPrezzi(): void
    {
        $crawler = $this->component()->render()->crawler();

        self::assertCount(0, $crawler->filter('button:contains("Scegli dal menu")'));
        self::assertSame(['Diavola', 'Margherita', 'Marinara'], $this->menuNames($crawler));
        self::assertStringContainsString('Basilico, Mozzarella, Pomodoro', $crawler->filter('[data-menu-pizza]')->eq(1)->text());
        self::assertSame(['8,00 €', '7,00 €', 'ND'], $crawler->filter('[data-menu-pizza-price]')->each(fn (Crawler $n) => $n->text()));
    }

    public function testFiltroPerIngredientiAFagiolini(): void
    {
        $component = $this->component();
        $crawler = $component->render()->crawler();
        self::assertSame(['Basilico', 'Mozzarella', 'Pomodoro', 'Salamino piccante'], $this->options($crawler), 'Suggerimenti in ordine alfabetico');
        self::assertCount(0, $crawler->filter('[data-ingredient-chip]'));

        $crawler = $component->call('addIngredientFilter', ['ingredientId' => $this->ingredients['Mozzarella']->getId()])->render()->crawler();
        self::assertSame(['Diavola', 'Margherita'], $this->menuNames($crawler));
        self::assertSame(['Mozzarella'], $crawler->filter('[data-ingredient-chip-name]')->each(fn (Crawler $n) => $n->text()));
        self::assertSame(['Basilico', 'Pomodoro', 'Salamino piccante'], $this->options($crawler), 'Gli ingredienti scelti non si propongono più');

        $crawler = $component->call('addIngredientFilter', ['ingredientId' => $this->ingredients['Basilico']->getId()])->render()->crawler();
        self::assertSame(['Margherita'], $this->menuNames($crawler), 'Con più ingredienti servono tutti');
        self::assertSame(['Basilico', 'Mozzarella'], $crawler->filter('[data-ingredient-chip-name]')->each(fn (Crawler $n) => $n->text()));

        $crawler = $component->call('addIngredientFilter', ['ingredientId' => $this->ingredients['Salamino piccante']->getId()])->render()->crawler();
        self::assertSame([], $this->menuNames($crawler));
        self::assertStringContainsString('Nessuna pizza con questi ingredienti.', $crawler->filter('[data-menu]')->text());

        $crawler = $component->call('removeIngredientFilter', ['ingredientId' => $this->ingredients['Salamino piccante']->getId()])->render()->crawler();
        self::assertSame(['Margherita'], $this->menuNames($crawler));

        $crawler = $component->call('clearFilter')->render()->crawler();
        self::assertCount(3, $crawler->filter('[data-menu-pizza]'));
        self::assertCount(0, $crawler->filter('[data-ingredient-chip]'));
    }

    public function testRicercaProponeLePizzeDelMenuConIlLoroLink(): void
    {
        $component = $this->component();
        $crawler = $component->render()->crawler();
        self::assertSame('Cerca nel menu', $crawler->filter('label[for="eater-'.$this->rossi->getId().'-ingredient-search"]')->text());
        self::assertSame(['Diavola', 'Margherita', 'Marinara'], $this->pizzaOptions($crawler));
        $diavola = $crawler->filter('[data-menu-option]')->eq(0);
        self::assertSame('diavola', $diavola->attr('data-search'));
        self::assertSame(sprintf('/g/%s/menu/%d', $this->rossi->getToken(), $this->menu['Diavola']->getId()), $diavola->attr('href'));
        self::assertStringContainsString('8,00 €', $diavola->text());

        $basilico = $this->ingredients['Basilico']->getId();
        $crawler = $component->call('addIngredientFilter', ['ingredientId' => $basilico])->render()->crawler();
        self::assertSame(['Margherita'], $this->pizzaOptions($crawler), 'Con un fagiolino restano le pizze che lo contengono');
        self::assertSame(
            sprintf('/g/%s/menu/%d?ingredienti%%5B0%%5D=%d', $this->rossi->getToken(), $this->menu['Margherita']->getId(), $basilico),
            $crawler->filter('[data-menu-option]')->attr('href'),
        );
    }

    public function testRicercaAncheSenzaIngredienti(): void
    {
        $toto = new Pizzeria('Da Totò');
        new MenuPizza($toto, 'Capricciosa', 900);
        $evening = new Evening('Altra', new \DateTimeImmutable('2026-10-19'), 'Org');
        $evening->setKnownPizzeria($toto);
        $eater = new Eater($evening, 'Famiglia Bianchi');
        $this->em->persist($toto);
        $this->em->persist($evening);
        $this->em->flush();

        $crawler = $this->createLiveComponent('PizzaOrder', ['eater' => $eater])->render()->crawler();

        self::assertSame(['Capricciosa'], $this->pizzaOptions($crawler));
    }

    public function testIngredienteDiAltraPizzeriaIgnorato(): void
    {
        $other = new Pizzeria('Da Totò');
        $foreign = new Ingredient($other, 'Nduja');
        $this->em->persist($other);
        $this->em->flush();

        $crawler = $this->component()->call('addIngredientFilter', ['ingredientId' => $foreign->getId()])->render()->crawler();

        self::assertCount(0, $crawler->filter('[data-ingredient-chip]'));
        self::assertCount(3, $crawler->filter('[data-menu-pizza]'));
    }

    public function testScegliApreLaPaginaDellaPizzaColFiltro(): void
    {
        $component = $this->component();
        $crawler = $component->render()->crawler();
        self::assertCount(0, $crawler->filter('#eater-'.$this->rossi->getId().'-note'), 'La nota si inserisce nella pagina della pizza');
        self::assertSame(
            sprintf('/g/%s/menu/%d', $this->rossi->getToken(), $this->menu['Diavola']->getId()),
            $crawler->filter('[data-menu-pizza]')->eq(0)->filter('a:contains("Scegli")')->attr('href'),
        );

        $mozzarella = $this->ingredients['Mozzarella']->getId();
        $crawler = $component->call('addIngredientFilter', ['ingredientId' => $mozzarella])->render()->crawler();
        self::assertSame(
            sprintf('/g/%s/menu/%d?ingredienti%%5B0%%5D=%d', $this->rossi->getToken(), $this->menu['Diavola']->getId(), $mozzarella),
            $crawler->filter('[data-menu-pizza]')->eq(0)->filter('a:contains("Scegli")')->attr('href'),
        );
    }

    public function testLOrganizzatoreApreLaSuaPaginaDellaPizza(): void
    {
        $crawler = $this->createLiveComponent('PizzaOrder', ['eater' => $this->rossi, 'asOrganizer' => true])->render()->crawler();

        self::assertSame(
            sprintf('/s/%s/g/%s/menu/%d', $this->evening->getAdminToken(), $this->rossi->getToken(), $this->menu['Diavola']->getId()),
            $crawler->filter('[data-menu-pizza]')->eq(0)->filter('a:contains("Scegli")')->attr('href'),
        );
    }

    public function testFiltroLettoDallUrl(): void
    {
        $other = new Pizzeria('Da Totò');
        $foreign = new Ingredient($other, 'Nduja');
        $this->em->persist($other);
        $this->em->flush();

        $crawler = self::getClient()->request('GET', sprintf('/g/%s?ingredienti[]=%d&ingredienti[]=%d', $this->rossi->getToken(), $this->ingredients['Basilico']->getId(), $foreign->getId()));

        self::assertResponseIsSuccessful();
        self::assertSame(['Margherita'], $this->menuNames($crawler), 'Gli ingredienti di altre pizzerie si ignorano');
        self::assertSame(['Basilico'], $crawler->filter('[data-ingredient-chip-name]')->each(fn (Crawler $n) => $n->text()));
    }

    public function testNomeLiberoAncoraPossibile(): void
    {
        $this->component()->set('person', 'Anna')->set('pizzaName', 'Margherita baby')->call('add');

        $pizza = $this->em->getRepository(Pizza::class)->findOneBy(['eater' => $this->rossi]);
        self::assertSame('Margherita baby', $pizza->getPizzaName());
        self::assertNull($pizza->getPriceCents());
    }

    public function testSuggerimentiConINomiDelMenu(): void
    {
        $component = $this->component();
        $crawler = $component->render()->crawler();
        self::assertSame(['Diavola', 'Margherita', 'Marinara'], $crawler->filter('datalist[data-pizza-suggestions] option')->each(fn (Crawler $o) => $o->attr('value')));

        $crawler = $component->set('pizzaName', 'Magherita')->render()->crawler();
        self::assertStringContainsString('Esiste già «Margherita»', $crawler->filter('[data-similar-suggestion]')->text());
    }

    public function testLOrganizzatoreRiceveIlPrezzoDelMenuComeSuggerimento(): void
    {
        $crawler = $this->createLiveComponent('PizzaOrder', ['eater' => $this->rossi, 'asOrganizer' => true])->render()->crawler();

        $prices = json_decode((string) $crawler->filter('[data-pizza-price-prices-value]')->attr('data-pizza-price-prices-value'), true);
        self::assertSame(['diavola' => '8,00', 'margherita' => '7,00'], $prices);
    }

    private function component(): TestLiveComponent
    {
        return $this->createLiveComponent('PizzaOrder', ['eater' => $this->rossi]);
    }

    /** @return list<string> */
    private function options(Crawler $crawler): array
    {
        return $crawler->filter('[data-ingredient-option]')->each(fn (Crawler $n) => $n->text());
    }

    /** @return list<string> */
    private function pizzaOptions(Crawler $crawler): array
    {
        return $crawler->filter('[data-menu-option-name]')->each(fn (Crawler $n) => $n->text());
    }

    /** @return list<string> */
    private function menuNames(Crawler $crawler): array
    {
        return $crawler->filter('[data-menu-pizza-name]')->each(fn (Crawler $n) => $n->text());
    }
}
