<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\Enum\SetupStep;
use App\Service\Setup\SetupChecklistService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * What the operator decides about the setup checklist of the start page (templates/Setup/). A
 * fetch gets the checklist as it is afterwards, or nothing once it is over; a plain form post
 * leads back to the start page.
 */
#[Route('/settings/setup')]
#[IsGranted('ROLE_ADMIN')]
final class SetupController extends AbstractController
{
    public function __construct(
        private readonly SetupChecklistService $setup,
    ) {
    }

    #[Route('/skip/{step}', name: 'settings.setup.skip', methods: ['POST'])]
    public function skip(Request $request, SetupStep $step): Response
    {
        $this->denyInvalidToken($request);
        if ($step->isRequired()) {
            throw $this->createNotFoundException();
        }
        $this->setup->setSkipped($step, $request->request->getBoolean('skip'));

        return $this->answer($request);
    }

    #[Route('/finish', name: 'settings.setup.finish', methods: ['POST'])]
    public function finish(Request $request): Response
    {
        $this->denyInvalidToken($request);
        $this->setup->finish();

        return $this->answer($request);
    }

    private function answer(Request $request): Response
    {
        if (!$request->isXmlHttpRequest()) {
            return $this->redirectToRoute('start', status: Response::HTTP_SEE_OTHER);
        }
        $checklist = $this->setup->getChecklist();

        return null === $checklist
            ? new Response(status: Response::HTTP_NO_CONTENT)
            : $this->render('Setup/_checklist.html.twig', ['checklist' => $checklist]);
    }

    private function denyInvalidToken(Request $request): void
    {
        if (!$this->isCsrfTokenValid('setup-checklist', $request->request->getString('_token'))) {
            throw $this->createAccessDeniedException();
        }
    }
}
