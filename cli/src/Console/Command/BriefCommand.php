<?php

declare(strict_types=1);

namespace Workflow\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Workflow\Domain\Item;
use Workflow\Read\ProjectView;
use Workflow\Support\Text;
use Workflow\Support\ScopeOutput;

final class BriefCommand extends BaseCommand
{
    public function __construct()
    {
        parent::__construct('brief');
    }

    protected function configure(): void
    {
        $this->setDescription('Print a bounded delegation packet for one item.')
            ->addArgument('id', InputArgument::REQUIRED, 'Item ID.')
            ->addOption('for', null, InputOption::VALUE_REQUIRED, 'orchestrator, explorer, worker or verifier.', 'worker')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $store = $this->store($input);
        $view = $this->view($input);
        $items = $view->items();
        $item = $store->load((string) $input->getArgument('id'));

        $role = strtolower((string) $input->getOption('for'));
        if (!in_array($role, ['orchestrator', 'explorer', 'worker', 'verifier'], true)) {
            $output->writeln('<error>Invalid --for: use orchestrator, explorer, worker or verifier.</error>');

            return self::INVALID;
        }

        // Packet access does not confer permission or resolve ownership.
        if ($role === 'worker') {
            $reason = $view->workerBlockReason($item, $items);
            if ($reason !== null) {
                $hint = match (true) {
                    str_starts_with($reason, 'stale routine assessment') => 'Check the request, effects and gates; if still routine, run "workflow set '.$item->id.' --reassess".',
                    str_starts_with($reason, 'malformed routine assessment') => 'Inspect and resolve the malformed routine metadata.',
                    str_starts_with($reason, 'waits on ') => 'Resolve the listed dependencies before dispatch.',
                    str_contains($reason, 'design approval'), $reason === 'design not approved' => 'workflow design '.$item->id.' --approve',
                    default => 'Follow the applicable scope approval process.',
                };
                if ($input->getOption('json')) {
                    $this->writeJson($output, [
                        'is_refusal' => true,
                        'item' => $item->id,
                        'reason' => $reason,
                        'hint' => $hint,
                    ]);
                } else {
                    $output->writeln(sprintf(
                        '<error>%s is blocked for a worker: %s. %s</error>',
                        $item->id,
                        $reason,
                        $hint,
                    ));
                }

                return self::INVALID;
            }
        }

        $packet = $this->packet($item, $items, $role, $view);
        $packet['routine_assessment'] = $view->routineLabel($item);
        $packet['plan_advisory'] = $packet['plan'] === '' && $item->status->isOpen()
            ? 'no Plan recorded; this is advisory, not a CLI prerequisite for delegation; applicable requirements may still apply.' : null;
        $packet['epic_design_advisory'] = $item->kind->value === 'epic' && $item->status->isOpen()
            && in_array($item->phase->value, ['implement', 'verify'], true) && $packet['design'] === ''
            ? 'no epic Design recorded; assess whether a scope map is useful or required by applicable instructions.' : null;
        if ($role === 'worker') {
            $packet['coordination_notice'] = 'Packet access is not permission; honor applicable user, host, external and run restrictions.';
            $packet['active_overlaps'] = $view->overlapsWithActive($item, $items);
            $packet['ownership_notice'] = 'Check actual writers, including dependency-ordered work; overlap warnings are not locks.';
            $packet['history_warnings'] = $view->historyWarnings($item);
        }
        if ($input->getOption('json')) {
            $this->writeJson($output, $packet);
        } else {
            $this->writeText($output, $packet);
        }

        return self::SUCCESS;
    }

