<?php

declare(strict_types=1);

namespace Larapix\Core\Console\Commands;

use Larapix\Core\Application\Application;
use Larapix\Core\Http\Router;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

final class RouteListCommand extends Command
{
    public function __construct(
        private readonly Application $app,
    ) {
        parent::__construct('route:list');
    }

    protected function configure(): void
    {
        $this->setDescription('List all registered HTTP routes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $router = $this->app->container()->make(Router::class);

        if ($router->listRoutes() === []) {
            $this->app->loadRoutes($router, useCache: false);
        }

        $routes = $router->listRoutes();

        if ($routes === []) {
            $output->writeln('<comment>No routes registered.</comment>');

            return Command::SUCCESS;
        }

        $rows = [];

        foreach ($routes as $route) {
            $rows[] = [
                implode('|', $route['methods']),
                $route['uri'],
                $route['name'] ?? '-',
                $route['middleware'] === [] ? '-' : implode(', ', $route['middleware']),
                $route['action'],
            ];
        }

        $table = new Table($output);
        $table
            ->setHeaders(['Method', 'URI', 'Name', 'Middleware', 'Action'])
            ->setRows($rows);
        $table->render();

        return Command::SUCCESS;
    }
}
