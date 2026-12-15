<?php

declare(strict_types=1);

namespace EnrolmentSync\Import;

use EnrolmentSync\Domain\Action;
use EnrolmentSync\Domain\Reason;

final class Summary
{
    /** @var array<string,int> */
    public array $actions = [];
    /** @var array<string,int> */
    public array $reasons = [];
    public int $total = 0;
    /** @var list<string> */
    public array $warnings = [];

    public function __construct()
    {
        foreach (Action::cases() as $a) {
            $this->actions[$a->value] = 0;
        }
        foreach (Reason::cases() as $r) {
            $this->reasons[$r->value] = 0;
        }
    }

    public function add(RowResult $r): void
    {
        $this->total++;
        $this->actions[$r->action->value]++;
        $this->reasons[$r->reason->value]++;
    }

    public function toArray(): array
    {
        return ['total' => $this->total, 'actions' => $this->actions, 'reasons' => $this->reasons, 'warnings' => $this->warnings];
    }
}