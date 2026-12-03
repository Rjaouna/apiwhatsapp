<?php

namespace App\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

final class PagesController extends AbstractController
{
    #[Route('/', name: 'app_dashboard', methods: ['GET'])]
    public function dashboard(): Response { return $this->render('dashboard.html.twig'); }

    #[Route('/messagerie', name: 'app_inbox', methods: ['GET'])]
    public function inbox(): Response { return $this->render('inbox.html.twig'); }

    #[Route('/contacts', name: 'app_contacts', methods: ['GET'])]
    public function contacts(): Response { return $this->render('contacts.html.twig'); }

    #[Route('/evenements', name: 'app_events', methods: ['GET'])]
    public function events(): Response { return $this->render('events.html.twig'); }

    #[Route('/journaux', name: 'app_logs', methods: ['GET'])]
    public function logs(): Response { return $this->render('logs.html.twig'); }

    #[Route('/parametres/whatsapp', name: 'app_settings', methods: ['GET'])]
    public function settings(): Response { return $this->render('settings.html.twig'); }

    #[Route('/administration', name: 'app_admin', methods: ['GET'])]
    public function admin(): Response { return $this->render('admin.html.twig'); }

    #[Route('/base-de-donnees', name: 'app_catalog', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function catalog(): Response { return $this->render('catalog.html.twig'); }

    #[Route('/agent-ia', name: 'app_assistant', methods: ['GET'])]
    #[IsGranted('ROLE_ADMIN')]
    public function assistant(): Response { return $this->render('assistant.html.twig'); }

    #[Route('/connexion', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $auth): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('login.html.twig', ['last' => $auth->getLastUsername(), 'failed' => $auth->getLastAuthenticationError() !== null]);
    }

    #[Route('/deconnexion', name: 'app_logout', methods: ['POST'])]
    public function logout(): RedirectResponse { return $this->redirectToRoute('app_login'); }
}

