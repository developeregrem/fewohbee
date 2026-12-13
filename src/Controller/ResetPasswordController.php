<?php

declare(strict_types=1);

namespace App\Controller;

use App\EventSubscriber\PasswordResetSubscriber;
use App\Form\ChangePasswordFormType;
use App\Form\ResetPasswordRequestFormType;
use App\Service\Oidc\OidcConfiguration;
use App\Service\UserService;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use SymfonyCasts\Bundle\ResetPassword\Controller\ResetPasswordControllerTrait;
use SymfonyCasts\Bundle\ResetPassword\Exception\ResetPasswordExceptionInterface;
use SymfonyCasts\Bundle\ResetPassword\ResetPasswordHelperInterface;

#[Route('/reset-password')]
class ResetPasswordController extends AbstractController
{
    use ResetPasswordControllerTrait;

    /** @var ResetPasswordHelperInterface */
    private $resetPasswordHelper;

    public function __construct(
        private ManagerRegistry $doctrine,
        ResetPasswordHelperInterface $resetPasswordHelper,
        private readonly OidcConfiguration $oidcConfig,
    ) {
        $this->resetPasswordHelper = $resetPasswordHelper;
    }

    /**
     * Password reset only makes sense while password login exists. With
     * OIDC_ENFORCE on it would be a second way to obtain a local password, so
     * the whole flow disappears rather than staying reachable by URL.
     */
    private function assertPasswordLoginEnabled(): void
    {
        if ($this->oidcConfig->isEnforced()) {
            throw $this->createNotFoundException('Password login is disabled; single sign-on is enforced.');
        }
    }

    /**
     * Display & process form to request a password reset.
     */
    #[Route('/', name: 'app_forgot_password_request', methods: ['GET', 'POST'])]
    public function request(Request $request, PasswordResetSubscriber $passwordReset): Response
    {
        $this->assertPasswordLoginEnabled();

        $form = $this->createForm(ResetPasswordRequestFormType::class);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $response = $this->redirectToRoute('app_check_email');
            $passwordReset->defer($response, $form->get('email')->getData(), $request->getLocale());

            return $response;
        }

        return $this->render('reset_password/request.html.twig', [
            'requestForm' => $form->createView(),
        ]);
    }

    /**
     * Confirmation page after a user has requested a password reset.
     */
    #[Route('/check-email', name: 'app_check_email', methods: ['GET'])]
    public function checkEmail(): Response
    {
        $this->assertPasswordLoginEnabled();

        // A session token would make the confirmation depend on whether an account exists.
        return $this->render('reset_password/check_email.html.twig');
    }

    /**
     * Validates and process the reset URL that the user clicked in their email.
     */
    #[Route('/reset/{token}', name: 'app_reset_password', methods: ['GET', 'POST'])]
    public function reset(Request $request, UserPasswordHasherInterface $passwordHasher, UserService $userService, ?string $token = null): Response
    {
        $this->assertPasswordLoginEnabled();

        if ($token) {
            // We store the token in session and remove it from the URL, to avoid the URL being
            // loaded in a browser and potentially leaking the token to 3rd party JavaScript.
            $this->storeTokenInSession($token);

            return $this->redirectToRoute('app_reset_password');
        }

        $token = $this->getTokenFromSession();
        if (null === $token) {
            throw $this->createNotFoundException('No reset password token found in the URL or in the session.');
        }

        try {
            $user = $this->resetPasswordHelper->validateTokenAndFetchUser($token);
        } catch (ResetPasswordExceptionInterface $e) {
            $this->addFlash('reset_password_error', sprintf(
                'There was a problem validating your reset request - %s',
                $e->getReason()
            ));

            return $this->redirectToRoute('app_forgot_password_request');
        }

        // The token is valid; allow the user to change their password.
        $form = $this->createForm(ChangePasswordFormType::class);
        $form->handleRequest($request);

        $plainPassword = (string) $form->get('plainPassword')->getData();
        if ($form->isSubmitted() && $form->isValid() && $userService->isPasswordValid($plainPassword, $user, $form, 'plainPassword')) {
            // A password reset token should be used only once, remove it.
            $this->resetPasswordHelper->removeResetRequest($token);

            // Encode the plain password, and set it.
            $encodedPassword = $passwordHasher->hashPassword(
                $user,
                $plainPassword
            );

            $user->setPassword($encodedPassword);
            $this->doctrine->getManager()->flush();

            // The session is cleaned up after the password has been changed.
            $this->cleanSessionAfterReset();

            return $this->redirectToRoute('dashboard.redirect');
        }

        return $this->render('reset_password/reset.html.twig', [
            'resetForm' => $form->createView(),
        ]);
    }
}
