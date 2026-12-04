<?php

declare(strict_types=1);

namespace Jul6Art\AclBundle\Command;

use Jul6Art\AclBundle\Doctrine\PermissionSeeder;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

use function sprintf;

/**
 * The roles' defaults where nobody has decided yet (ADR-0001). Safe at every deployment: it never reopens a cell
 * an administrator unticked. `app:permissions:seed`, the name the applications' copies had, stays an alias:
 * deployment hooks call it. Every storage at once — the default one and each named one (ADR-0002) —, or one
 * (`--storage=<name>`, `default` for the default one).
 */
#[AsCommand(name: 'acl:permissions:seed', description: 'Writes the roles\' default permissions nobody has decided yet', aliases: ['app:permissions:seed'])]
final class SeedPermissionsCommand extends Command
{
    public const string DEFAULT = 'default';

    /**
     * @param array<string, PermissionSeeder> $realms the seed of each named storage, by its name
     */
    public function __construct(
        private readonly ?PermissionSeeder $seeder = null,
        private readonly array $realms = [],
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addOption('storage', null, InputOption::VALUE_REQUIRED, 'One storage only: "default", or the name of a named one');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $seeders = ($this->seeder instanceof PermissionSeeder ? [self::DEFAULT => $this->seeder] : []) + $this->realms;
        $only = $input->getOption('storage');
        if (\is_string($only)) {
            if (!isset($seeders[$only])) {
                $io->error(\sprintf('No storage "%s" to seed: %s.', $only, implode(', ', array_keys($seeders))));

                return Command::INVALID;
            }
            $seeders = [$only => $seeders[$only]];
        }

        $written = 0;
        foreach ($seeders as $seeder) {
            $written += $seeder->seed();
        }

        $io->success(\sprintf('%d default permission(s) written; a decision taken on the grid is kept.', $written));

        return Command::SUCCESS;
    }
}
