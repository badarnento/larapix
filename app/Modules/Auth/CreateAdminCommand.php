<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Modules\User\EmailAlreadyTakenException;
use App\Modules\User\UserRepositoryInterface;
use App\Modules\User\UserService;
use Larapix\Core\Contracts\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Explicitly provisions an administrator account from operator-supplied credentials.
 * Refuses to modify or elevate any existing account on email conflict.
 */
final class CreateAdminCommand extends Command
{
    public function __construct(
        private readonly ContainerInterface $container,
    ) {
        parent::__construct('auth:create-admin');
    }

    protected function configure(): void
    {
        $this
            ->setDescription('Provision a new administrator user with operator-supplied credentials')
            ->addOption('email', null, InputOption::VALUE_REQUIRED, 'Administrator email address')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Administrator display name', 'Administrator')
            ->addOption('password', null, InputOption::VALUE_REQUIRED, 'Administrator password (min 8 characters; or set ADMIN_PASSWORD env)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $emailOpt = $input->getOption('email');
        $nameOpt = $input->getOption('name');
        $passwordOpt = $input->getOption('password');

        $email = is_string($emailOpt) ? strtolower(trim($emailOpt)) : '';
        $name = is_string($nameOpt) && trim($nameOpt) !== '' ? trim($nameOpt) : 'Administrator';

        $envPassword = getenv('ADMIN_PASSWORD');
        $password = is_string($passwordOpt) && $passwordOpt !== ''
            ? $passwordOpt
            : (is_string($envPassword) ? $envPassword : '');

        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $output->writeln('<error>A valid --email address is required.</error>');

            return Command::FAILURE;
        }

        if (strlen($password) < 8) {
            $output->writeln('<error>A password of at least 8 characters is required via --password or ADMIN_PASSWORD.</error>');

            return Command::FAILURE;
        }

        $rbac = $this->container->make(RbacRepositoryInterface::class);
        $userRepo = $this->container->make(UserRepositoryInterface::class);
        $userService = $this->container->make(UserService::class);

        $rbac->seedDefaults();

        if ($userRepo->findByEmail($email) !== null) {
            $output->writeln(sprintf(
                '<error>Account "%s" already exists. Refusing to modify password or elevate roles.</error>',
                $email,
            ));

            return Command::FAILURE;
        }

        try {
            $admin = $userService->create(
                name: $name,
                email: $email,
                password: $password,
            );
        } catch (EmailAlreadyTakenException) {
            $output->writeln(sprintf(
                '<error>Account "%s" already exists. Refusing to modify password or elevate roles.</error>',
                $email,
            ));

            return Command::FAILURE;
        }

        $rbac->syncUserRoles($admin->id, ['admin']);

        $output->writeln(sprintf(
            '<info>Administrator created:</info> %s (id=%d, roles=[admin])',
            $admin->email,
            $admin->id,
        ));

        return Command::SUCCESS;
    }
}
