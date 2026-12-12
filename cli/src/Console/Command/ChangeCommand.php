<?php

declare(strict_types=1);

namespace Workflow\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Workflow\Domain\Item;
use Workflow\Support\ChangeDetector;

final class ChangeCommand extends BaseCommand
{
    private const CAVEAT = 'Literal categories do not determine authorization, actual scope reduction, or applicable external or run gates. If approval is required, optional full or delta approval remains available subject to its rules.';
    private const UNAVAILABLE = 'Comparison unavailable: approval or a comparable snapshot is missing or inconsistent. A matching reconstructed hash cannot prove complete history. If approval is required, obtain applicable review; delta remains technically available for missing snapshots, not permission to bypass required review.';

    public function __construct()
    {
        parent::__construct('change');
    }

    protected function configure(): void
    {
        $this->setDescription('Detect and classify changes since last approval.')
            ->addArgument('id', InputArgument::REQUIRED, 'Item ID.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $id = (string) $input->getArgument('id');

        try {
            $item = $this->store($input)->load($id);
        } catch (\Exception $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return self::INVALID;
        }

        $detector = new ChangeDetector();
        $changes = $detector->detect($item, $item->lastApprovedScope);
        $comparable = $this->hasComparableSnapshot($item);
        $changed = $changes['material'] !== [] || $changes['non_material'] !== [];
        $uncertain = !$comparable || (!$changed && $item->hasStaleApproval());
        $summary = $uncertain ? self::UNAVAILABLE : ($changed ? 'Literal differences detected; inspect changes and applicable requirements.' : 'No literal differences detected; this is not approval or permission.');
        $recommendation = $uncertain ? 'comparison-unavailable' : ($changed ? 'inspect-changes' : 'no-literal-changes');

        if ($input->getOption('json')) {
            $this->writeJson($output, [
                'id' => $id,
                'has_approval' => $item->approval !== null,
                'has_material' => $changes['has_material'],
                'material' => $changes['material'],
                'non_material' => $changes['non_material'],
                'summary' => $summary,
                'recommendation' => $recommendation,
                'comparison_available' => !$uncertain,
                'caveat' => self::CAVEAT,
            ]);

            return self::SUCCESS;
        }

        if ($uncertain) {
            $output->writeln(sprintf('Item %s: %s', $id, self::UNAVAILABLE));
            $output->writeln(self::CAVEAT);

            return self::SUCCESS;
        }

        if (!$changed) {
            $output->writeln(sprintf('No literal differences detected for %s; this is not approval or permission.', $id));
            $output->writeln(self::CAVEAT);

            return self::SUCCESS;
        }

        $output->writeln(sprintf('Changes for %s since last approval:', $id));
        $output->writeln('');

        if ($changes['material'] !== []) {
            $output->writeln('<comment>Material literal changes:</comment>');
            foreach ($changes['material'] as $change) {
                $output->writeln('  • '.$change);
            }
            $output->writeln('');
        }

        if ($changes['non_material'] !== []) {
            $output->writeln('<info>Non-material literal changes:</info>');
            foreach ($changes['non_material'] as $change) {
                $output->writeln('  • '.$change);
            }
            $output->writeln('');
        }

        $output->writeln(self::CAVEAT);
        $output->writeln('Recommendation: inspect-changes.');

        return self::SUCCESS;
    }

    private function hasComparableSnapshot(Item $item): bool
    {
        if ($item->approval === null || $item->lastApprovedScope === null) {
            return false;
        }

        // The snapshot predates kind tracking and does not hash ownership.
        // A mismatch proves uncertainty; a match cannot prove complete history.
        $snapshot = $item->lastApprovedScope;
        $previous = clone $item;
        $previous->outcome = $snapshot['outcome'];
        $previous->scopeIn = $snapshot['scope_in'];
        $previous->scopeOut = $snapshot['scope_out'];
        $previous->acceptance = $snapshot['acceptance'];
        $previous->dependsOn = $snapshot['depends_on'];
        $previous->title = $snapshot['title'];
        $previous->parent = $snapshot['parent'];

        return hash_equals($item->approval->hash, $previous->scopeHash());
    }
}