    /**
     * @param array<string, Item> $items
     *
     * @return array<string, mixed>
     */
    private function packet(Item $item, array $items, string $role, ProjectView $view): array
    {
        $parent = $item->parent !== null ? ($items[$item->parent] ?? null) : null;
        $parentDesign = $parent?->section('Design') ?? '';
        // A delegation packet is not the persisted Item: new metadata must not
        // silently become role input, especially for an independent verifier.
        $packet = [
            'item' => [
                'id' => $item->id,
                'kind' => $item->kind->value,
                'parent' => $item->parent,
                'title' => $item->title,
                'status' => $item->status->value,
                'phase' => $item->phase->value,
                'priority' => $item->priority,
                'depends_on' => $item->dependsOn,
                'owns' => $item->owns,
                'artifacts' => $item->artifacts,
                'outcome' => $item->outcome,
                'scope' => ['in' => $item->scopeIn, 'out' => $item->scopeOut],
                'acceptance' => $item->acceptance,
            ],
            'role' => $role,
            'approval' => $view->malformedApproval($item, 'approval') ? 'MALFORMED (inspect recorded approval)' : $this->approvalLabel($item),
            'design_approval' => $view->malformedApproval($item, 'design_approval') ? 'MALFORMED (inspect recorded approval)' : $this->designApprovalLabel($item),
            'approval_provenance' => $item->approval?->provenance,
            'design_approval_provenance' => $item->designApproval?->provenance,
            'dependencies' => $this->dependencyLines($item, $items),
            'upstream_artifacts' => $this->upstreamArtifacts($item, $items),
            'plan' => $item->section('Plan'),
            'design' => $item->designSections()[0] ?? '',
            'design_sections' => $item->designSections(),
            'parent_design' => $parentDesign,
            'decisions' => $item->section('Decisions'),
            'deliverable_paths' => $item->owns,
        ] + ProjectView::designAdvisory($item);

        if ($item->parent !== null) {
            $packet['parent_design_present'] = trim($parentDesign) !== '';
        }
        $events = array_values(array_filter($item->automatedEvents ?? [], static fn (array $event): bool => $event['action'] === 'decide'));
        if ($events !== []) {
            $packet['automated_decisions'] = $events;
        }

        if ($role === 'explorer') {
            $packet['output_target'] = '.workflow/items/'.$item->id.'/outputs/';
        }

        if ($role !== 'verifier' && $item->lastResult !== null) {
            $receipt = $item->lastResult;
            $lastResult = [
                'role' => in_array($receipt['role'] ?? null, ['orchestrator', 'explorer', 'worker', 'verifier'], true)
                    ? $receipt['role'] : '?',
                'status' => in_array($receipt['status'] ?? null, ['done', 'blocked', 'needs-decision', 'failed'], true)
                    ? $receipt['status'] : '?',
                'finding' => Text::truncate(is_string($receipt['finding'] ?? null) ? $receipt['finding'] : '', 100),
            ];

            // The receipt's decision is sanctioned delegation input, unlike
            // unknown receipt keys; omit the non-contractual "none" value.
            $decision = is_string($receipt['decision'] ?? null) ? Text::truncate($receipt['decision'], 100) : '';
            if ($decision !== '' && $decision !== 'none') {
                $lastResult['decision'] = $decision;
            }

            $packet['item']['last_result'] = $lastResult;
        }

        return $packet;
    }

