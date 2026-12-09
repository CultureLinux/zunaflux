<?php

declare(strict_types=1);

namespace App\Command;

use App\Application\Maintenance\ArticleImageBackfill;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:maintenance:backfill-article-images', description: 'Calcule par lots le drapeau « image » des articles collectés avant son introduction.')]
final class BackfillArticleImagesCommand extends Command
{
    public function __construct(private readonly ArticleImageBackfill $backfill)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('max-seconds', null, InputOption::VALUE_REQUIRED, 'Budget de temps, en secondes.', '300')
            ->addOption('batch-size', null, InputOption::VALUE_REQUIRED, 'Articles traités par lot (1 à 1000).', '200');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $maxSeconds = filter_var($input->getOption('max-seconds'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $batchSize = filter_var($input->getOption('batch-size'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]);
        if (false === $maxSeconds || false === $batchSize) {
            $output->writeln('<error>--max-seconds doit être un entier >= 0 et --batch-size un entier entre 1 et 1000.</error>');

            return Command::INVALID;
        }
        $output->writeln(sprintf('Articles renseignés : %d', $this->backfill->run($batchSize, $maxSeconds)));

        return Command::SUCCESS;
    }
}
