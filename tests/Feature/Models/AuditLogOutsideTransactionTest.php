<?php

namespace Tests\Feature\Models;

use App\Enums\AuditAction;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\TestCase;

/**
 * AuditLog::record() outside a transaction. Deliberately without a database
 * refresh trait: those wrap every test in a transaction, which would hide
 * this rule. The refusal happens before any query, so no table is needed.
 */
class AuditLogOutsideTransactionTest extends TestCase
{
    public function test_recording_outside_a_transaction_is_refused_before_anything_is_written(): void
    {
        $administrator = User::factory()->administrator()->make(['name' => 'Saved Admin']);
        $administrator->forceFill(['id' => 1])->exists = true;

        $this->assertSame(0, DB::transactionLevel());
        $this->assertThrows(
            fn () => AuditLog::record(AuditAction::LabDataReset, $administrator, null),
            LogicException::class,
            AuditLog::TRANSACTION_REQUIRED_MESSAGE,
        );
    }
}
