<?php

namespace App\Controller;

use App\Entity\Eater;
use App\Entity\Evening;
use App\Entity\MenuPizza;
use App\Evening\Exception\EveningRuleException;
use App\Evening\PizzaOrdering;
use App\Form\MenuPizzaOrderType;
use App\Money\MoneyFormatter;
use App\Repository\PizzaRepository;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Pizza scelta dal menu della pizzeria della serata: nome, ingredienti e prezzo, con persona e note per aggiungerla.
 * Dopo l'aggiunta si torna alla pagina delle pizze del gruppo, con il filtro per ingredienti di prima.
 */
final class MenuPizzaController extends AbstractController
{
    public function __construct(
        private readonly PizzaOrdering $ordering,
        private readonly PizzaRepository $pizzas,
    ) {
    }

    #[Route('/g/{token}/menu/{menuPizzaId}', name: 'eater_menu_pizza', requirements: ['token' => '[0-9a-f]{10}', 'menuPizzaId' => '\d+'], methods: ['GET', 'POST'])]
    public function forEater(#[MapEntity(mapping: ['token' => 'token'])] Eater $eater, int $menuPizzaId, Request $request): Response
    {
        return $this->page($eater, $menuPizzaId, $request, false);
    }

    #[Route('/s/{adminToken}/g/{token}/menu/{menuPizzaId}', name: 'evening_eater_menu_pizza', requirements: ['adminToken' => '[0-9a-f]{10}', 'token' => '[0-9a-f]{10}', 'menuPizzaId' => '\d+'], methods: ['GET', 'POST'])]
    public function forOrganizer(
        #[MapEntity(mapping: ['adminToken' => 'adminToken'])] Evening $evening,
        #[MapEntity(mapping: ['token' => 'token'])] Eater $eater,
        int $menuPizzaId,
        Request $request,
    ): Response {
        if ($eater->getEvening() !== $evening) {
            throw new NotFoundHttpException();
        }

        return $this->page($eater, $menuPizzaId, $request, true);
    }

    private function page(Eater $eater, int $menuPizzaId, Request $request, bool $asOrganizer): Response
    {
        $evening = $eater->getEvening();
        $menuPizza = $this->menuPizza($evening, $menuPizzaId);
        $filter = $this->filter($request);
        $backUrl = $asOrganizer
            ? $this->generateUrl('evening_eater_pizzas', ['adminToken' => $evening->getAdminToken(), 'token' => $eater->getToken()] + $filter)
            : $this->generateUrl('eater_show', ['token' => $eater->getToken()] + $filter);

        $form = $this->createForm(MenuPizzaOrderType::class, [
            'person' => $this->lastPerson($eater),
            'price' => null === $menuPizza->getPriceCents() ? '' : MoneyFormatter::formatInput($menuPizza->getPriceCents()),
        ], ['as_organizer' => $asOrganizer]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $pizza = $this->ordering->addPizza(
                    $eater,
                    (string) $form->get('person')->getData(),
                    $menuPizza->getName(),
                    $asOrganizer ? (string) $form->get('price')->getData() : '',
                    $asOrganizer,
                    (string) $form->get('note')->getData(),
                );
                $this->addFlash('pizza_added', sprintf('%s aggiunta per %s.', $pizza->getPizzaName(), $pizza->getPerson()));

                return $this->redirect($backUrl, Response::HTTP_SEE_OTHER);
            } catch (EveningRuleException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        return $this->render('menu_pizza/show.html.twig', [
            'eater' => $eater,
            'evening' => $evening,
            'menu_pizza' => $menuPizza,
            'form' => $form,
            'editable' => PizzaOrdering::canEdit($evening, $asOrganizer),
            'as_organizer' => $asOrganizer,
            'back_url' => $backUrl,
            'persons' => $this->pizzas->personsForEater($eater),
        ], new Response(status: $form->isSubmitted() ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function menuPizza(Evening $evening, int $menuPizzaId): MenuPizza
    {
        foreach ($evening->getKnownPizzeria()?->getMenuPizzas() ?? [] as $menuPizza) {
            if ($menuPizza->getId() === $menuPizzaId) {
                return $menuPizza;
            }
        }

        throw new NotFoundHttpException();
    }

    /** @return array{ingredienti?: list<int>} filtro del menu da riportare alla pagina del gruppo: solo id numerici */
    private function filter(Request $request): array
    {
        $ids = $request->query->all()['ingredienti'] ?? [];
        $ids = \is_array($ids) ? array_values(array_unique(array_map('intval', array_filter($ids, fn ($id) => \is_string($id) && ctype_digit($id))))) : [];

        return [] === $ids ? [] : ['ingredienti' => $ids];
    }

    /** Persona dell'ultima pizza inserita dal gruppo, per non riscriverla. */
    private function lastPerson(Eater $eater): string
    {
        $last = null;
        foreach ($eater->getPizzas() as $pizza) {
            if (null === $last || $pizza->getId() > $last->getId()) {
                $last = $pizza;
            }
        }

        return $last?->getPerson() ?? '';
    }
}
