<?php

namespace App\Tests\Functional;

use App\Entity\Eater;
use App\Entity\Evening;
use App\Entity\Ingredient;
use App\Entity\MenuPizza;
use App\Entity\Pizza;
use App\Entity\Pizzeria;
use App\Enum\EveningStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Pagina della pizza scelta dal menu: nome, ingredienti, prezzo, persona e note.
 */
final class MenuPizzaPageTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Evening $evening;
    private Eater $rossi;
    private Pizzeria $gino;
    private Ingredient $mozzarella;
    private MenuPizza $diavola;
    private MenuPizza $marinara;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->gino = new Pizzeria('Da Gino');
        $pomodoro = new Ingredient($this->gino, 'Pomodoro');
        $this->mozzarella = new Ingredient($this->gino, 'Mozzarella');
        $salamino = new Ingredient($this->gino, 'Salamino piccante');
        $this->diavola = new MenuPizza($this->gino, 'Diavola', 800);
        $this->diavola->setIngredients([$pomodoro, $this->mozzarella, $salamino]);
        $this->marinara = new MenuPizza($this->gino, 'Marinara', null);
        $this->marinara->setIngredients([$pomodoro]);
        $this->evening = new Evening('Serata', new \DateTimeImmutable('2026-10-19'), 'Org');
        $this->evening->setKnownPizzeria($this->gino);
        $this->rossi = new Eater($this->evening, 'Famiglia Rossi');
        new Pizza($this->rossi, 'Anna', 'Margherita', 700);
        new Pizza($this->rossi, 'Luca', 'Margherita', 700);
        $this->em->persist($this->gino);
        $this->em->persist($this->evening);
        $this->em->flush();
    }

    public function testMostraPizzaIngredientiPrezzoEPersona(): void
    {
        $crawler = $this->client->request('GET', $this->url($this->diavola).'?ingredienti[]='.$this->mozzarella->getId());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', 'Diavola');
        self::assertSame(['Mozzarella', 'Pomodoro', 'Salamino piccante'], $crawler->filter('[data-menu-pizza-ingredients] li')->each(fn ($n) => $n->text()));
        self::assertSelectorTextContains('[data-menu-pizza-price]', '8,00 €');
        self::assertNull($crawler->filter('#menu_pizza_order_person')->attr('value'), 'Nessun nome precompilato: si sceglie tra le persone del gruppo');
        self::assertSame(['Anna', 'Luca'], $crawler->filter('[data-person-choices] button')->each(fn ($b) => $b->attr('data-fill-value-param')));
        self::assertSelectorExists('textarea#menu_pizza_order_note[maxlength="200"]');
        self::assertSelectorTextContains('button[type="submit"]', 'Aggiungi pizza · 8,00 €');
        self::assertSelectorNotExists('#menu_pizza_order_price');
        self::assertSame('/g/'.$this->rossi->getToken().'?ingredienti%5B0%5D='.$this->mozzarella->getId(), $crawler->filter('a:contains("Torna al menu")')->attr('href'));
    }

    public function testConLaNotaIlPrezzoLoConfermaLOrganizzatore(): void
    {
        $crawler = $this->client->request('GET', $this->url($this->diavola));

        $hint = $crawler->filter('[data-note-price-target="hint"]');
        self::assertSame("Il prezzo sarà confermato dall'organizzatore.", $hint->text());
        self::assertStringContainsString('d-none', (string) $hint->attr('class'), 'Nascosto finché la nota è vuota');
        $submit = $crawler->filter('button[type="submit"]');
        self::assertSame('Aggiungi pizza', $submit->attr('data-note-price-plain-label'));
        self::assertSame('Aggiungi pizza · 8,00 €', $submit->attr('data-note-price-priced-label'));
    }

    public function testLOrganizzatoreAggiungeUnaPizzaConNotaSenzaPrezzo(): void
    {
        $url = sprintf('/s/%s/g/%s/menu/%d', $this->evening->getAdminToken(), $this->rossi->getToken(), $this->diavola->getId());
        $crawler = $this->client->request('GET', $url);
        self::assertSelectorExists('#menu_pizza_order_price[data-note-price-target="price"]');
        self::assertCount(0, $crawler->filter('[data-note-price-target="hint"]'));

        $this->client->submitForm('menu_pizza_order[submit]', ['menu_pizza_order[person]' => 'Marta', 'menu_pizza_order[note]' => 'ben cotta', 'menu_pizza_order[price]' => '']);

        $pizza = $this->em->getRepository(Pizza::class)->findOneBy(['eater' => $this->rossi, 'pizzaName' => 'Diavola']);
        self::assertNull($pizza->getPriceCents());
    }

    public function testPrezzoNonDisponibile(): void
    {
        $this->client->request('GET', $this->url($this->marinara));

        self::assertSelectorTextContains('[data-menu-pizza-price]', 'ND');
    }

    public function testAggiungeLaPizzaConNotaETornaAlMenuColFiltro(): void
    {
        $this->client->request('GET', $this->url($this->diavola).'?ingredienti[]='.$this->mozzarella->getId());
        $this->client->submitForm('menu_pizza_order[submit]', [
            'menu_pizza_order[person]' => ' Marta ',
            'menu_pizza_order[note]' => 'ben cotta',
        ]);

        self::assertResponseRedirects('/g/'.$this->rossi->getToken().'?ingredienti%5B0%5D='.$this->mozzarella->getId(), 303);
        $pizza = $this->em->getRepository(Pizza::class)->findOneBy(['eater' => $this->rossi, 'pizzaName' => 'Diavola']);
        self::assertSame('Marta', $pizza->getPerson());
        self::assertSame('ben cotta', $pizza->getNote());
        self::assertNull($pizza->getPriceCents(), 'Con la nota il prezzo lo conferma l\'organizzatore');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Diavola aggiunta per Marta.');
    }

    public function testIlPrezzoInviatoDalGruppoEIgnorato(): void
    {
        $crawler = $this->client->request('GET', $this->url($this->diavola));
        $form = $crawler->filter('form[name="menu_pizza_order"]')->form();
        $values = $form->getPhpValues();
        $values['menu_pizza_order']['person'] = 'Anna';
        $values['menu_pizza_order']['price'] = '1,00';
        $this->client->request('POST', $form->getUri(), $values);

        $pizza = $this->em->getRepository(Pizza::class)->findOneBy(['eater' => $this->rossi, 'pizzaName' => 'Diavola']);
        self::assertSame(800, $pizza?->getPriceCents());
    }

    public function testNotaTroppoLunga(): void
    {
        $this->client->request('GET', $this->url($this->diavola));
        $this->client->submitForm('menu_pizza_order[submit]', ['menu_pizza_order[person]' => 'Anna', 'menu_pizza_order[note]' => str_repeat('a', 201)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'La nota può avere al massimo 200 caratteri.');
        self::assertNull($this->em->getRepository(Pizza::class)->findOneBy(['pizzaName' => 'Diavola']));
    }

    public function testPersonaObbligatoria(): void
    {
        $this->client->request('GET', $this->url($this->diavola));
        $this->client->submitForm('menu_pizza_order[submit]', ['menu_pizza_order[person]' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->getRepository(Pizza::class)->findOneBy(['pizzaName' => 'Diavola']));
    }

    public function testLOrganizzatoreInserisceIlPrezzo(): void
    {
        $url = sprintf('/s/%s/g/%s/menu/%d', $this->evening->getAdminToken(), $this->rossi->getToken(), $this->diavola->getId());
        $crawler = $this->client->request('GET', $url);
        self::assertSame('8,00', $crawler->filter('#menu_pizza_order_price')->attr('value'));
        self::assertSame(sprintf('/s/%s/g/%s', $this->evening->getAdminToken(), $this->rossi->getToken()), $crawler->filter('a:contains("Torna al menu")')->attr('href'));

        $this->client->submitForm('menu_pizza_order[submit]', ['menu_pizza_order[person]' => 'Marta', 'menu_pizza_order[price]' => '9,50']);

        self::assertResponseRedirects(sprintf('/s/%s/g/%s', $this->evening->getAdminToken(), $this->rossi->getToken()), 303);
        $pizza = $this->em->getRepository(Pizza::class)->findOneBy(['eater' => $this->rossi, 'pizzaName' => 'Diavola']);
        self::assertSame(950, $pizza->getPriceCents());
    }

    public function testPizzaDiAltraPizzeria404(): void
    {
        $other = new Pizzeria('Da Totò');
        $foreign = new MenuPizza($other, 'Calabrese', 900);
        $this->em->persist($other);
        $this->em->flush();

        $this->client->request('GET', $this->url($foreign));

        self::assertResponseStatusCodeSame(404);
    }

    public function testSerataSenzaPizzeriaNota404(): void
    {
        $evening = new Evening('Altra', new \DateTimeImmutable('2026-10-19'), 'Org', 'Bella Napoli');
        $eater = new Eater($evening, 'Famiglia Bianchi');
        $this->em->persist($evening);
        $this->em->flush();

        $this->client->request('GET', sprintf('/g/%s/menu/%d', $eater->getToken(), $this->diavola->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testGruppoDiAltraSerataPerLOrganizzatore404(): void
    {
        $other = new Evening('Altra', new \DateTimeImmutable('2026-10-19'), 'Org');
        $this->em->persist($other);
        $this->em->flush();

        $this->client->request('GET', sprintf('/s/%s/g/%s/menu/%d', $other->getAdminToken(), $this->rossi->getToken(), $this->diavola->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testOrdiniChiusiNessunForm(): void
    {
        $crawler = $this->client->request('GET', $this->url($this->diavola));
        $form = $crawler->filter('form[name="menu_pizza_order"]')->form();
        $this->evening->setStatus(EveningStatus::OrdersClosed);
        $this->em->flush();

        $this->client->request('GET', $this->url($this->diavola));
        self::assertSelectorTextContains('h1', 'Diavola');
        self::assertSelectorTextContains('.alert-secondary', "Ordini chiusi dall'organizzatore.");
        self::assertSelectorNotExists('form');

        $this->client->request('POST', $form->getUri(), $form->getPhpValues());
        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->getRepository(Pizza::class)->findOneBy(['pizzaName' => 'Diavola']));
    }

    private function url(MenuPizza $pizza): string
    {
        return sprintf('/g/%s/menu/%d', $this->rossi->getToken(), $pizza->getId());
    }
}
