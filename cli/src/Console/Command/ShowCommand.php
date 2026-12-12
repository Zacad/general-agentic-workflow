<?php

declare(strict_types=1);

namespace Workflow\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Workflow\Read\HumanItemView;

final class ShowCommand extends BaseCommand
{
    public function __construct()
    {
        parent::__construct('show');
    }

    protected function configure(): void
    {
        $this->setDescription('Print a raw item record. Human/debug use; the orchestrator should use brief.')
            ->addArgument('id', InputArgument::REQUIRED, 'Item ID.')
            ->addOption('section', null, InputOption::VALUE_REQUIRED, 'Print only one Markdown section.')
            ->addOption('human', null, InputOption::VALUE_NONE, 'Print a human-first view.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('human') && ($input->getOption('json') || $input->getOption('section') !== null)) {
            $output->writeln('The --human option cannot be combined with --section or --json.', OutputInterface::OUTPUT_RAW);
            return self::INVALID;
        }
        $store = $this->store($input);
        $id = (string) $input->getArgument('id');
        $item = $store->load($id);

        if ($input->getOption('human')) {
            $output->write(HumanItemView::render($item), false, OutputInterface::OUTPUT_RAW);
            return self::SUCCESS;
        }

        $section = (string) $input->getOption('section');
        if ($section !== '') {
            $content = $item->section($section);
            $output->writeln($content === '' ? sprintf('(no "%s" section, or it is empty)', $section) : $content, OutputInterface::OUTPUT_RAW);

            return self::SUCCESS;
        }

        if ($input->getOption('json')) {
            $this->writeJson($output, ['item' => $item->toArray(), 'body' => $item->body]);

            return self::SUCCESS;
        }

        $raw = file_get_contents($store->itemPath($id));
        $output->write($raw === false ? '' : $raw, false, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }
}
