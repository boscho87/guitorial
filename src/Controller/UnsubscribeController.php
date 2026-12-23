<?php

declare(strict_types=1);

namespace App\Controller;

use App\Command\SendComebackRemindersCommand;
use App\Domain\Mail\UnsubscribeTokenGenerator;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The one-click unsubscribe links in reminder mails - deliberately work
 * without being logged in (that's the whole point of a one click link), so
 * the signed token is what proves the request is legitimate, not a session.
 * Always shows the same neutral confirmation regardless of whether
 * id/token actually matched anything, so this can't be used to probe which
 * user ids exist.
 */
final class UnsubscribeController extends AbstractController
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly UnsubscribeTokenGenerator $tokens,
        private readonly EntityManagerInterface $em,
    ) {
    }

    #[Route('/erinnerungen/abmelden/{id}/{token}', name: 'streak_reminder_unsubscribe', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function streak(int $id, string $token): Response
    {
        $user = $this->users->find($id);
        if ($user !== null && $this->tokens->isValid($id, $token)) {
            $user->optOutOfStreakReminders();
            $this->em->flush();
        }

        return $this->render('mail/unsubscribed.html.twig', ['messageKey' => 'mail.unsubscribed.message']);
    }

    #[Route('/erinnerungen/comeback/abmelden/{id}/{token}', name: 'comeback_reminder_unsubscribe', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function comeback(int $id, string $token): Response
    {
        $user = $this->users->find($id);
        if ($user !== null && $this->tokens->isValid($id, $token, SendComebackRemindersCommand::UNSUBSCRIBE_PURPOSE)) {
            $user->setComebackReminderDays(0);
            $this->em->flush();
        }

        return $this->render('mail/unsubscribed.html.twig', ['messageKey' => 'mail.unsubscribed.comeback_message']);
    }
}
