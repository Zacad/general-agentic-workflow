<?php

declare(strict_types=1);

namespace Workflow\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Workflow\Domain\Kind;
use Workflow\Domain\Item;
use Workflow\Domain\Status;
use Workflow\Domain\WorkflowException;
use Workflow\Support\Clock;
use Workflow\Support\ScopeOutput;

final class CloseCommand extends BaseCommand
{
    public function __construct()
    {
        parent::__construct('close');
    }

    protected function configure(): void
    {
        $this->setDescription('Close an item as done or cancelled.')
            ->addArgument('id', InputArgument::REQUIRED, 'Item ID.')
            ->addOption('status', null, InputOption::VALUE_REQUIRED, 'done or cancelled.', 'done')
            ->addOption('reason', null, InputOption::VALUE_REQUIRED, 'Reason for cancellation or closure.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Explicitly record an unverified exception when applicable.')
            ->addOption('confirmation', null, InputOption::VALUE_REQUIRED, 'Record the caller-supplied acceptance or external-gate confirmation.')
            ->addOption('direct', null, InputOption::VALUE_NONE, 'Record that direct close was explicitly requested.')
            ->addOption('run', null, InputOption::VALUE_REQUIRED, 'Authorize automated review acceptance using this run ID.')
            ->addOption('self-check', null, InputOption::VALUE_REQUIRED, 'Self-attested check text, or operation label for structured evidence.')
            ->addOption('checked-sha256', null, InputOption::VALUE_REQUIRED, 'Check-time SHA-256 for the single owned file.')
            ->addOption('evidence-text', null, InputOption::VALUE_REQUIRED, 'Structured self-check evidence as JSON.')
            ->addOption('evidence-file', null, InputOption::VALUE_REQUIRED, 'Read structured self-check JSON from this file.')
            ->addOption('json', null, InputOption::VALUE_NONE, 'Emit JSON.')
            ->setHelp(<<<'HELP'
For one owned file, --self-check declares a passing self-check and records the
text verbatim. Include the actual checker, checked-at time, environment,
method, result, outcome/criterion coverage, non-file state and meaningful
limits. Supply the actual check-time file hash with --checked-sha256.
The text is self-attested, not parsed or independent proof.

For richer evidence, use --evidence-text or --evidence-file with --self-check
as an operation label. Supply a JSON object with version, checker, checked_at,
environment, result, checks, snapshots, exclusions, non_file_state and limits.
Checks contain id, required, method, result, observed and covers; snapshots
identify file/absent/directory paths and check-time hashes or directory members.
Failed, blocked, unrun or incomplete attempts are recorded without closing.
The caller remains responsible for permissions and all applicable gates.
HELP);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $status = Status::tryFrom(strtolower((string) $input->getOption('status')));
        if ($status !== Status::Done && $status !== Status::Cancelled) {
            $output->writeln('<error>Invalid --status: use done or cancelled.</error>');

            return self::INVALID;
        }

        $id = (string) $input->getArgument('id');
        $reason = (string) $input->getOption('reason');
        $at = Clock::now();
        $store = $this->store($input);
        $force = (bool) $input->getOption('force');
        $confirmation = (string) $input->getOption('confirmation');
        $direct = (bool) $input->getOption('direct');

        $run = $input->getOption('run');
        $selfCheck = $input->getOption('self-check');
        $hash = $input->getOption('checked-sha256');
        $evidenceText = $input->getOption('evidence-text');
        $evidenceFile = $input->getOption('evidence-file');
        if ($selfCheck !== null || $hash !== null || $evidenceText !== null || $evidenceFile !== null) {
            if ($selfCheck === null || trim((string) $selfCheck) === '' || $status !== Status::Done
                || $run !== null || $force || $direct || $input->getOption('confirmation') !== null
                || (int) ($hash !== null) + (int) ($evidenceText !== null) + (int) ($evidenceFile !== null) !== 1) {
                $output->writeln('<error>Self-check requires --self-check and exactly one of --checked-sha256, --evidence-text or --evidence-file; it cannot combine with cancellation, --run, --force, --direct or --confirmation.</error>');
                return self::INVALID;
            }
            try {
                $structured = null;
                if ($evidenceFile !== null || $evidenceText !== null) {
                    if ($evidenceFile !== null) {
                        $evidenceText = @file_get_contents((string) $evidenceFile);
                        if ($evidenceText === false) {
                            throw new WorkflowException('Cannot read the supplied evidence file.');
                        }
                    }
                    try {
                        $object = json_decode((string) $evidenceText, flags: JSON_THROW_ON_ERROR);
                        if (!$object instanceof \stdClass) {
                            throw new WorkflowException('Structured self-check evidence must be a JSON object.');
                        }
                        $structured = json_decode((string) $evidenceText, true, flags: JSON_THROW_ON_ERROR);
                    } catch (\JsonException $exception) {
                        throw new WorkflowException('Invalid self-check evidence JSON: '.$exception->getMessage(), 0, $exception);
                    }
                }
                $result = $store->closeWithSelfCheck($id, (string) $selfCheck, $hash === null ? null : (string) $hash, $structured, $reason);
            } catch (WorkflowException $exception) {
                $output->writeln('Error: '.ScopeOutput::literal($exception->getMessage()), OutputInterface::OUTPUT_RAW);
                return self::FAILURE;
            }
            $this->refreshBoard($input, $output);
            if ($input->getOption('json')) {
                $this->writeJson($output, ['id' => $id] + $result);
            } elseif ($result['status'] === 'done') {
                $output->writeln('Closed '.ScopeOutput::literal($id).' with a self-attested self-check; not independent verification or user acceptance.', OutputInterface::OUTPUT_RAW);
            } else {
                $output->writeln('Recorded self-check '.ScopeOutput::literal($result['result']).'; '.ScopeOutput::literal($id).' remains open. Perform a fresh check before closing.', OutputInterface::OUTPUT_RAW);
            }
            return $result['status'] === 'done' ? self::SUCCESS : self::FAILURE;
        }
        if ($run !== null) {
            if ($status !== Status::Done || $force || $direct || $input->getOption('confirmation') !== null || trim($reason) === '') {
                $output->writeln('<error>Automated acceptance requires done and a nonblank --reason; --confirmation, --force and --direct are forbidden.</error>');
                return self::INVALID;
            }
            try {
                $event = $store->acceptReviewForRun($id, (string) $run, (string) $input->getOption('reason'));
            } catch (WorkflowException $exception) {
                $output->writeln('Error: '.ScopeOutput::literal($exception->getMessage()), OutputInterface::OUTPUT_RAW);
                return self::FAILURE;
            }
            $this->refreshBoard($input, $output);
            if ($input->getOption('json')) {
                $this->writeJson($output, ['id' => $id, 'status' => 'done', 'verified' => true, 'automated_acceptance' => $event]);
            } else {
                $output->writeln('Closed '.ScopeOutput::literal($id).' as done with automated acceptance by run '.ScopeOutput::literal($run).'.', OutputInterface::OUTPUT_RAW);
            }
            return self::SUCCESS;
        }

        $alreadyDone = false;
        $proofClassification = null;
        try {
            $verified = $store->close($id, $status, $reason, $at, $force, function (Item $current, string $reason) use ($status, $confirmation, $direct, &$alreadyDone): string {
                $alreadyDone = $current->status === Status::Done;
                if ($status === Status::Done && $current->kind !== Kind::Epic) {
                    $parts = [];
                    if (trim($confirmation) !== '') {
                        $parts[] = 'Accepted: '.$confirmation;
                    }
                    if ($direct) {
                        $parts[] = 'Direct close explicitly requested.';
                    }
                    if (trim($reason) !== '') {
                        $parts[] = 'Reason: '.$reason;
                    }
                    return implode("\n", $parts);
                }
                return $reason;
            }, $proofClassification);
        } catch (WorkflowException $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return self::FAILURE;
        }

        $this->refreshBoard($input, $output);

        if ($input->getOption('json')) {
            $this->writeJson($output, ['id' => $id, 'status' => $status->value, 'verified' => $verified]);

            return self::SUCCESS;
        }

        $output->writeln(sprintf('Closed %s as %s', $id, $status->value));

        $store = $this->store($input);
        $openChildren = [];
        $uncheckedChildren = false;
        foreach ($store->ids() as $candidateId) {
            try {
                $candidate = $store->load($candidateId);
            } catch (WorkflowException) {
                $uncheckedChildren = true;
                continue;
            }
            if ($candidate->parent === $id && $candidate->status->isOpen()) {
                $openChildren[] = $candidate->id;
            }
        }

        if ($uncheckedChildren) {
            $output->writeln('<comment>warning: child status was not fully checked because some legacy records could not be loaded; run "workflow validate".</comment>');
        }

        if ($openChildren !== []) {
            $output->writeln(sprintf(
                '<comment>warning: children still open: %s</comment>',
                implode(', ', $openChildren),
            ));
        }

        if ($status === Status::Done && !$verified) {
            $detail = $alreadyDone ? 'existing completed history; no new verification'
                : ($force ? 'explicit forced exception' : 'ordinary unverified completion');
            $output->writeln('<comment>warning: closed done without a current verifier receipt ('.$detail.').</comment>');
        }
        if ($proofClassification === 'stale') {
            $output->writeln('<comment>warning: recorded verification is stale or does not match the current receipt.</comment>');
        } elseif ($proofClassification === 'malformed') {
            $output->writeln('<comment>warning: recorded verification metadata is malformed or unconfirmed.</comment>');
        } elseif ($proofClassification === 'future') {
            $output->writeln('<comment>warning: recorded verification is in the future and unconfirmed; the local clock could be wrong.</comment>');
        }
        $output->writeln('<comment>Honor applicable user, host, review and external restrictions.</comment>');

        if ($status === Status::Done && trim($store->load($id)->section('Design')) === '') {
            $output->writeln('<comment>warning: closed done without a design; create a new follow-up item if material work is needed.</comment>');
        }

        if ($status === Status::Cancelled && trim($reason) === '') {
            $output->writeln('<comment>warning: cancellation has no reason.</comment>');
        }

        return self::SUCCESS;
    }

}
