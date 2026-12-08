<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Administrative audit log: one row per audited action, in `public.audit_logs`
 * on the application connection. Written only through App\Models\AuditLog::record(),
 * inside the transaction of the change it records, and never updated or deleted
 * by the application. Readable only by Super Admins (AuditLogPolicy).
 *
 * Stored: when, where from (web or server command), who acted and on which
 * account (user IDs plus a snapshot of their display name at that moment),
 * the action, and allowlisted details. Deliberately no column for email
 * addresses, passwords or hashes, form values, SQL, bindings, IP addresses or
 * browser details. Accounts named in the log cannot be deleted (RESTRICT).
 *
 * Allowed values are listed literally (not read from the enums) so this
 * migration keeps its meaning if an enum changes later. The named CHECK
 * constraints are PostgreSQL-only, as in create_comparison_records_table.
 * The lab account receives nothing: the lab-hardening checks already cover
 * every relation in `public`.
 */
return new class extends Migration
{
    public const string ROLLBACK_REFUSED_MESSAGE = 'Rollback refused: the audit log contains entries. '
        .'The audit trail is never dropped by a migration.';

    /**
     * Named CHECK constraints (PostgreSQL), name => condition.
     *
     * @var array<string, string>
     */
    private const array CHECKS = [
        // A server command has no acting account; a web action always has one.
        'audit_logs_actor_matches_source' => "(actor_source = 'console') = (actor_user_id IS NULL)",
        // A display-name snapshot exactly when an account is referenced.
        'audit_logs_actor_name_matches_actor' => '(actor_user_id IS NULL) = (actor_name IS NULL)',
        'audit_logs_target_name_matches_target' => '(target_user_id IS NULL) = (target_name IS NULL)',
        // Lab actions concern no account; every account action has a target.
        'audit_logs_target_matches_action' => "(action LIKE 'lab.%') = (target_user_id IS NULL)",
        'audit_logs_details_is_object' => "jsonb_typeof(details) = 'object'",
    ];

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->timestampTz('occurred_at')->useCurrent();
            $table->enum('actor_source', ['web', 'console']);
            $table->foreignId('actor_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('actor_name')->nullable();
            $table->enum('action', [
                'super_admin.created',
                'account.created',
                'account.updated',
                'account.password_changed',
                'account.role_changed',
                'account.activated',
                'account.deactivated',
                'lab.vulnerable_mode_changed',
                'lab.data_reset',
            ]);
            $table->foreignId('target_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('target_name')->nullable();
            $table->jsonb('details')->default('{}');

            // B-tree indexes are scanned backwards for newest-first ordering.
            $table->index(['occurred_at', 'id'], 'audit_logs_occurred_at_index');
            $table->index('actor_user_id', 'audit_logs_actor_user_id_index');
            $table->index('target_user_id', 'audit_logs_target_user_id_index');
        });

        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (self::CHECKS as $name => $condition) {
            DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT {$name} CHECK ({$condition})");
        }
    }

    /**
     * Reverse the migrations.
     *
     * Refused while the audit log has any entry, so the audit trail is never
     * dropped silently. An empty table may be dropped.
     */
    public function down(): void
    {
        if (Schema::hasTable('audit_logs') && DB::table('audit_logs')->exists()) {
            throw new RuntimeException(self::ROLLBACK_REFUSED_MESSAGE);
        }

        Schema::dropIfExists('audit_logs');
    }
};
