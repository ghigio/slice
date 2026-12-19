<?php

namespace App\Twig\Components;

use App\Entity\Eater;
use App\Entity\Ingredient;
use App\Entity\MenuPizza;
use App\Entity\Pizza;
use App\Entity\Pizzeria;
use App\Evening\BillSummary;
use App\Evening\Exception\EveningRuleException;
use App\Evening\PizzaOrdering;
use App\Money\MoneyFormatter;
use App\Repository\PizzaRepository;
use App\Text\NameNormalizer;
use App\Text\SimilarNames;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\LiveComponent\Metadata\UrlMapping;

/**
 * Pizze di un gruppo: inserimento, modifica ed eliminazione, elenco per persona con totali.
 * Usato dalla pagina del gruppo e, con asOrganizer, dalla pagina admin. Mostra solo le pizze del gruppo indicato.
 */
#[AsLiveComponent]
final class PizzaOrder
{
    use DefaultActionTrait;

    #[LiveProp]
    public Eater $eater;

    #[LiveProp]
    public bool $asOrganizer = false;

    #[LiveProp(writable: true)]
    public string $person = '';

    #[LiveProp(writable: true)]
    public string $pizzaName = '';

    /** Solo per l'organizzatore: il prezzo inviato da un gruppo viene ignorato. */
    #[LiveProp(writable: true)]
    public string $price = '';

    #[LiveProp(writable: true)]
    public ?int $editingId = null;

    #[LiveProp(writable: true)]
    public string $editPerson = '';

    #[LiveProp(writable: true)]
    public string $editPizzaName = '';

    #[LiveProp(writable: true)]
    public string $editPrice = '';

    /** Nota per il pizzaiolo (es. «senza basilico»), in modifica; per le pizze del menu si inserisce nella loro pagina. */
    #[LiveProp(writable: true)]
    public string $editNote = '';

    /**
     * Id degli ingredienti del filtro del menu («fagiolini»), anche nell'URL per ritrovarlo tornando dalla pagina della pizza.
     * Dall'URL può arrivare un id di altre pizzerie: si legge solo con filterIds().
     *
     * @var list<int>
     */
    #[LiveProp(hydrateWith: 'hydrateFilter', dehydrateWith: 'dehydrateFilter', url: new UrlMapping(as: 'ingredienti'))]
    public array $ingredientFilter = [];

    /** Testo digitato nella ricerca degli ingredienti: filtra i suggerimenti lato browser. */
    #[LiveProp(writable: true)]
    public string $ingredientQuery = '';

    public ?string $error = null;
    public ?string $notice = null;

    /** @var ?list<array{name: string, priceCents: ?int}> */
    private ?array $suggestions = null;

