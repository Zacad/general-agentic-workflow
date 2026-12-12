<?php

declare(strict_types=1);

namespace Workflow\Domain;

final class Item
{
    /** Top-level item sections. Any other "## " heading is content or an error. */
    public const SECTIONS = ['Plan', 'Design', 'Progress', 'Decisions'];

    private const KNOWN_KEYS = [
        'id', 'kind', 'parent', 'title', 'status', 'phase', 'priority',
        'depends_on', 'owns', 'artifacts', 'approval', 'design_approval',
        'last_result', 'verified_at', 'created', 'updated', 'outcome', 'scope',
        'acceptance', 'last_approved_scope', 'automated_events',
    ];

    /**
     * @param list<string>              $dependsOn
     * @param list<string>              $owns
     * @param list<string>              $artifacts
     * @param list<string>              $scopeIn
     * @param list<string>              $scopeOut
     * @param list<string>              $acceptance
     * @param array<string, mixed>|null $lastResult
     * @param array<string, mixed>      $extra
     * @param array{outcome: string, scope_in: list<string>, scope_out: list<string>, acceptance: list<string>, depends_on: list<string>, owns: list<string>, title: string, parent: ?string}|null $lastApprovedScope
     */
    public function __construct(
        public string $id,
        public Kind $kind,
        public ?string $parent,
        public string $title,
        public Status $status,
        public Phase $phase,
        public int $priority,
        public array $dependsOn,
        public array $owns,
        public array $artifacts,
        public ?Approval $approval,
        public ?array $lastResult,
        public ?string $verifiedAt,
        public ?string $created,
        public ?string $updated,
        public string $outcome,
        public array $scopeIn,
        public array $scopeOut,
        public array $acceptance,
        public string $body,
        public array $extra = [],
        public ?array $lastApprovedScope = null,
    ) {
    }

    /**
     * Design-approval record beside the scope approval; the Approval value
     * object renders it under the design_hash key. Defaults to null so plain
     * constructions stay ungated legacy records.
     */
    public ?Approval $designApproval = null;

