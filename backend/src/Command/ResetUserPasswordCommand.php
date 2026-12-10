<?php

declare(strict_types=1);

namespace App\Command;

use App\Repository\UserRepository;
use App\Service\Identity\Auth\PasswordResetter;
use App\Service\Identity\Auth\Support\PasswordPolicy;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Resets a user's password from a shell, the recovery path on an instance that sends no mail. --generate prints a
 * random one once; otherwise a hidden prompt reads it. Never an argument: shell history and ps would show it.
 */
#[AsCommand(
    name: 'app:user:reset-password',
    description: 'Reset a user password from the shell (mailless-instance recovery).',
)]
final readonly class ResetUserPasswordCommand
{
    public function __construct(
        private UserRepository $users,
        private PasswordResetter $resetter,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('The account email')]
        string $email,
        #[Option('Generate a random password and print it')]
        bool $generate = false,
    ): int {
        $user = $this->users->findOneByEmail($email);
        if (null === $user) {
            $io->error(\sprintf('No account with email %s.', $email));

            return Command::FAILURE;
        }

        if ($generate) {
            $generated = $this->resetter->generateAndSet($user);
            $io->success(\sprintf('Password reset for %s.', $user->getEmail()));
            $io->writeln(\sprintf('New password: %s', $generated));
            $io->note('Relay this to the user over a trusted channel. It is shown only once.');

            return Command::SUCCESS;
        }

        $answer = $io->askHidden(\sprintf('New password (min %d characters)', PasswordPolicy::MINIMUM_LENGTH));
        $password = \is_string($answer) ? $answer : '';
        if (!PasswordPolicy::isLongEnough($password)) {
            $io->error(\sprintf('The password must be at least %d characters.', PasswordPolicy::MINIMUM_LENGTH));

            return Command::INVALID;
        }

        $this->resetter->setPassword($user, $password);
        $io->success(\sprintf('Password reset for %s.', $user->getEmail()));

        return Command::SUCCESS;
    }
}