    public function __construct(
        private readonly PizzaOrdering $ordering,
        private readonly PizzaRepository $pizzas,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    #[LiveAction]
    public function add(): void
    {
        $this->apply(function () {
            $pizza = $this->ordering->addPizza($this->eater, $this->person, $this->pizzaName, $this->price, $this->asOrganizer);
            $this->person = $pizza->getPerson();
            $this->pizzaName = $this->price = '';

            return sprintf('%s aggiunta per %s.', $pizza->getPizzaName(), $pizza->getPerson());
        });
    }

    #[LiveAction]
    public function startEdit(#[LiveArg] int $pizzaId): void
    {
        foreach ($this->eater->getPizzas() as $pizza) {
            if ($pizza->getId() === $pizzaId) {
                $this->editingId = $pizzaId;
                $this->editPerson = $pizza->getPerson();
                $this->editPizzaName = $pizza->getPizzaName();
                $this->editPrice = $pizza->hasPrice() ? MoneyFormatter::formatInput($pizza->getPriceCents()) : '';
                $this->editNote = (string) $pizza->getNote();
            }
        }
    }

    #[LiveAction]
    public function cancelEdit(): void
    {
        $this->editingId = null;
        $this->editPerson = $this->editPizzaName = $this->editPrice = $this->editNote = '';
    }

    #[LiveAction]
    public function save(): void
    {
        if (null === $this->editingId) {
            return;
        }
        $this->apply(function () {
            $this->ordering->updatePizza($this->eater, $this->editingId, $this->editPerson, $this->editPizzaName, $this->editPrice, $this->asOrganizer, $this->editNote);
            $this->cancelEdit();

            return 'Pizza modificata.';
        });
    }

    #[LiveAction]
    public function delete(#[LiveArg] int $pizzaId): void
    {
        $this->apply(function () use ($pizzaId) {
            $this->ordering->deletePizza($this->eater, $pizzaId, $this->asOrganizer);

            return 'Pizza eliminata.';
        });
    }

    /** Sostituisce il nome digitato con la pizza simile già inserita, ricalcolata lato server. */
    #[LiveAction]
    public function useSuggestion(#[LiveArg] string $field): void
    {
        match ($field) {
            'pizzaName' => $this->pizzaName = $this->similarTo($this->pizzaName) ?? $this->pizzaName,
            'editPizzaName' => $this->editPizzaName = $this->similarTo($this->editPizzaName) ?? $this->editPizzaName,
            default => null,
        };
    }

    /** Pizza già inserita nella serata simile al nome digitato (es. «Salamino» per «Salamino piccante»). */
    public function similarTo(string $name): ?string
    {
        return SimilarNames::find($name, array_column($this->pizzaSuggestions(), 'name'));
    }

    /** Quote del conto per la vista del gruppo; null per l'organizzatore o se il conto non è inserito. */
    public function getBill(): ?BillSummary
    {
        return $this->asOrganizer ? null : BillSummary::forEvening($this->eater->getEvening());
    }

    public function canEdit(): bool
    {
        return PizzaOrdering::canEdit($this->eater->getEvening(), $this->asOrganizer);
    }

    /**
     * Persona => pizze, totale dei prezzi noti e numero di pizze senza prezzo, in ordine alfabetico.
     * Il gruppo vede un totale solo se nessuna pizza è senza prezzo.
     *
     * @return array<string, array{pizzas: list<Pizza>, totalCents: int, missing: int}>
     */
    public function byPerson(): array
    {
        $groups = [];
        foreach ($this->eater->getPizzas() as $pizza) {
            $group = &$groups[$pizza->getPerson()];
            $group['pizzas'][] = $pizza;
            $group['totalCents'] = ($group['totalCents'] ?? 0) + ($pizza->getPriceCents() ?? 0);
            $group['missing'] = ($group['missing'] ?? 0) + ($pizza->hasPrice() ? 0 : 1);
            unset($group);
        }
        uksort($groups, 'strcasecmp');

        return $groups;
    }

    /** Totale dei prezzi noti. */
    public function totalCents(): int
    {
        return array_sum(array_map(fn (Pizza $p) => $p->getPriceCents() ?? 0, $this->eater->getPizzas()->toArray()));
    }

    public function missingPrices(): int
    {
        return \count(array_filter($this->eater->getPizzas()->toArray(), fn (Pizza $p) => !$p->hasPrice()));
    }

    /**
     * Pizze della serata e, con una pizzeria nota, del suo menu: una per nome normalizzato, ordinate per nome.
     * Il prezzo è l'ultimo della serata o, se manca, quello del menu.
     *
     * @return list<array{name: string, priceCents: ?int}>
     */
    public function pizzaSuggestions(): array
    {
        if (null !== $this->suggestions) {
            return $this->suggestions;
        }

        $suggestions = [];
        foreach ($this->pizzas->suggestionsForEvening($this->eater->getEvening()) as $suggestion) {
            $suggestions[NameNormalizer::normalize($suggestion['name'])] = $suggestion;
        }
        foreach ($this->eater->getEvening()->getKnownPizzeria()?->getMenuPizzas() ?? [] as $menuPizza) {
            $suggestion = &$suggestions[$menuPizza->getNormalizedName()];
            $suggestion ??= ['name' => $menuPizza->getName(), 'priceCents' => null];
            $suggestion['priceCents'] ??= $menuPizza->getPriceCents();
            unset($suggestion);
        }
        $suggestions = array_values($suggestions);
        usort($suggestions, fn ($a, $b) => strcasecmp($a['name'], $b['name']));

        return $this->suggestions = $suggestions;
    }

    /** Aggiunge un ingrediente al filtro; quelli di altre pizzerie sono ignorati. */
    #[LiveAction]
    public function addIngredientFilter(#[LiveArg] int $ingredientId): void
    {
        $this->ingredientQuery = '';
        $this->ingredientFilter = $this->filterIds();
        foreach ($this->getMenuPizzeria()?->getIngredients() ?? [] as $ingredient) {
            if ($ingredient->getId() === $ingredientId && !\in_array($ingredientId, $this->ingredientFilter, true)) {
                $this->ingredientFilter[] = $ingredientId;
            }
        }
    }

    #[LiveAction]
    public function removeIngredientFilter(#[LiveArg] int $ingredientId): void
    {
        $this->ingredientFilter = array_values(array_filter($this->filterIds(), fn (int $id) => $id !== $ingredientId));
    }

    #[LiveAction]
    public function clearFilter(): void
    {
        $this->ingredientFilter = [];
        $this->ingredientQuery = '';
    }

    /** @return list<Ingredient> ingredienti del filtro, in ordine alfabetico */
    public function getSelectedIngredients(): array
    {
        $selected = $this->filterIds();

        return array_values(array_filter($this->ingredients(), fn (Ingredient $i) => \in_array($i->getId(), $selected, true)));
    }

    /** @return list<Ingredient> ingredienti ancora da proporre nella ricerca, in ordine alfabetico */
    public function getIngredientOptions(): array
    {
        $selected = $this->filterIds();

        return array_values(array_filter($this->ingredients(), fn (Ingredient $i) => !\in_array($i->getId(), $selected, true)));
    }

    /** Pizzeria nota della serata, il cui menu si mostra al gruppo; null con «Altra pizzeria». */
    public function getMenuPizzeria(): ?Pizzeria
    {
        return $this->eater->getEvening()->getKnownPizzeria();
    }

    /**
     * Pizze del menu che contengono tutti gli ingredienti del filtro.
     *
     * @return list<MenuPizza>
     */
    public function getMenu(): array
    {
        $selected = $this->filterIds();
        $pizzas = $this->getMenuPizzeria()?->getMenuPizzas()->toArray() ?? [];
        usort($pizzas, fn (MenuPizza $a, MenuPizza $b) => strcmp($a->getNormalizedName(), $b->getNormalizedName()));

        return array_values(array_filter(
            $pizzas,
            fn (MenuPizza $pizza) => [] === array_diff($selected, $pizza->getIngredients()->map(fn (Ingredient $i) => $i->getId())->toArray()),
        ));
    }

    /** Ingredienti della pizza, separati da virgola. */
    public function ingredientList(MenuPizza $pizza): string
    {
        return implode(', ', $pizza->getIngredients()->map(fn (Ingredient $i) => $i->getName())->toArray());
    }

    /** @return list<string> */
    public function personSuggestions(): array
    {
        return $this->pizzas->personsForEater($this->eater);
    }

    /** @return array<string, string> nome normalizzato => ultimo prezzo («7,50»), per proporre all'organizzatore il prezzo quando sceglie una pizza */
    public function suggestedPrices(): array
    {
        $prices = [];
        foreach ($this->pizzaSuggestions() as $suggestion) {
            if (null !== $suggestion['priceCents']) {
                $prices[NameNormalizer::normalize($suggestion['name'])] = MoneyFormatter::formatInput($suggestion['priceCents']);
            }
        }

        return $prices;
    }

    /** @return list<int> solo gli id numerici, come interi */
    public function hydrateFilter(mixed $value): array
    {
        $ids = \is_array($value) ? $value : [];

        return array_values(array_map('intval', array_filter($ids, fn ($id) => \is_int($id) || (\is_string($id) && ctype_digit($id)))));
    }

    /** @return list<int> */
    public function dehydrateFilter(array $ids): array
    {
        return array_values($ids);
    }

    /** @return list<int> id del filtro che sono ingredienti della pizzeria della serata, per i link e le verifiche */
    public function filterIds(): array
    {
        $known = array_map(fn (Ingredient $i) => $i->getId(), $this->getMenuPizzeria()?->getIngredients()->toArray() ?? []);

        return array_values(array_unique(array_intersect($this->ingredientFilter, $known)));
    }

    /** URL della pagina della pizza del menu, per il gruppo o per l'organizzatore, con il filtro attuale. */
    public function menuPizzaUrl(MenuPizza $pizza): string
    {
        $filter = $this->filterIds();
        $params = ['token' => $this->eater->getToken(), 'menuPizzaId' => $pizza->getId()] + ([] === $filter ? [] : ['ingredienti' => $filter]);

        return $this->asOrganizer
            ? $this->urls->generate('evening_eater_menu_pizza', $params + ['adminToken' => $this->eater->getEvening()->getAdminToken()])
            : $this->urls->generate('eater_menu_pizza', $params);
    }

    /** @return list<Ingredient> ingredienti della pizzeria della serata, in ordine alfabetico */
    private function ingredients(): array
    {
        $ingredients = $this->getMenuPizzeria()?->getIngredients()->toArray() ?? [];
        usort($ingredients, fn (Ingredient $a, Ingredient $b) => strcmp($a->getNormalizedName(), $b->getNormalizedName()));

        return $ingredients;
    }

    /** @param callable(): string $operation restituisce il messaggio di conferma */
    private function apply(callable $operation): void
    {
        try {
            $this->notice = $operation();
            $this->suggestions = null;
        } catch (EveningRuleException $e) {
            $this->error = $e->getMessage();
        }
    }
}
