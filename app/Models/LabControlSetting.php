<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The single administrator lab-controls row (`public.lab_control_settings`,
 * application connection). The database allows only the ID 'singleton'.
 *
 * Nothing is mass assignable: the administrator action sets the values,
 * including the acting user, with forceFill() on the server.
 *
 * @property-read string $id
 * @property-read bool $vulnerable_mode_enabled
 * @property-read int|null $updated_by_user_id
 * @property-read CarbonImmutable $updated_at
 */
class LabControlSetting extends Model
{
    public const string SINGLETON_ID = 'singleton';

    /**
     * Only an update time is kept.
     */
    public const CREATED_AT = null;

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * The column is timestamptz and the PostgreSQL session time zone can
     * differ from the application's, so timestamps carry their offset.
     *
     * @var string
     */
    protected $dateFormat = 'Y-m-d H:i:sP';

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'vulnerable_mode_enabled' => 'boolean',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The administrator who last changed the setting (null for the initial setting).
     *
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
