<?php

declare(strict_types=1);

namespace Workflow\Console\Command;

use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Workflow\Board\BoardWriter;
use Workflow\Store\ItemStore;
use Workflow\Store\ProjectInitializer;

final class InstallCommand extends BaseCommand
{
    private const SKIP = [
        '.git',
        '.workflow',
        'vendor',
        'tools',
        'var',
        '.phpunit.cache',
    ];

    /** Delimiters of the kit-managed block inside root AGENTS.md. */
    private const KIT_END = '<!-- END KIT WORKFLOW RULES -->';

    public function __construct()
    {
        parent::__construct('install');
    }

    protected function configure(): void
    {
        $this->setDescription('Copy the workflow kit into a target project and initialize it.')
            ->addArgument('target', InputArgument::REQUIRED, 'Target project directory.')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Project name for the templates.')
            ->addOption('force', null, InputOption::VALUE_NONE, 'Refresh ordinary kit files; preserve root documents and workflow records.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $kitRoot = realpath(dirname(__DIR__, 4));
        if ($kitRoot === false) {
            $output->writeln('<error>Cannot locate the kit root.</error>');

            return self::FAILURE;
        }

        $target = (string) $input->getArgument('target');
        if (!str_starts_with($target, '/')) {
            $target = (getcwd() ?: '.').'/'.$target;
        }

        try {
            $targetPath = $this->resolveTarget($target);
        } catch (\RuntimeException $exception) {
            $output->writeln('<error>'.$exception->getMessage().'</error>');

            return self::INVALID;
        }

        if ($targetPath === $kitRoot) {
            $output->writeln('<error>Target is the kit root; choose another directory.</error>');

            return self::INVALID;
        }

        if ($this->contains($kitRoot, $targetPath)) {
            $output->writeln('<error>Target must be outside the kit root.</error>');

            return self::INVALID;
        }

        if ($this->contains($targetPath, $kitRoot)) {
            $output->writeln('<error>Target cannot be a parent of the kit root.</error>');

            return self::INVALID;
        }

        if (!is_dir($targetPath) && !mkdir($targetPath, 0777, true) && !is_dir($targetPath)) {
            $output->writeln(sprintf('<error>Cannot create target: %s</error>', $targetPath));

            return self::FAILURE;
        }

        $force = (bool) $input->getOption('force');
        $copied = [];
        $skipped = [];

        if ($force) {
            $output->writeln('  --force refreshes ordinary files and may replace customizations; target-only files may be stale. Review host customizations and the AGENTS.md replacement region before force; marker checks can miss malformed markers.');
        }
        try {
            // Only a validated managed block can be refreshed.
            $agents = $this->refreshAgentsContract($kitRoot, $targetPath, $force, $copied, $skipped);

            foreach (['README.md', 'LICENSE'] as $file) {
                $source = $kitRoot.'/'.$file;
                $this->copyFile($source, $targetPath.'/'.$file, false, $copied, $skipped);
            }

            foreach (['.agents', 'docs', 'cli'] as $directory) {
                $source = $kitRoot.'/'.$directory;
                if (is_link($source) || is_dir($source)) {
                    $this->copyTree($source, $targetPath.'/'.$directory, $force, $copied, $skipped);
                } else {
                    $skipped[] = $targetPath.'/'.$directory;
                }
            }

            $initializer = new ProjectInitializer($kitRoot.'/cli/templates');
            $created = $initializer->initialize($targetPath, $input->getOption('name'));
        } catch (\Throwable $exception) {
            $output->writeln('<error>Installation failed: '.$exception->getMessage().'</error>');
            $output->writeln('Earlier writes may remain; inspect and reconcile the target before retrying. No rollback was performed.');

            return self::FAILURE;
        }

        $output->writeln(sprintf('Scaffold copied into %s', $targetPath));
        $output->writeln(sprintf('  copied %d files, skipped %d existing files or unsafe paths', count($copied), count($skipped)));
        foreach ($skipped as $path) {
            $output->writeln('  held or preserved '.$path);
        }
        foreach ($created as $path) {
            $output->writeln('  created '.$path);
        }

        try {
            $board = (new BoardWriter())->write(new ItemStore($targetPath));
            $output->writeln('  created '.$board);
        } catch (\Throwable $exception) {
            $output->writeln('<comment>warning: board not created: '.$exception->getMessage().'</comment>');
        }

        $workflowBin = $targetPath.'/cli/bin/workflow';
        if (in_array($workflowBin, $copied, true)) {
            @chmod($workflowBin, 0755);
        }

        $this->registerOpenCodeAgents($kitRoot, $targetPath, $output);

        $output->writeln('');
        $output->writeln('Next steps:');
        match ($agents) {
            'created' => $output->writeln('  AGENTS.md installed as copied; no manual merge is needed for this contract.'),
            'refreshed' => $output->writeln('  Refreshed the marker-delimited AGENTS.md section; host text outside it was preserved.'),
            'already-current' => $output->writeln('  AGENTS.md managed section is already current; no manual merge is needed for that section.'),
            'different' => $output->writeln('  AGENTS.md managed section differs and was preserved; review a refresh or manual merge. Mixed versions may remain.'),
            'manual' => $output->writeln('  AGENTS.md markers are missing or ambiguous; the contract is incomplete. Preserve the file and obtain a reviewed manual merge before affected dispatch.'),
            default => $output->writeln('  AGENTS.md is held or its source is invalid; installation is incomplete. Resolve the contract with the responsible authority before affected dispatch.'),
        };
        $output->writeln('  Review actual host customizations and semantic conflicts; marker checks do not establish compatibility or permissions.');
        if ($force) {
            $output->writeln('  --force may have replaced ordinary customized files; target-only files may be stale. Force is not a general-purpose merge.');
        } elseif ($skipped !== []) {
            $output->writeln('  Add-only installation preserves existing files; mixed versions may remain. Review a refresh where needed.');
        }
        $output->writeln('  Existing OpenCode configs are never overwritten.');
        $output->writeln(sprintf('  Review %s/docs/install.md first.', $targetPath));
        $output->writeln('  Skills under .agents/skills/ are auto-discovered; no skills entry is needed.');
        $output->writeln('  Expected: workflow-orchestrator primary/default; workflow-explorer, workflow-worker and workflow-verifier subagents.');
        $output->writeln('  Reload OpenCode and check the catalog if available; catalog results are advisory, not a paid LLM proof or permission.');
        $bin = escapeshellarg($targetPath.'/cli/bin/workflow');
        $project = escapeshellarg($targetPath);
        $output->writeln(sprintf('  cd %s && composer install --no-dev', escapeshellarg($targetPath.'/cli')), OutputInterface::OUTPUT_RAW);
        $output->writeln(sprintf('  Use ./cli/bin/workflow from the target or %s (optionally add %s to PATH):', $bin, escapeshellarg($targetPath.'/cli/bin')), OutputInterface::OUTPUT_RAW);
        $output->writeln(sprintf('    %s --project %s validate', $bin, $project), OutputInterface::OUTPUT_RAW);
        $output->writeln(sprintf('  Refresh the derived board after manual edits: %s --project %s board', $bin, $project), OutputInterface::OUTPUT_RAW);

        return $agents === 'held' ? self::FAILURE : self::SUCCESS;
    }

    /**
     * Refresh the kit-managed section of root AGENTS.md in place.
     *
     * A fresh target gets the kit file verbatim. An existing host file is
     * overwritten only under --force AND only when both the kit and host file
     * carry the managed markers; the host's text before the BEGIN marker and
     * after the END marker is preserved untouched. A marker-free host file is
     * never rewritten — it needs a reviewed manual merge. Links and type
     * collisions are held, matching the ordinary copy guards.
     *
     * @return 'created'|'refreshed'|'already-current'|'different'|'manual'|'held'
     */
    private function refreshAgentsContract(string $kitRoot, string $targetPath, bool $force, array &$copied, array &$skipped): string
    {
        $source = $kitRoot.'/AGENTS.md';
        $destination = $targetPath.'/AGENTS.md';

        if (is_link($source) || !is_file($source)) {
            if (file_exists($destination) || is_link($destination)) {
                $skipped[] = $destination;
            }

            return 'held';
        }
        if (is_link($destination) || (file_exists($destination) && !is_file($destination))) {
            $skipped[] = $destination;

            return 'held';
        }

        $kitContents = @file_get_contents($source);
        if ($kitContents === false || ($kitRegion = $this->managedRegion($kitContents)) === null) {
            $skipped[] = $destination;

            return 'held';
        }

        // Fresh install: copy the validated kit file verbatim.
        if (!file_exists($destination)) {
            if (!@copy($source, $destination)) {
                throw new \RuntimeException(sprintf('Cannot copy AGENTS.md to %s', $destination));
            }
            $copied[] = $destination;

            return 'created';
        }

        $targetContents = @file_get_contents($destination);
        if ($targetContents === false) {
            $skipped[] = $destination;
            return 'held';
        }
        $targetRegion = $this->managedRegion($targetContents);
        if ($targetRegion === null) {
            $skipped[] = $destination;
            return 'manual';
        }
        if ($kitRegion[2] === $targetRegion[2]) {
            return 'already-current';
        }
        if (!$force) {
            $skipped[] = $destination;
            return 'different';
        }
        $merged = substr($targetContents, 0, $targetRegion[0]).$kitRegion[2].substr($targetContents, $targetRegion[1]);
        if (@file_put_contents($destination, $merged) === false) {
            throw new \RuntimeException(sprintf('Cannot write AGENTS.md at %s', $destination));
        }
        $copied[] = $destination;

        return 'refreshed';
    }

    /** @return array{int, int, string}|null Byte offsets and complete block. */
    private function managedRegion(string $contents): ?array
    {
        // Inspect every comment opening independently, even on the same line.
        // Only a single exact BEGIN followed by a single exact END is safe.
        // The bounded marker guard cannot identify every malformed comment.
        // Unrelated comments (for example BEGIN KITTEN) remain refreshable.
        preg_match_all('/(?=<!-{0,2})/', $contents, $openings, PREG_OFFSET_CAPTURE);
        $state = 'before';
        $start = null;
        $end = null;
        foreach ($openings[0] as [, $offset]) {
            $line = substr($contents, $offset, strcspn($contents, "\r\n", $offset));
            preg_match('/^<!-*[ \t]*(BEGIN|BEGI|BEG|BE|B|END|EN|E)(?:[ \t]+|(?=KIT))(.*)$/i', $line, $candidate);
            $payload = explode('-->', $candidate[2] ?? substr($line, 2), 2)[0];
            $compact = preg_replace('/[^A-Z0-9]/', '', strtoupper($payload));
            $canonical = 'KITWORKFLOWRULES';
            $boundedCandidate = false;
            if (preg_match('/^<!-*[ \t]*([A-Za-z0-9]{1,6})[ \t]+(.*)$/D', $line, $parts)) {
                $direction = strtoupper($parts[1]);
                $fullPayload = explode('-->', $parts[2], 2)[0];
                $normalizedPayload = preg_replace('/[^A-Z0-9]/', '', strtoupper($fullPayload));
                $boundedCandidate = (levenshtein($direction, 'BEGIN') <= 1 || levenshtein($direction, 'END') <= 1)
                    && str_starts_with($normalizedPayload, 'KITWORKFLOW');
            }
            // Detect near-complete marker text even when the direction is
            // malformed or missing. Bound the scan and edit distance; a
            // marker-like comment is held, not treated as an exact delimiter.
            $nearMarker = false;
            $markerLength = strlen($canonical);
            $compactLength = strlen($compact);
            for ($position = 0; $position <= min(16, $compactLength - ($markerLength - 2)); ++$position) {
                for ($length = $markerLength - 2; $length <= min($compactLength - $position, $markerLength + 2); ++$length) {
                    if (levenshtein(substr($compact, $position, $length), $canonical) <= 2) {
                        $nearMarker = true;
                        break 2;
                    }
                }
            }
            if ($compact === '' || !(str_starts_with($canonical, $compact)
                || str_starts_with($compact, 'KITWORK')
                || str_starts_with($compact, 'KITRULE')
                || $boundedCandidate
                || $nearMarker)) {
                continue;
            }

            if ($state === 'before'
                && preg_match('/^<!-- BEGIN KIT WORKFLOW RULES(?: \((?:(?!-->|<!--).)*\))? -->[ \t]*$/D', $line, $match)) {
                $state = 'inside';
                $start = $offset;
                continue;
            }
            if ($state === 'inside' && preg_match('/^'.preg_quote(self::KIT_END, '/').'[ \t]*$/D', $line)) {
                $state = 'after';
                $end = $offset + strlen(self::KIT_END);
                continue;
            }

            return null;
        }

        return $state === 'after' ? [$start, $end, substr($contents, $start, $end - $start)] : null;
    }

    private function registerOpenCodeAgents(string $kitRoot, string $targetPath, OutputInterface $output): void
    {
        $agents = ['workflow-orchestrator', 'workflow-explorer', 'workflow-worker', 'workflow-verifier'];
        $configPath = $targetPath.'/opencode.json';
        if (is_link($configPath) || (file_exists($configPath) && !is_file($configPath))) {
            $output->writeln('<comment>warning: opencode.json is a link or wrong type; held without reading or changing it.</comment>');
        } elseif (!file_exists($configPath)) {
            $example = $kitRoot.'/docs/opencode.example.json';
            $exampleContents = !is_link($kitRoot.'/docs') && !is_link($example) && is_file($example)
                ? @file_get_contents($example) : false;
            $exampleConfig = $exampleContents === false ? null : json_decode($exampleContents, true);
            $exampleAgents = is_array($exampleConfig) && is_array($exampleConfig['agents'] ?? null)
                ? array_keys($exampleConfig['agents']) : [];
            if ($exampleContents !== false && array_diff($agents, $exampleAgents) === []
                && @file_put_contents($configPath, $exampleContents) !== false) {
                $output->writeln('  created opencode.json from the example; no manual merge is needed for this config.');
            } else {
                $output->writeln('<comment>warning: opencode.json not created; the example is unsafe, unreadable, incomplete or could not be written. Review the configuration manually.</comment>');
            }
        } else {
            $contents = @file_get_contents($configPath);
            $decoded = $contents === false ? null : json_decode($contents, true);
            $defined = is_array($decoded) && isset($decoded['agents']) && is_array($decoded['agents'])
                ? array_keys($decoded['agents'])
                : [];
            $missing = array_values(array_diff($agents, $defined));
            if (!is_array($decoded) || $decoded === []) {
                $output->writeln('<comment>warning: existing opencode.json is not readable JSON; merge the workflow agents manually from docs/opencode.example.json.</comment>');
            } elseif ($missing === []) {
                $output->writeln('  existing opencode.json already defines all four workflow agents; nothing changed.');
            } else {
                $output->writeln('<comment>warning: existing opencode.json is missing workflow agents: '.implode(', ', $missing).'; merge them manually from docs/opencode.example.json without touching host settings.</comment>');
            }
        }

        $this->verifyOpenCodeCatalog($targetPath, $agents, $output);
    }

    private function verifyOpenCodeCatalog(string $targetPath, array $agents, OutputInterface $output): void
    {
        $binary = trim((string) (shell_exec('command -v opencode 2>/dev/null') ?: ''));
        if ($binary === '') {
            $output->writeln('  opencode CLI not found on PATH; verify agent registration after reloading OpenCode:');
            $output->writeln(sprintf('    opencode api agent.list --param %s', escapeshellarg('location[directory]='.$targetPath)), OutputInterface::OUTPUT_RAW);

            return;
        }

        $raw = shell_exec(sprintf(
            '%s api agent.list --param %s 2>/dev/null',
            escapeshellarg($binary),
            escapeshellarg('location[directory]='.$targetPath),
        ));
        $ids = [];
        $decoded = json_decode((string) $raw, true);
        if (!is_array($decoded) || !isset($decoded['data']) || !is_array($decoded['data'])) {
            $output->writeln('<comment>warning: OpenCode catalog query was unavailable or returned invalid data; registration is unverified.</comment>');
            return;
        }
        foreach ($decoded['data'] as $agent) {
            if (is_array($agent) && is_string($agent['id'] ?? null)) {
                $ids[] = $agent['id'];
            }
        }

        $missing = array_values(array_diff($agents, $ids));
        if ($missing === []) {
            $output->writeln('  catalog: all four workflow agents are registered (catalog proof only, not a paid LLM proof).');
        } else {
            $output->writeln('warning: catalog reports missing workflow agents: '.implode(', ', $missing).' — reload OpenCode in the target, then re-check: opencode api agent.list --param '.escapeshellarg('location[directory]='.$targetPath), OutputInterface::OUTPUT_RAW);
        }
    }

    private function copyTree(string $source, string $target, bool $force, array &$copied, array &$skipped): void
    {
        if (is_link($source) || is_link($target) || (file_exists($target) && !is_dir($target))) {
            $skipped[] = $target;

            return;
        }

        if (!is_dir($target) && !mkdir($target, 0777, true) && !is_dir($target)) {
            throw new \RuntimeException(sprintf('Cannot create directory: %s', $target));
        }

        foreach (new \FilesystemIterator($source, \FilesystemIterator::SKIP_DOTS) as $file) {
            /** @var \SplFileInfo $file */
            if (in_array($file->getFilename(), self::SKIP, true)) {
                continue;
            }

            $destination = $target.'/'.$file->getFilename();
            if (!$file->isLink() && $file->isDir()) {
                $this->copyTree($file->getPathname(), $destination, $force, $copied, $skipped);
            } else {
                $this->copyFile($file->getPathname(), $destination, $force, $copied, $skipped);
            }
        }
    }

    private function copyFile(string $source, string $destination, bool $force, array &$copied, array &$skipped): void
    {
        $force = $force && basename($destination) !== '.gitignore';
        if (is_link($source) || !is_file($source) || is_link($destination)
            || (file_exists($destination) && (!is_file($destination) || !$force))) {
            $skipped[] = $destination;
            return;
        }

        $directory = dirname($destination);
        if (!is_dir($directory) && !mkdir($directory, 0777, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create directory: %s', $directory));
        }

        if (!copy($source, $destination)) {
            throw new \RuntimeException(sprintf('Cannot copy %s to %s', $source, $destination));
        }

        $copied[] = $destination;
    }

    private function contains(string $parent, string $path): bool
    {
        return $path === $parent || str_starts_with($path, rtrim($parent, '/').'/');
    }

    private function resolveTarget(string $path): string
    {
        $resolved = '/';
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                $resolved = dirname($resolved);
                continue;
            }

            $candidate = rtrim($resolved, '/').'/'.$part;
            if (is_link($candidate) || file_exists($candidate)) {
                // Resolve this component before a following '..': a symlink's
                // physical parent is not necessarily its lexical parent.
                $existing = realpath($candidate);
                if ($existing === false || !is_dir($existing)) {
                    throw new \RuntimeException(sprintf('Target component is dangling or not a directory: %s', $candidate));
                }
                $resolved = $existing;
            } else {
                $resolved = $candidate;
            }
        }

        return $resolved;
    }
}