    /**
     * @param array<string, mixed> $packet
     */
    private function writeText(OutputInterface $output, array $packet): void
    {
        $item = $packet['item'];
        $role = $packet['role'];
        $plan = $packet['plan'];
        $design = $packet['design'];

        $output->writeln(sprintf('%s · %s', $item['id'], $item['title']), OutputInterface::OUTPUT_RAW);
        $output->writeln(sprintf(
            'kind: %s · status: %s · phase: %s · priority: %d · role: %s',
            $item['kind'],
            $item['status'],
            $item['phase'],
            $item['priority'],
            $role,
        ), OutputInterface::OUTPUT_RAW);
        $output->writeln('routine_assessment: '.$packet['routine_assessment'], OutputInterface::OUTPUT_RAW);
        if (isset($packet['coordination_notice'])) {
            $output->writeln('notice: '.$packet['coordination_notice'], OutputInterface::OUTPUT_RAW);
            $output->writeln('active overlaps: '.Text::inlineList($packet['active_overlaps']), OutputInterface::OUTPUT_RAW);
            $output->writeln('notice: '.$packet['ownership_notice'], OutputInterface::OUTPUT_RAW);
            foreach ($packet['history_warnings'] as $warning) {
                $output->writeln('warning: '.$warning, OutputInterface::OUTPUT_RAW);
            }
        }
        $output->writeln('design_presence: '.$packet['design_presence'], OutputInterface::OUTPUT_RAW);
        if ($packet['implementation_start_warning'] !== null) {
            $output->writeln('warning: '.$packet['implementation_start_warning'], OutputInterface::OUTPUT_RAW);
        }
        $output->writeln(sprintf(
            'parent: %s · approval: %s · design_approval: %s',
            $item['parent'] ?? 'none',
            $packet['approval'],
            $packet['design_approval'],
        ), OutputInterface::OUTPUT_RAW);
        foreach (['approval', 'design_approval'] as $name) {
            if ($packet[$name] !== 'none') {
                $source = $packet[$name.'_provenance'];
                $output->writeln($name.' source: '.($source === null ? 'legacy/unspecified' : 'automated run '.$source['run_id']), OutputInterface::OUTPUT_RAW);
            }
        }
        $output->writeln(sprintf(
            'depends: %s · owns: %s',
            Text::inlineList($packet['dependencies']),
            Text::inlineList($packet['deliverable_paths']),
        ), OutputInterface::OUTPUT_RAW);
        $output->writeln('outcome: '.($item['outcome'] !== '' ? $item['outcome'] : '(not set)'), OutputInterface::OUTPUT_RAW);
        $output->writeln('scope in: '.Text::inlineList($item['scope']['in']), OutputInterface::OUTPUT_RAW);
        $output->writeln('scope out: '.Text::inlineList($item['scope']['out']), OutputInterface::OUTPUT_RAW);

        if ($item['acceptance'] !== []) {
            $output->writeln('acceptance:');
            foreach ($item['acceptance'] as $index => $criterion) {
                $output->writeln(sprintf('  %d. %s', $index + 1, $criterion), OutputInterface::OUTPUT_RAW);
            }
        } else {
            $output->writeln('acceptance: (not set)');
        }

        $output->writeln('plan:');
        if ($plan === '') {
            $output->writeln('  (not written yet)');
        } else {
            foreach (preg_split('/\R/u', $plan) ?: [] as $line) {
                $output->writeln('  '.$line, OutputInterface::OUTPUT_RAW);
            }
        }

        if ($packet['plan_advisory'] !== null) {
            $output->writeln('warning: '.$packet['plan_advisory'], OutputInterface::OUTPUT_RAW);
        }

        if ($packet['parent_design'] !== '') {
            $output->writeln('parent design:');
            foreach (preg_split('/\R/u', $packet['parent_design']) ?: [] as $line) {
                $output->writeln('  '.$line, OutputInterface::OUTPUT_RAW);
            }
        } elseif ($item['parent'] !== null) {
            $output->writeln('<comment>warning: parent '.$item['parent'].' has no recorded Design; the canonical scope map is missing</comment>');
        }

        $output->writeln('design:');
        if ($design === '') {
            $output->writeln('  (not written yet)');
        } else {
            foreach (preg_split('/\R/u', $design) ?: [] as $line) {
                $output->writeln('  '.$line, OutputInterface::OUTPUT_RAW);
            }
        }

        foreach (array_slice($packet['design_sections'], 1) as $index => $section) {
            $output->writeln('additional design section '.($index + 2).':', OutputInterface::OUTPUT_RAW);
            $output->writeln($section === '' ? '  (empty)' : '  '.str_replace("\n", "\n  ", $section), OutputInterface::OUTPUT_RAW);
        }

        if ($packet['epic_design_advisory'] !== null) {
            $output->writeln('warning: '.$packet['epic_design_advisory'], OutputInterface::OUTPUT_RAW);
        }

        if (isset($packet['output_target'])) {
            $output->writeln('write: '.$packet['output_target'].' (one focused research artifact)');
        }

        if ($item['artifacts'] !== []) {
            $output->writeln('artifacts:');
            foreach ($item['artifacts'] as $artifact) {
                $output->writeln('  - '.$artifact, OutputInterface::OUTPUT_RAW);
            }
        }

        if ($packet['decisions'] !== '') {
            $output->writeln('decisions:');
            foreach (preg_split('/\R/u', $packet['decisions']) ?: [] as $line) {
                $output->writeln('  '.$line, OutputInterface::OUTPUT_RAW);
            }
        }
        foreach ($packet['automated_decisions'] ?? [] as $event) {
            $output->writeln('automated decision: '.ScopeOutput::literal($event), OutputInterface::OUTPUT_RAW);
        }

        if ($packet['upstream_artifacts'] !== []) {
            $output->writeln('upstream artifacts:');
            foreach ($packet['upstream_artifacts'] as $id => $paths) {
                $output->writeln(sprintf('  %s: %s', $id, implode(', ', $paths)), OutputInterface::OUTPUT_RAW);
            }
        }

        if (isset($item['last_result'])) {
            $receipt = $item['last_result'];
            $line = sprintf(
                'last result: %s · %s — %s',
                $receipt['role'],
                $receipt['status'],
                $receipt['finding'],
            );
            if (isset($receipt['decision'])) {
                $line .= ' · decision: '.$receipt['decision'];
            }
            $output->writeln($line, OutputInterface::OUTPUT_RAW);
        }

        if ($role === 'verifier') {
            $output->writeln('producer claim: omitted; derive expectations from the criteria and artifacts.');
        }

        $output->writeln('return: one receipt (status, finding, artifacts, decision, next)');
    }

    private function approvalLabel(Item $item): string
    {
        if ($item->approval === null) {
            return 'none';
        }

        if ($item->hasStaleApproval()) {
            return 'STALE (recorded approval does not cover current scope)';
        }

        return sprintf('current (%s, %s)', $item->approval->by, $item->approval->at);
    }

    private function designApprovalLabel(Item $item): string
    {
        if ($item->designApproval === null) {
            return 'none';
        }

        if ($item->hasStaleDesignApproval()) {
            return 'STALE (recorded approval does not cover current Design)';
        }

        return sprintf('current (%s, %s)', $item->designApproval->by, $item->designApproval->at);
    }

    /**
     * @param array<string, Item> $items
     *
     * @return list<string>
     */
    private function dependencyLines(Item $item, array $items): array
    {
        $lines = [];
        foreach ($item->dependsOn as $dependencyId) {
            $dependency = $items[$dependencyId] ?? null;
            $lines[] = $dependency === null
                ? $dependencyId.' (missing)'
                : $dependencyId.' ('.$dependency->status->value.')';
        }

        return $lines;
    }

    /**
     * @param array<string, Item> $items
     *
     * @return array<string, list<string>>
     */
    private function upstreamArtifacts(Item $item, array $items): array
    {
        $upstream = [];
        foreach ($item->dependsOn as $dependencyId) {
            $dependency = $items[$dependencyId] ?? null;
            if ($dependency !== null && $dependency->artifacts !== []) {
                $upstream[$dependencyId] = $dependency->artifacts;
            }
        }

        return $upstream;
    }
}
