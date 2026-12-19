<?php

namespace App\Twig\Components;

use App\Entity\Evening;
use App\Entity\Pizza;
use App\Evening\Exception\EveningRuleException;
use App\Evening\PizzaOrdering;
use App\Repository\PizzaRepository;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveListener;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreDehydrate;
use Symfony\UX\LiveComponent\ComponentToolsTrait;
use Symfony\UX\LiveComponent\DefaultActionTrait;

/**
 * Pizze senza prezzo (pagina admin): l'organizzatore inserisce il prezzo una volta per nome di pizza;
 * le pizze con nota, che hanno un prezzo a sé, una per una.
 * Finché ne restano, il conto non si può inserire.
 */
#[AsLiveComponent]
final class MissingPrices
{
    use ComponentToolsTrait;
    use DefaultActionTrait;

    #[LiveProp]
    public Evening $evening;

    /** @var array<string, string> chiave del nome (vedi key()) => prezzo digitato */
    #[LiveProp(writable: true)]
    public array $prices = [];

    public ?string $error = null;
    public ?string $notice = null;

    public function __construct(
        private readonly PizzaOrdering $ordering,
        private readonly PizzaRepository $pizzas,
    ) {
    }

    #[LiveAction]
    public function apply(#[LiveArg] string $normalizedName): void
    {
        $key = self::key($normalizedName);
        try {
            $updated = $this->ordering->setMissingPrices($this->evening, $normalizedName, $this->prices[$key] ?? '');
            unset($this->prices[$key]);
            $this->notice = sprintf('Prezzo applicato a %d %s.', $updated, 1 === $updated ? 'pizza' : 'pizze');
            $this->emit('pricesUpdated');
        } catch (EveningRuleException $e) {
            $this->error = $e->getMessage();
        }
    }

    #[LiveAction]
    public function applyOne(#[LiveArg] int $pizzaId): void
    {
        $key = self::noteKey($pizzaId);
        try {
            $this->ordering->setPizzaPrice($this->evening, $pizzaId, $this->prices[$key] ?? '');
            unset($this->prices[$key]);
            $this->notice = 'Prezzo applicato a 1 pizza.';
            $this->emit('pricesUpdated');
        } catch (EveningRuleException $e) {
            $this->error = $e->getMessage();
        }
    }

    /** Pizze unite dall'organizzatore: i nomi senza prezzo cambiano subito. */
    #[LiveListener('pizzasMerged')]
    public function refresh(): void
    {
    }

    /**
     * Il live controller accetta solo modelli già presenti nelle props: ogni riga deve avere la sua chiave in $prices,
     * altrimenti il prezzo digitato non viene inviato. Si conservano i valori digitati delle righe ancora presenti.
     */
    #[PreDehydrate]
    public function initPrices(): void
    {
        $prices = [];
        foreach ($this->getMissing() as $row) {
            $key = self::key($row['normalizedName']);
            $prices[$key] = $this->prices[$key] ?? '';
        }
        foreach ($this->getMissingNoted() as $pizza) {
            $key = self::noteKey((int) $pizza->getId());
            $prices[$key] = $this->prices[$key] ?? '';
        }
        $this->prices = $prices;
    }

    /** @return list<array{name: string, normalizedName: string, quantity: int}> */
    public function getMissing(): array
    {
        return $this->pizzas->missingPricesForEvening($this->evening);
    }

    /** @return list<Pizza> */
    public function getMissingNoted(): array
    {
        return $this->pizzas->missingNotedPizzasForEvening($this->evening);
    }

    public static function noteKey(int $pizzaId): string
    {
        return 'n'.$pizzaId;
    }

    /** Chiave sicura per il modello (il nome normalizzato può contenere spazi e punti). */
    public static function key(string $normalizedName): string
    {
        return 'p'.hash('xxh3', $normalizedName);
    }
}
