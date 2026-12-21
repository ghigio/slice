<?php

namespace App\Evening;

use App\Discount\DiscountCalculator;
use App\Discount\Exception\NegativeDiscountedPriceException;
use App\Entity\Eater;
use App\Entity\Evening;
use App\Entity\Pizza;
use App\Enum\EveningStatus;
use App\Evening\Exception\EveningRuleException;
use App\Money\InvalidPriceException;
use App\Money\MoneyFormatter;
use App\Money\PriceParser;
use App\Text\NameNormalizer;
use App\Text\PreferredForm;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Inserimento, modifica ed eliminazione delle pizze di un gruppo, con le regole di stato verificate lato server.
 * Il prezzo è facoltativo finché non si inserisce il conto e lo inserisce solo l'organizzatore: le pizze dei gruppi
 * prendono l'ultimo prezzo noto per quel nome nella serata, i prezzi mancanti li completa l'organizzatore.
 * Il gruppo può modificare solo con ordini aperti; l'organizzatore in ogni stato tranne «Archiviata».
 * Una pizza con nota ha un prezzo a sé: parte dal prezzo del menu (o dall'ultimo della stessa pizza senza nota),
 * lo cambia solo l'organizzatore e non diventa l'ultimo prezzo noto per le altre.
 */
final class PizzaOrdering
{
    public const int MAX_PIZZAS_PER_EVENING = 300;
    private const int MAX_PERSON_LENGTH = 60;
    private const int MAX_PIZZA_NAME_LENGTH = 80;
    private const int MAX_NOTE_LENGTH = 200;

    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function addPizza(Eater $eater, string $person, string $pizzaName, string $price, bool $asOrganizer, string $note = ''): Pizza
    {
        $evening = $eater->getEvening();
        $this->assertCanEdit($evening, $asOrganizer);
        [$person, $pizzaName, $priceCents] = $this->validate($evening, $person, $pizzaName, $asOrganizer ? $price : null);
        $note = $this->validNote($note);
        // Una pizza con nota del gruppo resta senza prezzo: lo conferma l'organizzatore.
        $priceCents ??= $asOrganizer || null !== $note ? null : $this->knownPriceFor($evening, NameNormalizer::normalize($pizzaName));
        if ($this->countPizzas($evening) >= self::MAX_PIZZAS_PER_EVENING) {
            throw new EveningRuleException(sprintf('La serata ha raggiunto il limite di %d pizze.', self::MAX_PIZZAS_PER_EVENING));
        }
        $this->assertBillStillComputable($evening, fn (array $prices) => $prices + ['new' => $priceCents], ['new' => [$pizzaName, $person, $eater->getName()]]);

        $pizza = new Pizza($eater, $person, $pizzaName, $priceCents, $note);
        $this->em->persist($pizza);
        $this->em->flush();

        return $pizza;
    }

    /** @param ?string $note null lascia la nota com'è */
    /** Cambia persona, nota e (solo l'organizzatore) prezzo; la pizza non cambia: per cambiarla la si elimina. */
    public function updatePizza(Eater $eater, int $pizzaId, string $person, string $price, bool $asOrganizer, ?string $note = null): void
    {
        $this->assertCanEdit($eater->getEvening(), $asOrganizer);
        $pizza = $this->pizza($eater, $pizzaId);
        [$person, , $priceCents] = $this->validate($eater->getEvening(), $person, $pizza->getPizzaName(), $asOrganizer ? $price : null);
        $note = null === $note ? $pizza->getNote() : $this->validNote($note);
        if (!$asOrganizer) {
            // Cambiando solo la persona il prezzo resta. Con una nota nuova il prezzo lo conferma l'organizzatore;
            // togliendo la nota torna il prezzo di default.
            $priceCents = match (true) {
                $note === $pizza->getNote() => $pizza->getPriceCents(),
                null !== $note => null,
                default => $this->knownPriceFor($eater->getEvening(), $pizza->getNormalizedName()),
            };
        }
        $key = spl_object_id($pizza);
        $this->assertBillStillComputable($eater->getEvening(), fn (array $prices) => array_replace($prices, [$key => $priceCents]), [$key => [$pizza->getPizzaName(), $person, $eater->getName()]]);

        $pizza->setPerson($person);
        $pizza->setPriceCents($priceCents);
        $pizza->setNote($note);
        $this->em->flush();
    }

    public function deletePizza(Eater $eater, int $pizzaId, bool $asOrganizer): void
    {
        $this->assertCanEdit($eater->getEvening(), $asOrganizer);
        $pizza = $this->pizza($eater, $pizzaId);
        $key = spl_object_id($pizza);
        $this->assertBillStillComputable($eater->getEvening(), fn (array $prices) => array_diff_key($prices, [$key => true]), []);

        $eater->removePizza($pizza);
        $this->em->remove($pizza);
        $this->em->flush();
    }

    /**
     * L'organizzatore completa i prezzi mancanti: il prezzo vale per tutte le pizze senza prezzo e senza nota con quel nome.
     *
     * @return int numero di pizze aggiornate
     */
    public function setMissingPrices(Evening $evening, string $normalizedName, string $price): int
    {
        $this->assertCanEdit($evening, true);
        $priceCents = $this->requiredPrice($price);

        $updated = 0;
        foreach ($evening->getEaters() as $eater) {
            foreach ($eater->getPizzas() as $pizza) {
                if (!$pizza->hasPrice() && !$pizza->hasNote() && $pizza->getNormalizedName() === $normalizedName) {
                    $pizza->setPriceCents($priceCents);
                    ++$updated;
                }
            }
        }
        $this->em->flush();

        return $updated;
    }

    /** L'organizzatore completa il prezzo di una singola pizza (le pizze con nota hanno un prezzo a sé). */
    public function setPizzaPrice(Evening $evening, int $pizzaId, string $price): void
    {
        $this->assertCanEdit($evening, true);
        $priceCents = $this->requiredPrice($price);
        foreach ($evening->getEaters() as $eater) {
            foreach ($eater->getPizzas() as $pizza) {
                if ($pizza->getId() === $pizzaId) {
                    $pizza->setPriceCents($priceCents);
                    $this->em->flush();

                    return;
                }
            }
        }

        throw new EveningRuleException('Pizza non trovata.');
    }

    /**
     * L'organizzatore unisce due pizze (es. «Salamino piccante» in «Salamino»): le pizze unite prendono il nome mostrato
     * della destinazione e il suo ultimo prezzo noto; se la destinazione non ha prezzo mantengono il loro.
     * Le pizze con nota conservano nota e prezzo e non contano per il prezzo della destinazione.
     *
     * @return int numero di pizze unite
     */
    public function mergePizzas(Evening $evening, string $fromNormalizedName, string $intoNormalizedName): int
    {
        $this->assertCanEdit($evening, true);
        if ($fromNormalizedName === $intoNormalizedName) {
            throw new EveningRuleException('Scegli due pizze diverse.');
        }

        $from = [];
        $intoForms = [];
        $intoPrice = null;
        foreach ($this->em->getRepository(Pizza::class)->findForEvening($evening) as $pizza) {
            if ($pizza->getNormalizedName() === $fromNormalizedName) {
                $from[] = $pizza;
            } elseif ($pizza->getNormalizedName() === $intoNormalizedName) {
                $intoForms[] = $pizza->getPizzaName();
                $intoPrice = $pizza->hasNote() ? $intoPrice : $pizza->getPriceCents() ?? $intoPrice;
            }
        }
        if ([] === $from || [] === $intoForms) {
            throw new EveningRuleException('Pizza non trovata.');
        }

        $repriced = array_values(array_filter($from, fn (Pizza $p) => !$p->hasNote()));
        if (null !== $intoPrice) {
            $changed = array_fill_keys(array_map(spl_object_id(...), $repriced), $intoPrice);
            $this->assertBillStillComputable($evening, fn (array $prices) => array_replace($prices, $changed), []);
        }

        $intoName = PreferredForm::pick($intoForms);
        foreach ($from as $pizza) {
            $pizza->setPizzaName($intoName);
        }
        foreach ($repriced as $pizza) {
            $pizza->setPriceCents($intoPrice ?? $pizza->getPriceCents());
        }
        $this->em->flush();

        return \count($from);
    }

    public static function canEdit(Evening $evening, bool $asOrganizer): bool
    {
        return $asOrganizer ? $evening->canManageEaters() : EveningStatus::OrdersOpen === $evening->getStatus();
    }

    private function assertCanEdit(Evening $evening, bool $asOrganizer): void
    {
        if (self::canEdit($evening, $asOrganizer)) {
            return;
        }

        throw new EveningRuleException($asOrganizer
            ? 'La serata è archiviata: riaprila per modificarla.'
            : "Ordini chiusi dall'organizzatore.");
    }

    /**
     * Con il conto inserito le quote devono restare calcolabili: simula la modifica sui prezzi e la rifiuta se
     * non restano pizze o se, in modalità uguale, una pizza andrebbe sotto zero.
     *
     * @param callable(array<int|string, int>): array<int|string, int> $change    prezzi attuali => prezzi dopo la modifica
     * @param array<int|string, array{string, string, string}>       $described nome, persona e gruppo aggiornati delle pizze toccate
     */
    private function assertBillStillComputable(Evening $evening, callable $change, array $described): void
    {
        if (!$evening->hasBill()) {
            return;
        }

        $prices = [];
        $current = [];
        foreach ($evening->getEaters() as $eater) {
            foreach ($eater->getPizzas() as $pizza) {
                $prices[spl_object_id($pizza)] = $pizza->getPriceCents();
                $current[spl_object_id($pizza)] = [$pizza->getPizzaName(), $pizza->getPerson(), $eater->getName()];
            }
        }
        $prices = $change($prices);
        if ([] === $prices) {
            throw new EveningRuleException('Con il conto inserito deve restare almeno una pizza.');
        }

        try {
            (new DiscountCalculator())->calculate($prices, $evening->getPaidTotalCents(), $evening->getDiscountMode());
        } catch (NegativeDiscountedPriceException $e) {
            [$name, $person, $eaterName] = $described[$e->pizzaKey] ?? $current[$e->pizzaKey];
            throw new EveningRuleException(sprintf(
                'Con questa modifica, in modalità uguale, la pizza %s di %s (%s) da %s andrebbe a %s: passa alla modalità proporzionale.',
                $name, $person, $eaterName, MoneyFormatter::format($e->listPriceCents), MoneyFormatter::format($e->discountedPriceCents),
            ), 0, $e);
        }
    }

    private function pizza(Eater $eater, int $pizzaId): Pizza
    {
        foreach ($eater->getPizzas() as $pizza) {
            if ($pizza->getId() === $pizzaId) {
                return $pizza;
            }
        }

        throw new EveningRuleException('Pizza non trovata.');
    }

    /**
     * Prezzo di default di una pizza del gruppo senza nota: ultimo prezzo inserito per quel nome nella serata
     * (l'organizzatore può averlo corretto, contano solo le pizze senza nota), altrimenti quello del menu;
     * null se non c'è nessun prezzo.
     */
    private function knownPriceFor(Evening $evening, string $normalizedName): ?int
    {
        $eveningPrice = null;
        foreach ($this->em->getRepository(Pizza::class)->findForEvening($evening) as $pizza) {
            if ($pizza->hasPrice() && !$pizza->hasNote() && $pizza->getNormalizedName() === $normalizedName) {
                $eveningPrice = $pizza->getPriceCents();
            }
        }

        $menu = null;
        foreach ($evening->getKnownPizzeria()?->getMenuPizzas() ?? [] as $menuPizza) {
            if ($menuPizza->getNormalizedName() === $normalizedName) {
                $menu = $menuPizza->getPriceCents();
            }
        }

        return $eveningPrice ?? $menu;
    }

    private function validNote(string $note): ?string
    {
        $note = NameNormalizer::clean($note);
        if (mb_strlen($note) > self::MAX_NOTE_LENGTH) {
            throw new EveningRuleException(sprintf('La nota può avere al massimo %d caratteri.', self::MAX_NOTE_LENGTH));
        }

        return '' === $note ? null : $note;
    }

    private function requiredPrice(string $price): int
    {
        if ('' === trim($price)) {
            throw new EveningRuleException('Inserisci il prezzo.');
        }
        try {
            return PriceParser::parseCents($price);
        } catch (InvalidPriceException $e) {
            throw new EveningRuleException($e->getMessage(), 0, $e);
        }
    }

    /**
     * @param ?string $price null per i gruppi, che non inseriscono il prezzo
     *
     * @return array{string, string, ?int} prezzo facoltativo, obbligatorio con il conto inserito
     */
    private function validate(Evening $evening, string $person, string $pizzaName, ?string $price): array
    {
        $person = NameNormalizer::clean($person);
        $pizzaName = NameNormalizer::clean($pizzaName);

        if ('' === $person) {
            throw new EveningRuleException('Il nome della persona è obbligatorio.');
        }
        if (mb_strlen($person) > self::MAX_PERSON_LENGTH) {
            throw new EveningRuleException(sprintf('Il nome della persona può avere al massimo %d caratteri.', self::MAX_PERSON_LENGTH));
        }
        if ('' === $pizzaName) {
            throw new EveningRuleException('Il nome della pizza è obbligatorio.');
        }
        if (mb_strlen($pizzaName) > self::MAX_PIZZA_NAME_LENGTH) {
            throw new EveningRuleException(sprintf('Il nome della pizza può avere al massimo %d caratteri.', self::MAX_PIZZA_NAME_LENGTH));
        }

        if (null === $price) {
            return [$person, $pizzaName, null];
        }
        try {
            $priceCents = PriceParser::parseOptionalCents($price);
        } catch (InvalidPriceException $e) {
            throw new EveningRuleException($e->getMessage(), 0, $e);
        }
        if (null === $priceCents && $evening->hasBill()) {
            throw new EveningRuleException('Con il conto inserito ogni pizza deve avere un prezzo.');
        }

        return [$person, $pizzaName, $priceCents];
    }

    private function countPizzas(Evening $evening): int
    {
        return (int) $this->em->createQuery('SELECT COUNT(p.id) FROM App\Entity\Pizza p JOIN p.eater e WHERE e.evening = :evening')
            ->setParameter('evening', $evening)
            ->getSingleScalarResult();
    }
}
