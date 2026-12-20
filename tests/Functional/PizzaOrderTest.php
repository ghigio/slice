<?php

namespace App\Tests\Functional;

use App\Entity\Eater;
use App\Entity\Evening;
use App\Entity\Pizza;
use App\Enum\EveningStatus;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\UX\LiveComponent\Test\InteractsWithLiveComponents;
use Symfony\UX\LiveComponent\Test\TestLiveComponent;

final class PizzaOrderTest extends WebTestCase
{
    use InteractsWithLiveComponents;

    private EntityManagerInterface $em;
    private Evening $evening;
    private Eater $rossi;
    private Eater $bianchi;

    protected function setUp(): void
    {
        self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $this->evening = new Evening('Pizza da Gino', new \DateTimeImmutable('2026-10-19'), 'Federico');
        $this->rossi = new Eater($this->evening, 'Famiglia Rossi');
        $this->bianchi = new Eater($this->evening, 'Famiglia Bianchi');
        $this->em->persist($this->evening);
        $this->em->flush();
    }

    public function testRiepilogoOrdinatoPerPersonaConTotaleEPolling(): void
    {
        $this->pizza($this->rossi, 'Luca', 'Diavola', 800);
        $this->pizza($this->rossi, 'Anna', 'Margherita', 700);
        $this->pizza($this->rossi, 'Anna', 'Marinara', 650);

        $crawler = $this->component(asOrganizer: true)->render()->crawler();

        self::assertSame(['Anna · Margherita', 'Anna · Marinara', 'Luca · Diavola'], $this->labels($crawler));
        self::assertSame('3 pizze', $crawler->filter('[data-order-count]')->text());
        self::assertStringContainsString('21,50 €', $crawler->filter('[data-eater-total]')->text());
        self::assertStringContainsString('15000', (string) $crawler->filter('[data-poll]')->attr('data-poll'));
    }

    public function testIlGruppoVedeIPrezziEIlTotaleSoloSeCompleti(): void
    {
        $this->pizza($this->rossi, 'Anna', 'Margherita', 700);
        $this->pizza($this->rossi, 'Anna', 'Diavola', null);
        $this->pizza($this->rossi, 'Luca', 'Marinara', 650);

        $crawler = $this->component()->render()->crawler();

        self::assertCount(0, $crawler->filter('input[data-model$="price"], input[data-model$="Price"]'));
        self::assertCount(0, $crawler->filter('[data-pizza-price-prices-value]'));
        self::assertSame(['7,00 €', 'ND', '6,50 €'], $crawler->filter('[data-order-line] [data-pizza-price]')->each(fn (Crawler $n) => $n->text()));
        self::assertStringContainsString('Totale disponibile quando tutte le pizze hanno un prezzo.', $crawler->filter('[data-eater-total]')->text());

        $this->em->getRepository(Pizza::class)->findOneBy(['pizzaName' => 'Diavola'])->setPriceCents(800);
        $this->em->flush();
        $crawler = $this->component()->render()->crawler();
        self::assertStringContainsString('21,50 €', $crawler->filter('[data-eater-total]')->text());
    }

    public function testOgniRigaApreLaPaginaDiModifica(): void
    {
        $pizza = new Pizza($this->rossi, 'Anna', 'Margherita', 700, 'ben cotta');
        $this->em->persist($pizza);
        $this->em->flush();

        $crawler = $this->component()->render()->crawler();
        $line = $crawler->filter('[data-order-line]');
        self::assertSame(sprintf('/g/%s/pizza/%d', $this->rossi->getToken(), $pizza->getId()), $line->attr('href'));
        self::assertSame('Modifica Anna · Margherita', $line->attr('aria-label'));
        self::assertSame('ben cotta', $line->filter('[data-pizza-note]')->text());
        self::assertCount(0, $crawler->filter('button:contains("Elimina"), button:contains("Modifica")'), 'Si modifica ed elimina dalla pagina della pizza');
        self::assertCount(0, $crawler->filter('#eater-'.$this->rossi->getId().'-note'), 'Nel form principale niente note');
    }

    public function testAggiungeUnaPizzaEMantieneLaPersona(): void
    {
        $component = $this->component();
        $component->set('person', 'Anna')->set('pizzaName', ' margherita ')->call('add');
        $crawler = $component->render()->crawler();

        self::assertSame(['Anna · margherita'], $this->labels($crawler));
        self::assertSame('Anna', $component->component()->person);
        self::assertSame('', $component->component()->pizzaName);
        self::assertCount(1, $this->em->getRepository(Pizza::class)->findBy(['eater' => $this->rossi]));
    }

    public function testErroreDiValidazioneMantieneIDati(): void
    {
        $component = $this->component(asOrganizer: true);
        $crawler = $component->set('person', 'Anna')->set('pizzaName', 'Margherita')->set('price', 'tanto')->call('add')->render()->crawler();

        self::assertStringContainsString('Inserisci un prezzo valido, per esempio 7,50.', $crawler->filter('.alert-danger')->text());
        self::assertSame('Margherita', $component->component()->pizzaName);
        self::assertSame('tanto', $component->component()->price);
    }

