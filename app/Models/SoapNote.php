<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SoapNote extends Model
{
    protected $fillable = [
        'encounter_id',
        'subjective',
        'objective',
        'assessment',
        'plan',
        'ai_summary',
        'ai_verified_by_doctor',
        'ai_verified_at',
        'ai_verified_by',
        'ai_context_snapshot',
        'ai_critic_report',
    ];

    public function encounter(): BelongsTo
    {
        return $this->belongsTo(Encounter::class);
    }
}
