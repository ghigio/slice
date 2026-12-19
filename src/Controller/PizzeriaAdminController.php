<?php

namespace App\Controller;

use App\Entity\Pizzeria;
use App\Pizzeria\Exception\MenuImportException;
use App\Pizzeria\MenuCsvParser;
use App\Pizzeria\PizzeriaCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Area di gestione delle pizzerie, protetta da username e password (config/packages/security.yaml).
 */
final class PizzeriaAdminController extends AbstractController
{
    private const int MAX_IMPORT_BYTES = 1024 * 1024;

    #[Route('/gestione', name: 'gestione', methods: ['GET'])]
    public function index(): Response
    {
        return $this->render('gestione/index.html.twig');
    }

    #[Route('/gestione/pizzerie/{id}', name: 'gestione_pizzeria', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function pizzeria(Pizzeria $pizzeria): Response
    {
        return $this->render('gestione/pizzeria.html.twig', ['pizzeria' => $pizzeria]);
    }

    /** Sostituisce menu e ingredienti della pizzeria con quelli di un file CSV (vedi MenuCsvParser). */
    #[Route('/gestione/pizzerie/{id}/import', name: 'gestione_pizzeria_import', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function importMenu(Pizzeria $pizzeria, Request $request, PizzeriaCatalog $catalog): Response
    {
        $delimiter = $request->request->getString('separatore');
        $file = $request->files->get('menu');

        $errors = match (true) {
            !$this->isCsrfTokenValid('import-menu-'.$pizzeria->getId(), $request->request->getString('_token')) => ['Sessione scaduta: ricarica la pagina e riprova.'],
            !$file instanceof UploadedFile || !$file->isValid() => ['Scegli il file CSV da importare.'],
            $file->getSize() > self::MAX_IMPORT_BYTES => ['Il file può essere al massimo di 1 MB.'],
            !\in_array(strtolower($file->getClientOriginalExtension()), ['csv', 'txt', 'tsv'], true) => ['Carica un file .csv.'],
            !isset(MenuCsvParser::DELIMITERS[$delimiter]) => ['Scegli un separatore dell\'elenco.'],
            default => [],
        };

        if ([] === $errors) {
            try {
                $counts = $catalog->replaceMenu($pizzeria, MenuCsvParser::parse((string) file_get_contents($file->getPathname()), MenuCsvParser::DELIMITERS[$delimiter]));
                $this->addFlash('menu_imported', sprintf(
                    'Menu importato: %d %s, %d %s.',
                    $counts['pizzas'], 1 === $counts['pizzas'] ? 'pizza' : 'pizze',
                    $counts['ingredients'], 1 === $counts['ingredients'] ? 'ingrediente' : 'ingredienti',
                ));

                return $this->redirectToRoute('gestione_pizzeria', ['id' => $pizzeria->getId()]);
            } catch (MenuImportException $e) {
                $errors = $e->errors;
            }
        }

        return $this->render('gestione/pizzeria.html.twig', [
            'pizzeria' => $pizzeria,
            'importErrors' => $errors,
            'separator' => $delimiter,
        ], new Response(status: Response::HTTP_UNPROCESSABLE_ENTITY));
    }

    #[Route('/gestione/login', name: 'gestione_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authentication): Response
    {
        $error = $authentication->getLastAuthenticationError();

        return $this->render('gestione/login.html.twig', [
            'username' => $authentication->getLastUsername(),
            'error' => match (true) {
                null === $error => null,
                $error instanceof TooManyLoginAttemptsAuthenticationException => 'Troppi tentativi: riprova tra un minuto.',
                default => 'Username o password non validi.',
            },
        ]);
    }

    #[Route('/gestione/logout', name: 'gestione_logout', methods: ['POST'])]
    public function logout(): never
    {
        throw new \LogicException('Gestito dal firewall «gestione».');
    }
}
