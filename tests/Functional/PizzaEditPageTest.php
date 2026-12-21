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
 * Pagina di modifica di una pizza: solo persona, nota e (per l'organizzatore) prezzo; da qui si elimina.
 */
final class PizzaEditPageTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private Evening $evening;
    private Eater $rossi;
    private Pizza $pizza;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $gino = new Pizzeria('Da Gino');
        $stagioni = new MenuPizza($gino, '4 Stagioni', 850);
        $stagioni->setIngredients([new Ingredient($gino, 'Olive'), new Ingredient($gino, 'Carciofi')]);
        $this->evening = new Evening('Serata', new \DateTimeImmutable('2026-10-19'), 'Org');
        $this->evening->setKnownPizzeria($gino);
        $this->rossi = new Eater($this->evening, 'Famiglia Rossi');
        $this->pizza = new Pizza($this->rossi, 'Anna', '4 Stagioni', 850, 'senza olive');
        $this->em->persist($gino);
        $this->em->persist($this->evening);
        $this->em->flush();
    }

    public function testMostraLaPizzaConPersonaENota(): void
    {
        $crawler = $this->client->request('GET', $this->url());

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('h1', '4 Stagioni');
        self::assertSelectorTextContains('[data-pizza-price]', '8,50 €');
        self::assertSelectorTextContains('[data-pizza-ingredients]', 'Carciofi, Olive');
        self::assertSame('Anna', $crawler->filter('#pizza_edit_person')->attr('value'));
        self::assertSame('senza olive', $crawler->filter('#pizza_edit_note')->text());
        self::assertSelectorNotExists('#pizza_edit_price');
        self::assertSelectorNotExists('input[name*="pizzaName"]');
        self::assertSame('/g/'.$this->rossi->getToken(), $crawler->filter('a:contains("Torna all\'ordine")')->attr('href'));
        self::assertSelectorTextContains('main', 'Per cambiare pizza eliminala e scegline un\'altra dal menu.');
    }

    public function testSalvaPersonaENota(): void
    {
        $crawler = $this->client->request('GET', $this->url());
        $form = $crawler->selectButton('Salva')->form();
        $values = $form->getPhpValues();
        $values['pizza_edit']['person'] = 'Marta';
        $values['pizza_edit']['note'] = 'ben cotta';
        $values['pizza_edit']['price'] = '1,00';
        $values['pizza_edit']['pizzaName'] = 'Diavola';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseRedirects('/g/'.$this->rossi->getToken(), 303);
        $pizza = $this->reload();
        self::assertSame('Marta', $pizza->getPerson());
        self::assertSame('ben cotta', $pizza->getNote());
        self::assertSame('4 Stagioni', $pizza->getPizzaName());
        self::assertNull($pizza->getPriceCents(), 'Con una nuova nota il prezzo lo conferma l\'organizzatore; quello inviato dal gruppo si ignora');

        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Pizza modificata.');
    }

    public function testLOrganizzatoreCambiaIlPrezzo(): void
    {
        $base = sprintf('/s/%s/g/%s', $this->evening->getAdminToken(), $this->rossi->getToken());
        $crawler = $this->client->request('GET', $base.'/pizza/'.$this->pizza->getId());
        self::assertSame('8,50', $crawler->filter('#pizza_edit_price')->attr('value'));

        $this->client->submitForm('Salva', ['pizza_edit[price]' => '9,00']);

        self::assertResponseRedirects($base, 303);
        self::assertSame(900, $this->reload()->getPriceCents());
    }

    public function testNotaTroppoLunga(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Salva', ['pizza_edit[note]' => str_repeat('a', 201)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('main', 'La nota può avere al massimo 200 caratteri.');
        self::assertSame('senza olive', $this->reload()->getNote());
    }

    public function testElimina(): void
    {
        $this->client->request('GET', $this->url());
        $this->client->submitForm('Elimina pizza');

        self::assertResponseRedirects('/g/'.$this->rossi->getToken(), 303);
        self::assertNull($this->em->getRepository(Pizza::class)->find($this->pizza->getId()));
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Pizza eliminata.');
    }

    public function testEliminaSenzaTokenValidoRifiutata(): void
    {
        $this->client->request('POST', $this->url().'/elimina', ['_token' => 'sbagliato']);

        self::assertResponseStatusCodeSame(422);
        self::assertNotNull($this->em->getRepository(Pizza::class)->find($this->pizza->getId()));
    }

    public function testPizzaDiAltroGruppo404(): void
    {
        $bianchi = new Eater($this->evening, 'Famiglia Bianchi');
        $this->em->flush();

        $this->client->request('GET', sprintf('/g/%s/pizza/%d', $bianchi->getToken(), $this->pizza->getId()));

        self::assertResponseStatusCodeSame(404);
    }

    public function testOrdiniChiusiSolaLettura(): void
    {
        $crawler = $this->client->request('GET', $this->url());
        $form = $crawler->selectButton('Salva')->form();
        $this->evening->setStatus(EveningStatus::OrdersClosed);
        $this->em->flush();

        $this->client->request('GET', $this->url());
        self::assertSelectorTextContains('.alert-secondary', "Ordini chiusi dall'organizzatore.");
        self::assertSelectorNotExists('form');

        $this->client->request('POST', $form->getUri(), $form->getPhpValues());
        self::assertResponseStatusCodeSame(422);
    }

    private function url(): string
    {
        return sprintf('/g/%s/pizza/%d', $this->rossi->getToken(), $this->pizza->getId());
    }

    private function reload(): Pizza
    {
        $this->em->clear();

        return $this->em->find(Pizza::class, $this->pizza->getId());
    }
}
