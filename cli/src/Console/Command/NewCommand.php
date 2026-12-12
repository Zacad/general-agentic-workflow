<?php

declare(strict_types=1);

namespace Workflow\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Workflow\Domain\Item;
use Workflow\Domain\Kind;
use Workflow\Domain\Phase;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Support\Clock;

final class NewCommand extends BaseCommand
{
    public function __construct()
    {
        parent::__construct('new');
    }

    protected function configure(): void
    {
        $this->setDescription('Create a draft work item.')
            ->addArgument('title', InputArgument::REQUIRED, 'Item title.')
            ->addOption('kind', null, InputOption::VALUE_REQUIRED, 'epic, task or subtask.', Kind::Task->value)
            ->addOption('parent', null, InputOption::VALUE_REQUIRED, 'Parent item ID (or none).')
            ->addOption('phase', null, InputOption::VALUE_REQUIRED, 'plan, explore, design, implement or verify.', Phase::Plan->value)
            ->addOption('priority', null, InputOption::VALUE_REQUIRED, 'Priority number; lower is sooner.', '2')
            ->addOption('outcome', null, InputOption::VALUE_REQUIRED, 'One-sentence observable outcome.')
            ->addOption('routine', null, InputOption::VALUE_NONE, 'Create a self-declared routine task or subtask; not approval or permission.')
            ->addOption('acceptance', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Acceptance criterion (repeatable).')
            ->addOption('standalone-reason', null, InputOption::VALUE_REQUIRED, 'Why a parentless task stands alone.')
            ->addOption('owns', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Owned path (repeatable).')
            ->addOption('depends', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, 'Dependency ID (repeatable).')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $this->store($input);

        $kind = Kind::tryFrom(strtolower((string) $input->getOption('kind')));
        if ($kind === null) {
            $output->writeln('<error>Invalid --kind: use epic, task or subtask.</error>');

            return self::INVALID;
        }

        $phase = Phase::tryFrom(strtolower((string) $input->getOption('phase')));
        if ($phase === null) {
            $output->writeln('<error>Invalid --phase: use plan, explore, design, implement or verify.</error>');

            return self::INVALID;
        }

        $parent = trim((string) $input->getOption('parent'));
        if (in_array($parent, ['', 'none', '-'], true)) {
            $parent = null;
        }

        $depends = array_values(array_filter(array_map('trim', $input->getOption('depends'))));
        $routine = (bool) $input->getOption('routine');
        $title = trim((string) $input->getArgument('title'));
        $outcomeOption = $input->getOption('outcome');
        $outcome = trim((string) $outcomeOption);
        $derivedOutcome = $routine && $outcomeOption === null;
        if ($routine && ($title === '' || (!$derivedOutcome && $outcome === ''))) {
            $output->writeln('<error>Routine creation requires a nonblank title and, when supplied, a nonblank outcome.</error>');
            return self::INVALID;
        }
        if ($derivedOutcome) {
            $outcome = $title;
        }

        $now = Clock::now();
        $body = "## Plan\n\n## Design\n\n## Progress\n";

        $item = new Item(
            id: $store->nextId($kind),
            kind: $kind,
            parent: $parent,
            title: $title,
            status: Status::Draft,
            phase: $phase,
            priority: (int) $input->getOption('priority'),
            dependsOn: $depends,
            owns: array_values(array_filter(array_map('trim', $input->getOption('owns')))),
            artifacts: [],
            approval: null,
            lastResult: null,
            verifiedAt: null,
            created: $now,
            updated: $now,
            outcome: $outcome,
            scopeIn: [],
            scopeOut: [],
            acceptance: array_values(array_filter(array_map('trim', $input->getOption('acceptance')), static fn (string $value): bool => $value !== '')),
            body: $body,
        );

        $standaloneReason = trim((string) $input->getOption('standalone-reason'));
        if ($standaloneReason !== '') {
            $item->extra['standalone_reason'] = $standaloneReason;
        }
        if ($derivedOutcome) {
            $item->extra['outcome_source'] = 'derived from caller-supplied title';
        }

        try {
            if ($routine) {
                $store->createRoutine($item);
            } else {
                $store->create($item);
            }
        } catch (WorkflowException $exception) {
            $output->writeln($exception->getMessage(), OutputInterface::OUTPUT_RAW);

            return self::INVALID;
        }
        $this->refreshBoard($input, $output);

        if ($input->getOption('json')) {
            $result = ['id' => $item->id, 'status' => $item->status->value, 'path' => $store->itemPath($item->id)];
            if ($routine) {
                $result['routine_assessment'] = 'current; not approval or permission';
                $result['outcome_source'] = $derivedOutcome ? 'derived from caller-supplied title' : 'caller-supplied outcome';
            }
            $this->writeJson($output, $result);

            return self::SUCCESS;
        }

        $output->writeln(sprintf('Created %s (%s) at .workflow/items/%s/item.md', $item->id, $item->kind->value, $item->id));
        if ($routine) {
            if ($derivedOutcome) {
                $output->writeln('Outcome derived from caller-supplied title; no acceptance criterion was invented.');
            }
            $output->writeln('Routine assessment recorded: not approval or permission. Follow any applicable independent or review gates.');
            $output->writeln('An available self-check route records self-attested evidence and a check-time hash with workflow close --self-check and --checked-sha256.');
            return self::SUCCESS;
        }
        $output->writeln('Next: fill outcome/scope/acceptance, then run "workflow approve '.$item->id.'".');

        return self::SUCCESS;
    }
}
