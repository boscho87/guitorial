<?php

declare(strict_types=1);

namespace App\Command;

use App\Domain\Mail\ComebackReminderPolicy;
use App\Domain\Mail\UnsubscribeTokenGenerator;
use App\Entity\User;
use App\Repository\PracticeSessionRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

/**
 * Runs in the same evening cron line as app:send-streak-reminders, right
 * after it - and skips anyone who already got a streak mail today, so a
 * streak kept alive by grace days never produces two mails in one evening.
 */
#[AsCommand(name: 'app:send-comeback-reminders', description: 'Emails users who have not practiced for their chosen number of days')]
final class SendComebackRemindersCommand extends Command
{
    public const UNSUBSCRIBE_PURPOSE = 'comeback';
    private const SESSION_WINDOW = 50;

    public function __construct(
        private readonly UserRepository $users,
        private readonly PracticeSessionRepository $sessions,
        private readonly ComebackReminderPolicy $policy,
        private readonly MailerInterface $mailer,
        private readonly Environment $twig,
        private readonly UnsubscribeTokenGenerator $tokens,
        private readonly EntityManagerInterface $em,
        private readonly TranslatorInterface $translator,
        #[Autowire('%app.mailer_from_address%')]
        private readonly string $fromAddress,
        #[Autowire('%app.mailer_from_name%')]
        private readonly string $fromName,
        #[Autowire('%app.base_url%')]
        private readonly string $baseUrl,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $today = new \DateTimeImmutable('today');
        $sent = 0;

        foreach ($this->users->findAll() as $user) {
            if ($user->getComebackReminderDays() === 0) {
                continue;
            }
            if ($user->getLastStreakReminderSentAt() !== null && $user->getLastStreakReminderSentAt() >= $today) {
                continue;
            }

            $days = $this->policy->dueDays(
                $this->lastPracticedAt($user),
                $user->getLastComebackReminderSentAt(),
                $user->getComebackReminderDays(),
                $today,
            );
            if ($days === null) {
                continue;
            }

            $this->sendReminder($user, $days);
            $user->markComebackReminderSent($today);
            $sent++;
        }

        $this->em->flush();
        $io->writeln(sprintf('Sent %d comeback reminder(s).', $sent));

        return Command::SUCCESS;
    }

    private function lastPracticedAt(User $user): ?\DateTimeImmutable
    {
        $latest = null;
        foreach ($this->sessions->forVisitor($user->getVisitorId(), self::SESSION_WINDOW) as $session) {
            if (!$session->isCreditable()) {
                continue;
            }
            $at = $session->getFinishedAt() ?? $session->getUpdatedAt();
            if ($latest === null || $at > $latest) {
                $latest = $at;
            }
        }

        return $latest;
    }

    private function sendReminder(User $user, int $days): void
    {
        $html = $this->twig->render('emails/comeback_reminder.html.twig', [
            'firstName' => $user->getFirstName(),
            'days' => $days,
            'diaryUrl' => $this->baseUrl . '/tagebuch',
            'profileUrl' => $this->baseUrl . '/profil',
            'unsubscribeUrl' => $this->baseUrl . '/erinnerungen/comeback/abmelden/' . $user->getId() . '/' . $this->tokens->generate($user->getId(), self::UNSUBSCRIBE_PURPOSE),
        ]);

        $email = (new Email())
            ->from(sprintf('%s <%s>', $this->fromName, $this->fromAddress))
            ->to($user->getEmail())
            ->subject($this->translator->trans('mail.comeback_reminder.subject', ['%days%' => $days]))
            ->html($html);

        $this->mailer->send($email);
    }
}
