<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\RowClassification;

final class ImportResult
{
    /** @var array<string, int> */
    public array $counts = [
        Action::CREATE->value => 0,
        Action::UPDATE->value => 0,
        Action::UNCHANGED->value => 0,
        Action::SKIP->value => 0,
        Action::CONFLICT->value => 0,
    ];

    /** @var array<int, array<string, mixed>> */
    public array $previewRows = [];

    /** @var array<int, array<string, string>> */
    public array $rejectRows = [];

    public int $totalRows = 0;
    public int $deletedStaleEnrolments = 0;
    public bool $truncatedPreview = false;

    public function record(RowClassification $classification, bool $collectDetailed, int $maxDetailedRows): void
    {
        $this->totalRows++;
        $actionKey = $classification->action->value;
        $this->counts[$actionKey] = ($this->counts[$actionKey] ?? 0) + 1;

        if ($collectDetailed) {
            if (count($this->previewRows) < $maxDetailedRows) {
                $this->previewRows[] = $classification->toDetailedArray();
            } else {
                $this->truncatedPreview = true;
            }

            if ($classification->action === Action::SKIP || $classification->action === Action::CONFLICT) {
                if (count($this->rejectRows) < $maxDetailedRows) {
                    $reject = $classification->rawRow;
                    $reject['line'] = (string) $classification->line;
                    $reject['action'] = $classification->action->value;
                    $reject['reason'] = $classification->reason->value;
                    $reject['detail'] = $classification->detail ?? '';
                    $this->rejectRows[] = $reject;
                }
            }
        }
    }
}
