<?php

namespace App\Tests\Functional;

use App\Entity\Eater;
use App\Entity\Evening;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * «I tuoi link»: le pagine del gruppo e della serata si fanno ricordare dal browser, la home li elenca.
 */
final class RecentLinksTest extends WebTestCase
{
    private KernelBrowser $client;
    private Evening $evening;
    private Eater $rossi;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $this->evening = new Evening('Pizza da Gino', new \DateTimeImmutable('2026-10-19'), 'Federico');
        $this->rossi = new Eater($this->evening, 'Famiglia Rossi');
        $em->persist($this->evening);
        $em->flush();
    }

    public function testLaPaginaDelGruppoSiFaRicordare(): void
    {
        $crawler = $this->client->request('GET', '/g/'.$this->rossi->getToken());

        self::assertSame([
            'kind' => 'gruppo',
            'name' => 'Famiglia Rossi',
            'evening' => 'Pizza da Gino',
            'date' => '2026-10-19',
            'path' => '/g/'.$this->rossi->getToken(),
        ], $this->values($crawler));
    }

    public function testLaPaginaDellaSerataSiFaRicordare(): void
    {
        $crawler = $this->client->request('GET', '/s/'.$this->evening->getAdminToken());

        self::assertSame([
            'kind' => 'serata',
            'name' => 'Pizza da Gino',
            'evening' => 'Pizza da Gino',
            'date' => '2026-10-19',
            'path' => '/s/'.$this->evening->getAdminToken(),
        ], $this->values($crawler));
    }

    public function testLaHomeHaLaSezioneNascostaFinchéVuota(): void
    {
        $crawler = $this->client->request('GET', '/');

        $section = $crawler->filter('[data-controller~="recent-links"]');
        self::assertCount(1, $section);
        self::assertNotNull($section->attr('hidden'));
        self::assertStringContainsString('I tuoi link', $section->text());
        self::assertStringContainsString('salvati solo su questo dispositivo', $section->text());
        self::assertCount(1, $section->filter('template'));
    }

    public function testHeadDistingueILinkValidiDaQuelliInesistenti(): void
    {
        $this->client->request('HEAD', '/g/'.$this->rossi->getToken());
        self::assertResponseIsSuccessful();

        $this->client->request('HEAD', '/g/0000000000');
        self::assertResponseStatusCodeSame(404);
    }

    /** @return array<string, string> */
    private function values(Crawler $crawler): array
    {
        $node = $crawler->filter('[data-controller~="remember-link"]');
        self::assertCount(1, $node);
        $values = [];
        foreach (['kind', 'name', 'evening', 'date', 'path'] as $key) {
            $values[$key] = (string) $node->attr('data-remember-link-'.$key.'-value');
        }

        return $values;
    }
}
