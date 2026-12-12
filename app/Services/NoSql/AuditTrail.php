<?php

namespace App\Services\NoSql;

use App\Models\User;
use Illuminate\Support\Str;

class AuditTrail
{
    public function __construct(private Outbox $outbox) {}

    public function record(string $action, ?User $user = null, ?string $subject = null, string $outcome = 'SUCCESS', ?string $anonymousActor = null): void
    {
        if (! config('nosql.strict_srs')) {
            return;
        }
        $this->outbox->bestEffort(fn () => $this->outbox->record('audit:'.Str::ulid(), 'audit.recorded', [
            'user' => $user ? (string) $user->getKey() : ($anonymousActor ?? 'anonymous'),
            'action' => $action,
            'subject' => $subject ?? '',
            'outcome' => $outcome,
            'retention' => config('nosql.audit_retention'),
        ]));
    }
}