    /** Null means the field was absent on a legacy item. */
    public ?array $automatedEvents = null;

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data, string $body): self
    {
        $id = trim((string) ($data['id'] ?? ''));
        if ($id === '') {
            throw new InvalidItemException('Item has no id.');
        }

        $kind = Kind::tryFrom((string) ($data['kind'] ?? ''));
        if ($kind === null) {
            throw new InvalidItemException(sprintf('Item %s has an invalid kind.', $id));
        }

        $status = Status::tryFrom((string) ($data['status'] ?? Status::Draft->value));
        if ($status === null) {
            throw new InvalidItemException(sprintf('Item %s has an invalid status.', $id));
        }

        $phase = Phase::tryFrom((string) ($data['phase'] ?? Phase::Explore->value));
        if ($phase === null) {
            throw new InvalidItemException(sprintf('Item %s has an invalid phase.', $id));
        }

        $scope = is_array($data['scope'] ?? null) ? $data['scope'] : [];
        $approval = is_array($data['approval'] ?? null) ? Approval::fromArray($data['approval']) : null;
        $designApproval = is_array($data['design_approval'] ?? null) ? Approval::fromArray($data['design_approval']) : null;
        if (($approval?->provenance !== null && $approval->hashKey !== 'scope_hash')
            || ($designApproval?->provenance !== null && $designApproval->hashKey !== 'design_hash')) {
            throw new InvalidItemException('Automated approval has the wrong hash key.');
        }
        $lastResult = is_array($data['last_result'] ?? null) ? $data['last_result'] : null;
        $lastApprovedScope = self::lastApprovedScope($data['last_approved_scope'] ?? null);

        $item = new self(
            id: $id,
            kind: $kind,
            parent: self::nullableString($data['parent'] ?? null),
            title: (string) ($data['title'] ?? ''),
            status: $status,
            phase: $phase,
            priority: (int) ($data['priority'] ?? 2),
            dependsOn: self::stringList($data['depends_on'] ?? []),
            owns: self::stringList($data['owns'] ?? []),
            artifacts: self::stringList($data['artifacts'] ?? []),
            approval: $approval,
            lastResult: $lastResult,
            verifiedAt: self::nullableString($data['verified_at'] ?? null),
            created: self::nullableString($data['created'] ?? null),
            updated: self::nullableString($data['updated'] ?? null),
            outcome: (string) ($data['outcome'] ?? ''),
            scopeIn: self::stringList($scope['in'] ?? []),
            scopeOut: self::stringList($scope['out'] ?? []),
            acceptance: self::stringList($data['acceptance'] ?? []),
            body: $body,
            extra: array_diff_key($data, array_flip(self::KNOWN_KEYS)),
            lastApprovedScope: $lastApprovedScope,
        );
        $item->designApproval = $designApproval;
        if (array_key_exists('automated_events', $data)) {
            $item->automatedEvents = AutomatedEvent::validate($data['automated_events']);
        }

        return $item;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $known = [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'parent' => $this->parent,
            'title' => $this->title,
            'status' => $this->status->value,
            'phase' => $this->phase->value,
            'priority' => $this->priority,
            'depends_on' => array_values($this->dependsOn),
            'owns' => array_values($this->owns),
            'artifacts' => array_values($this->artifacts),
            'approval' => $this->approval?->toArray(),
            'design_approval' => $this->designApproval?->toArray(),
            'last_result' => $this->lastResult,
            'verified_at' => $this->verifiedAt,
            'created' => $this->created,
            'updated' => $this->updated,
            'outcome' => $this->outcome,
            'scope' => [
                'in' => array_values($this->scopeIn),
                'out' => array_values($this->scopeOut),
            ],
            'acceptance' => array_values($this->acceptance),
            'last_approved_scope' => $this->lastApprovedScope,
        ];

        if ($this->automatedEvents !== null) {
            $known['automated_events'] = AutomatedEvent::validate($this->automatedEvents);
        }
        return array_merge($this->extra, $known);
    }

    public function scopeHash(): string
    {
        $depends = array_values(array_unique($this->dependsOn));
        sort($depends, SORT_STRING);

        $scopeIn = array_values(array_unique($this->scopeIn));
        sort($scopeIn, SORT_STRING);

        $scopeOut = array_values(array_unique($this->scopeOut));
        sort($scopeOut, SORT_STRING);

        $payload = [
            'kind' => $this->kind->value,
            'parent' => $this->parent,
            'title' => $this->title,
            'outcome' => $this->outcome,
            'scope' => ['in' => $scopeIn, 'out' => $scopeOut],
            'acceptance' => array_values($this->acceptance),
            'depends_on' => $depends,
        ];

        return hash('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    public function isApproved(): bool
    {
        return $this->approval !== null && hash_equals($this->approval->hash, $this->scopeHash());
    }

    public function hasStaleApproval(): bool
    {
        return $this->approval !== null && !$this->isApproved();
    }

    /**
     * sha256 over the Design section as recorded in the body, not over any
     * remembered value. Mirrors ItemLifecycle::sections(): a repeated
     * "## Design" heading is material, so every occurrence feeds the hash even
     * though section() shows only the first one. This hash is independent of
     * scopeHash(): scope approval must survive Design changes while design
     * approval stales on them — never derive one from the other.
     */
    public function designHash(): string
    {
        // Mirror ItemLifecycle::sections(): slice between consecutive known
        // headings, so Design content ends where the next section begins and
        // a repeated "## Design" heading is still material even though
        // section() shows only the first occurrence.
        $body = str_replace("\r\n", "\n", $this->body);
        preg_match_all('/^##[ \t]+(Plan|Design|Decisions|Progress)[ \t]*$/m', $body, $matches, PREG_OFFSET_CAPTURE);

        $content = [];
        foreach ($matches[0] as $index => [$heading, $offset]) {
            if ($matches[1][$index][0] !== 'Design') {
                continue;
            }
            $start = $offset + strlen($heading);
            $end = $matches[0][$index + 1][1] ?? strlen($body);
            $content[] = trim(substr($body, $start, $end - $start));
        }

        return hash('sha256', implode("\n\n", $content));
    }

    /**
     * Raw Design spans use the same heading grammar as designHash. Eligibility
     * is deliberately conservative; this is not a Markdown renderer.
     *
     * @return array{body: string, sections: list<string>, start: ?int, content_start: ?int, end: ?int, eligible: bool, present: bool}
     */
    public static function designLayout(string $body): array
    {
        $body = str_replace("\r\n", "\n", $body);
        $masked = preg_replace_callback('/<!--(?:.*?-->|.*\z)/s', static function (array $match): string {
            return preg_replace('/[^\n]/', ' ', $match[0]);
        }, $body);
        preg_match_all('/^##[ \t]+(Plan|Design|Decisions|Progress)[ \t]*$/m', $body, $headings, PREG_OFFSET_CAPTURE);

        $fenced = [];
        $fenceDelimiters = [];
        $fence = null;
        $offset = 0;
        foreach (explode("\n", $masked) as $line) {
            $fenced[$offset] = $fence !== null;
            if (preg_match('/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $match)) {
                $marker = $match[1];
                if ($fence === null) {
                    $fence = $marker;
                    $fenceDelimiters[$offset] = true;
                } elseif ($marker[0] === $fence[0] && strlen($marker) >= strlen($fence) && trim($match[2]) === '') {
                    $fence = null;
                    $fenceDelimiters[$offset] = true;
                }
            }
            $offset += strlen($line) + 1;
        }

        $sections = [];
        $start = $contentStart = $end = null;
        $eligible = false;
        foreach ($headings[0] as $i => [$heading, $position]) {
            if ($headings[1][$i][0] !== 'Design') {
                continue;
            }
            $from = $position + strlen($heading);
            $to = $headings[0][$i + 1][1] ?? strlen($body);
            $sections[] = trim(substr($body, $from, $to - $from));
            if ($start === null) {
                $start = $position;
                $contentStart = $from;
                $end = $to;
                $eligible = substr($masked, $position, strlen($heading)) === $heading && !($fenced[$position] ?? false);
            }
        }
        $visible = $contentStart === null ? '' : substr($masked, $contentStart, $end - $contentStart);
        $substantive = false;
        $position = $contentStart ?? 0;
        foreach (explode("\n", $visible) as $line) {
            if (!($fenceDelimiters[$position] ?? false)
                && !preg_match('/^[ \t]*(?:`{3,}|~{3,})[ \t]*$/', $line)
                && (($fenced[$position] ?? false) || !preg_match('/^[ \t]*#{1,6}(?:[ \t]+.*)?[ \t]*$/', $line))
                && trim($line) !== '') {
                $substantive = true;
                break;
            }
            $position += strlen($line) + 1;
        }

        return [
            'body' => $body, 'sections' => $sections, 'start' => $start,
            'content_start' => $contentStart, 'end' => $end,
            'eligible' => $eligible, 'present' => $eligible && $substantive,
        ];
    }

    /** @return list<string> */
    public function designSections(): array
    {
        return self::designLayout($this->body)['sections'];
    }

    public function hasPresentDesign(): bool
    {
        return self::designLayout($this->body)['present'];
    }

    public function isDesignApproved(): bool
    {
        return $this->designApproval !== null && hash_equals($this->designApproval->hash, $this->designHash());
    }

    public function hasStaleDesignApproval(): bool
    {
        return $this->designApproval !== null && !$this->isDesignApproved();
    }

    public function addArtifacts(array $paths): void
    {
        foreach ($paths as $path) {
            $path = trim((string) $path);
            if ($path !== '' && !in_array($path, $this->artifacts, true)) {
                $this->artifacts[] = $path;
            }
        }
    }

    public function section(string $name): string
    {
        if (!preg_match('/^##[ \t]+'.preg_quote($name, '/').'[ \t]*$/m', $this->body, $match, PREG_OFFSET_CAPTURE)) {
            return '';
        }

        $start = $match[0][1] + strlen($match[0][0]);
        $rest = substr($this->body, $start);

        if (preg_match('/'.self::sectionBoundary($name).'/m', $rest, $next, PREG_OFFSET_CAPTURE)) {
            $rest = substr($rest, 0, $next[0][1]);
        }

        return trim($rest);
    }

    /**
     * A section ends at the next known top-level heading other than itself.
     * A repeated heading of the same name is therefore part of the section,
     * so one replacement can collapse a duplicated section.
     */
    public static function sectionBoundary(string $name): string
    {
        $others = array_values(array_filter(
            self::SECTIONS,
            static fn (string $section): bool => $section !== $name,
        ));

        if ($others === []) {
            return '^##[ \t]+';
        }

        return '^##[ \t]+(?:'.implode('|', array_map(
            static fn (string $section): string => preg_quote($section, '/'),
            $others,
        )).')[ \t]*$';
    }

    /**
     * @return list<string>
     */
    private static function stringList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }

        $list = [];
        foreach ($value as $entry) {
            if (is_scalar($entry) || $entry === null) {
                $text = trim((string) $entry);
                if ($text !== '') {
                    $list[] = $text;
                }
            }
        }

        return $list;
    }

    private static function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * @return array{outcome: string, scope_in: list<string>, scope_out: list<string>, acceptance: list<string>, depends_on: list<string>, owns: list<string>, title: string, parent: ?string}|null
     */
    private static function lastApprovedScope(mixed $value): ?array
    {
        if (!is_array($value)) {
            return null;
        }

        $outcome = trim((string) ($value['outcome'] ?? ''));
        $title = trim((string) ($value['title'] ?? ''));
        $parent = self::nullableString($value['parent'] ?? null);

        if ($outcome === '' && $title === '') {
            return null;
        }

        return [
            'outcome' => $outcome,
            'scope_in' => self::stringList($value['scope_in'] ?? []),
            'scope_out' => self::stringList($value['scope_out'] ?? []),
            'acceptance' => self::stringList($value['acceptance'] ?? []),
            'depends_on' => self::stringList($value['depends_on'] ?? []),
            'owns' => self::stringList($value['owns'] ?? []),
            'title' => $title,
            'parent' => $parent,
        ];
    }

    public function snapshotScope(): array
    {
        return [
            'outcome' => $this->outcome,
            'scope_in' => array_values($this->scopeIn),
            'scope_out' => array_values($this->scopeOut),
            'acceptance' => array_values($this->acceptance),
            'depends_on' => array_values($this->dependsOn),
            'owns' => array_values($this->owns),
            'title' => $this->title,
            'parent' => $this->parent,
        ];
    }
}
