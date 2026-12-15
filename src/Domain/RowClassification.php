<?php

declare(strict_types=1);

namespace EnrolmentSync\Domain;

final readonly class RowClassification
{
    /**
     * @param array<string, string> $rawRow
     * @param array<string, mixed> $changes
     */
    public function __construct(
        public int $line,
        public Action $action,
        public Reason $reason,
        public ?string $detail = null,
        public ?EnrolmentRecord $record = null,
        public array $rawRow = [],
        public array $changes = [],
    ) {
    }

    /**
     * @return array{line: int, action: string, reason: string}
     */
    public function toCliJsonRow(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDetailedArray(): array
    {
        return [
            'line' => $this->line,
            'action' => $this->action->value,
            'reason' => $this->reason->value,
            'detail' => $this->detail,
            'email' => $this->record?->email ?? ($this->rawRow['email'] ?? ''),
            'display_name' => $this->record?->displayName ?? trim(($this->rawRow['first_name'] ?? '') . ' ' . ($this->rawRow['last_name'] ?? '')),
            'course_code' => $this->record?->courseCode ?? ($this->rawRow['course_code'] ?? ''),
            'role' => $this->record?->role ?? ($this->rawRow['role'] ?? ''),
            'status' => $this->record?->status ?? ($this->rawRow['status'] ?? ''),
            'changes' => $this->changes,
            'raw' => $this->rawRow,
        ];
    }
}
