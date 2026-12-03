<?php

namespace App\Command;

use App\Dto\UserInput;
use App\Http\ApiInput;
use App\Security\Accounts;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[AsCommand(name: 'app:admin:create', description: 'Crée un administrateur HOPIC.')]
final class CreateAdminCommand extends Command
{
    public function __construct(private readonly Accounts $accounts, private readonly ApiInput $validation)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        if (!$input->isInteractive()) {
            $io->error('Utilisez un terminal interactif pour saisir le mot de passe masqué.');

            return self::INVALID;
        }
        $name = trim((string) $io->ask('Nom'));
        $email = trim((string) $io->ask('E-mail'));
        $question = new Question('Mot de passe (14 caractères minimum)');
        $question->setHidden(true);
        $question->setHiddenFallback(false);
        $helper = new QuestionHelper();
        $password = $helper->ask($input, $output, $question);
        $repeat = new Question('Confirmez le mot de passe');
        $repeat->setHidden(true);
        $repeat->setHiddenFallback(false);
        if (!is_string($password) || $password !== $helper->ask($input, $output, $repeat)) {
            $io->error('Les mots de passe diffèrent.');

            return self::INVALID;
        }
        $user = new UserInput($name, $email, 'ROLE_ADMIN', $password);
        try {
            $this->validation->validate($user);
            $this->accounts->save(null, $user, null);
        } catch (HttpExceptionInterface | \DomainException $error) {
            $io->error($error->getMessage());

            return self::INVALID;
        }

        $io->success('Administrateur créé.');

        return self::SUCCESS;
    }
}

