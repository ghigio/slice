<?php

namespace App\Tests\Functional;

use App\Entity\Ingredient;
use App\Entity\MenuPizza;
use App\Entity\Pizzeria;
use App\Security\AdminUserProvider;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class PizzeriaMenuImportTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $em;
    private int $ginoId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->em = self::getContainer()->get(EntityManagerInterface::class);
        $gino = new Pizzeria('Da Gino');
        $old = new Ingredient($gino, 'Ananas');
        (new MenuPizza($gino, 'Hawaii', 900))->setIngredients([$old]);
        $this->em->persist($gino);
        $this->em->flush();
        $this->ginoId = $gino->getId();
    }

    public function testImportSostituisceMenuEIngredienti(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', $this->pageUrl());
        $button = $crawler->filter('form[action$="/import"] button[type="submit"]');
        self::assertStringContainsString('Verranno eliminati 1 pizza e 1 ingrediente', (string) $button->attr('data-confirm-message-param'));

        $form = $button->form(['separatore' => 'punto-e-virgola']);
        $form['menu']->upload($this->csvPath("nome;prezzo;ingredienti\nDiavola;7,50;pomodoro|mozzarella|salame piccante\nMargherita;;pomodoro|mozzarella\n"));
        $this->client->submit($form);

        self::assertResponseRedirects($this->pageUrl());
        $crawler = $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-success', 'Menu importato: 2 pizze, 3 ingredienti.');
        self::assertSame(['Diavola', 'Margherita'], $crawler->filter('[data-menu-pizza-name]')->each(fn (Crawler $n) => $n->text()));
        self::assertSame(['mozzarella', 'pomodoro', 'salame piccante'], $crawler->filter('[data-ingredient-name]')->each(fn (Crawler $n) => $n->text()));
        self::assertStringContainsString('7,50 €', $crawler->filter('[data-menu-pizza]')->first()->text());
    }

    public function testErroriMostratiEMenuIntatto(): void
    {
        $this->loginAsAdmin();
        $crawler = $this->client->request('GET', $this->pageUrl());
        $form = $crawler->filter('form[action$="/import"] button[type="submit"]')->form();
        $form['menu']->upload($this->csvPath("nome;prezzo;ingredienti\nDiavola;tanto;pomodoro\n"));
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Riga 2: Inserisci un prezzo valido, per esempio 7,50.', $crawler->filter('.alert-danger')->text());
        self::assertSame(['Hawaii'], $crawler->filter('[data-menu-pizza-name]')->each(fn (Crawler $n) => $n->text()));
    }

    public function testTokenCsrfNonValidoRifiutato(): void
    {
        $this->loginAsAdmin();
        $this->client->request('POST', $this->pageUrl().'/import', ['_token' => 'falso', 'separatore' => 'punto-e-virgola'], ['menu' => $this->csvFile("nome;prezzo;ingredienti\nDiavola;7;\n")]);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.alert-danger', 'Sessione scaduta: ricarica la pagina e riprova.');
        self::assertSame(1, $this->em->getRepository(MenuPizza::class)->count([]));
    }

    public function testSenzaLoginRimandaAlLogin(): void
    {
        $this->client->request('POST', $this->pageUrl().'/import', ['separatore' => 'punto-e-virgola'], ['menu' => $this->csvFile("nome;prezzo;ingredienti\nDiavola;7;\n")]);

        self::assertResponseRedirects('http://localhost/gestione/login');
        self::assertSame(1, $this->em->getRepository(MenuPizza::class)->count([]));
    }

    private function pageUrl(): string
    {
        return '/gestione/pizzerie/'.$this->ginoId;
    }

    private function csvFile(string $content): UploadedFile
    {
        return new UploadedFile($this->csvPath($content), 'menu.csv', 'text/csv', null, true);
    }

    private function csvPath(string $content): string
    {
        $path = sys_get_temp_dir().'/menu-'.bin2hex(random_bytes(4)).'.csv';
        file_put_contents($path, $content);

        return $path;
    }

    private function loginAsAdmin(): void
    {
        $this->client->loginUser(self::getContainer()->get(AdminUserProvider::class)->loadUserByIdentifier('gestore'), 'gestione');
    }
}
