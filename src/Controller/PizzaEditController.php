<?php

namespace App\Controller;

use App\Entity\Eater;
use App\Entity\Evening;
use App\Entity\MenuPizza;
use App\Entity\Pizza;
use App\Evening\Exception\EveningRuleException;
use App\Evening\PizzaOrdering;
use App\Form\PizzaEditType;
use App\Money\MoneyFormatter;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Modifica di una pizza del gruppo in una pagina a sé: persona, nota e (organizzatore) prezzo, oppure eliminazione.
 * La pizza non si cambia: si elimina e se ne sceglie un'altra.
 */
final class PizzaEditController extends AbstractController
{
    private const array TOKENS = ['token' => '[0-9a-f]{10}', 'adminToken' => '[0-9a-f]{10}', 'pizzaId' => '\d+'];

    public function __construct(private readonly PizzaOrdering $ordering)
    {
    }

    #[Route('/g/{token}/pizza/{pizzaId}', name: 'eater_pizza_edit', requirements: self::TOKENS, methods: ['GET', 'POST'])]
    public function forEater(#[MapEntity(mapping: ['token' => 'token'])] Eater $eater, int $pizzaId, Request $request): Response
    {
        return $this->edit($eater, $pizzaId, $request, false);
    }

    #[Route('/s/{adminToken}/g/{token}/pizza/{pizzaId}', name: 'evening_eater_pizza_edit', requirements: self::TOKENS, methods: ['GET', 'POST'])]
    public function forOrganizer(
        #[MapEntity(mapping: ['adminToken' => 'adminToken'])] Evening $evening,
        #[MapEntity(mapping: ['token' => 'token'])] Eater $eater,
        int $pizzaId,
        Request $request,
    ): Response {
        return $this->edit($this->ofEvening($evening, $eater), $pizzaId, $request, true);
    }

    #[Route('/g/{token}/pizza/{pizzaId}/elimina', name: 'eater_pizza_delete', requirements: self::TOKENS, methods: ['POST'])]
    public function deleteForEater(#[MapEntity(mapping: ['token' => 'token'])] Eater $eater, int $pizzaId, Request $request): Response
    {
        return $this->delete($eater, $pizzaId, $request, false);
    }

    #[Route('/s/{adminToken}/g/{token}/pizza/{pizzaId}/elimina', name: 'evening_eater_pizza_delete', requirements: self::TOKENS, methods: ['POST'])]
    public function deleteForOrganizer(
        #[MapEntity(mapping: ['adminToken' => 'adminToken'])] Evening $evening,
        #[MapEntity(mapping: ['token' => 'token'])] Eater $eater,
        int $pizzaId,
        Request $request,
    ): Response {
        return $this->delete($this->ofEvening($evening, $eater), $pizzaId, $request, true);
    }

    private function edit(Eater $eater, int $pizzaId, Request $request, bool $asOrganizer): Response
    {
        $pizza = $this->pizza($eater, $pizzaId);
        $form = $this->createForm(PizzaEditType::class, [
            'person' => $pizza->getPerson(),
            'note' => (string) $pizza->getNote(),
            'price' => $pizza->hasPrice() ? MoneyFormatter::formatInput($pizza->getPriceCents()) : '',
        ], ['as_organizer' => $asOrganizer]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            try {
                $this->ordering->updatePizza(
                    $eater,
                    $pizzaId,
                    (string) $form->get('person')->getData(),
                    $asOrganizer ? (string) $form->get('price')->getData() : '',
                    $asOrganizer,
                    (string) $form->get('note')->getData(),
                );
                $this->addFlash('pizza_added', 'Pizza modificata.');

                return $this->redirect($this->backUrl($eater, $asOrganizer), Response::HTTP_SEE_OTHER);
            } catch (EveningRuleException $e) {
                $form->addError(new FormError($e->getMessage()));
            }
        }

        return $this->page($eater, $pizza, $asOrganizer, $form->createView(), null, $form->isSubmitted());
    }

    private function delete(Eater $eater, int $pizzaId, Request $request, bool $asOrganizer): Response
    {
        $pizza = $this->pizza($eater, $pizzaId);
        if (!$this->isCsrfTokenValid('delete-pizza-'.$pizzaId, $request->request->getString('_token'))) {
            return $this->page($eater, $pizza, $asOrganizer, null, 'Richiesta non valida: ricarica la pagina e riprova.', true);
        }
        try {
            $this->ordering->deletePizza($eater, $pizzaId, $asOrganizer);
        } catch (EveningRuleException $e) {
            return $this->page($eater, $pizza, $asOrganizer, null, $e->getMessage(), true);
        }
        $this->addFlash('pizza_added', 'Pizza eliminata.');

        return $this->redirect($this->backUrl($eater, $asOrganizer), Response::HTTP_SEE_OTHER);
    }

    private function page(Eater $eater, Pizza $pizza, bool $asOrganizer, ?FormView $form, ?string $error, bool $failed): Response
    {
        if (null === $form) {
            $form = $this->createForm(PizzaEditType::class, [
                'person' => $pizza->getPerson(),
                'note' => (string) $pizza->getNote(),
                'price' => $pizza->hasPrice() ? MoneyFormatter::formatInput($pizza->getPriceCents()) : '',
            ], ['as_organizer' => $asOrganizer])->createView();
        }
        $evening = $eater->getEvening();

        return $this->render('pizza_edit/show.html.twig', [
            'eater' => $eater,
            'evening' => $evening,
            'pizza' => $pizza,
            'menu_pizza' => $this->menuPizza($evening, $pizza),
            'form' => $form,
            'error' => $error,
            'editable' => PizzaOrdering::canEdit($evening, $asOrganizer),
            'as_organizer' => $asOrganizer,
            'back_url' => $this->backUrl($eater, $asOrganizer),
            'delete_url' => $asOrganizer
                ? $this->generateUrl('evening_eater_pizza_delete', ['adminToken' => $evening->getAdminToken(), 'token' => $eater->getToken(), 'pizzaId' => $pizza->getId()])
                : $this->generateUrl('eater_pizza_delete', ['token' => $eater->getToken(), 'pizzaId' => $pizza->getId()]),
        ], new Response(status: $failed ? Response::HTTP_UNPROCESSABLE_ENTITY : Response::HTTP_OK));
    }

    private function ofEvening(Evening $evening, Eater $eater): Eater
    {
        if ($eater->getEvening() !== $evening) {
            throw new NotFoundHttpException();
        }

        return $eater;
    }

    private function pizza(Eater $eater, int $pizzaId): Pizza
    {
        foreach ($eater->getPizzas() as $pizza) {
            if ($pizza->getId() === $pizzaId) {
                return $pizza;
            }
        }

        throw new NotFoundHttpException();
    }

    /** Pizza del menu con lo stesso nome, per mostrarne gli ingredienti. */
    private function menuPizza(Evening $evening, Pizza $pizza): ?MenuPizza
    {
        foreach ($evening->getKnownPizzeria()?->getMenuPizzas() ?? [] as $menuPizza) {
            if ($menuPizza->getNormalizedName() === $pizza->getNormalizedName()) {
                return $menuPizza;
            }
        }

        return null;
    }

    private function backUrl(Eater $eater, bool $asOrganizer): string
    {
        return $asOrganizer
            ? $this->generateUrl('evening_eater_pizzas', ['adminToken' => $eater->getEvening()->getAdminToken(), 'token' => $eater->getToken()])
            : $this->generateUrl('eater_show', ['token' => $eater->getToken()]);
    }
}