    public function testOrdiniChiusiInSolaLetturaPerIlGruppo(): void
    {
        $this->pizza($this->rossi, 'Anna', 'Margherita', 700);
        $this->evening->setStatus(EveningStatus::OrdersClosed);
        $this->em->flush();

        $crawler = $this->component()->render()->crawler();

        self::assertStringContainsString("Ordini chiusi dall'organizzatore", $crawler->text());
        self::assertCount(0, $crawler->filter('input'));
        self::assertCount(0, $crawler->filter('button'));
        self::assertSame(['Anna · Margherita'], $this->labels($crawler));
        self::assertCount(0, $crawler->filter('a[data-order-line]'), 'Con ordini chiusi le righe non portano alla modifica');
    }

    public function testOrganizzatoreModificaAncheAOrdiniChiusi(): void
    {
        $this->evening->setStatus(EveningStatus::OrdersClosed);
        $this->em->flush();

        $component = $this->component(asOrganizer: true);
        $crawler = $component->set('person', 'Anna')->set('pizzaName', 'Margherita')->set('price', '7')->call('add')->render()->crawler();

        self::assertStringNotContainsString("Ordini chiusi dall'organizzatore", $crawler->text());
        self::assertSame(['Anna · Margherita'], $this->labels($crawler));
        self::assertSame(
            sprintf('/s/%s/g/%s/pizza/%d', $this->evening->getAdminToken(), $this->rossi->getToken(), $this->em->getRepository(Pizza::class)->findOneBy(['eater' => $this->rossi])->getId()),
            $crawler->filter('[data-order-line]')->attr('href'),
        );
    }

    public function testLOrganizzatoreVedePrezzoDaDefinire(): void
    {
        $this->pizza($this->rossi, 'Anna', 'Margherita', 700);
        $this->pizza($this->rossi, 'Luca', 'Diavola', null);

        $crawler = $this->component(asOrganizer: true)->render()->crawler();

        self::assertSame(['7,00 €', 'Prezzo da definire'], $crawler->filter('[data-order-line] [data-pizza-price]')->each(fn (Crawler $n) => $n->text()));
        self::assertStringContainsString('7,00 €', $crawler->filter('[data-eater-total]')->text());
        self::assertStringContainsString('Più 1 pizza senza prezzo', $crawler->filter('[data-eater-total]')->text());
    }

    public function testSuggerimentiSenzaDatiDegliAltriGruppi(): void
    {
        $this->pizza($this->rossi, 'Anna', 'Margherita', 700);
        $this->pizza($this->bianchi, 'Marta', 'Capricciosa', 900);

        $crawler = $this->component()->render()->crawler();

        $pizzaOptions = $crawler->filter('datalist[data-pizza-suggestions] option')->each(fn (Crawler $o) => $o->attr('value'));
        self::assertSame(['Capricciosa', 'Margherita'], $pizzaOptions);
        $personOptions = $crawler->filter('datalist[data-person-suggestions] option')->each(fn (Crawler $o) => $o->attr('value'));
        self::assertSame(['Anna'], $personOptions);

        self::assertStringNotContainsString('Marta', $crawler->html());
        self::assertStringNotContainsString('Famiglia Bianchi', $crawler->html());
    }

    public function testLOrganizzatoreRiceveIlPrezzoSuggerito(): void
    {
        $this->pizza($this->rossi, 'Anna', 'Margherita', 700);
        $this->pizza($this->bianchi, 'Marta', 'Capricciosa', 900);

        $crawler = $this->component(asOrganizer: true)->render()->crawler();

        $prices = json_decode((string) $crawler->filter('[data-pizza-price-prices-value]')->attr('data-pizza-price-prices-value'), true);
        self::assertSame(['capricciosa' => '9,00', 'margherita' => '7,00'], $prices);
    }


    public function testSuggerisceUnaPizzaSimileGiaInserita(): void
    {
        $this->pizza($this->bianchi, 'Marta', 'Salamino', null);
        $component = $this->component();

        $crawler = $component->render()->crawler();
        self::assertStringContainsString('debounce', (string) $crawler->filter('#eater-'.$this->rossi->getId().'-pizza')->attr('data-model'));
        self::assertCount(0, $crawler->filter('[data-similar-suggestion]'));

        $crawler = $component->set('pizzaName', 'salamino piccante')->render()->crawler();
        self::assertStringContainsString('Esiste già «Salamino»', $crawler->filter('[data-similar-suggestion]')->text());

        $component->call('useSuggestion', ['field' => 'pizzaName']);
        self::assertSame('Salamino', $component->component()->pizzaName);

        $component->set('person', 'Anna')->call('add');
        self::assertSame('Salamino', $this->em->getRepository(Pizza::class)->findOneBy(['eater' => $this->rossi])->getPizzaName());
    }


    private function component(bool $asOrganizer = false): TestLiveComponent
    {
        return $this->createLiveComponent('PizzaOrder', ['eater' => $this->rossi, 'asOrganizer' => $asOrganizer]);
    }

    private function pizza(Eater $eater, string $person, string $name, ?int $cents): Pizza
    {
        $pizza = new Pizza($eater, $person, $name, $cents);
        $this->em->persist($pizza);
        $this->em->flush();

        return $pizza;
    }

    /** @return list<string> */
    private function labels(Crawler $crawler): array
    {
        return $crawler->filter('[data-order-line] [data-line-label]')->each(fn (Crawler $n) => $n->text());
    }
}
