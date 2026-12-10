<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Sancion extends Model
{
    use SoftDeletes;

    protected $table = 'sanciones';

    protected $fillable = [
        'rule_id',
        'departament_id',
        'description',
        'incident_date',
        'status',
        'resolved_date',
        'resolution_notes',
    ];

    protected $casts = [
        'status' => 'integer',
    ];

    public $appends = ['status_label', 'status_color'];

    public function rule(): BelongsTo
    {
        return $this->belongsTo(Rule::class);
    }

    public function departament(): BelongsTo
    {
        return $this->belongsTo(Departament::class, 'departament_id', 'id');
    }

    public function getStatusLabelAttribute(): string
    {
        return match ((int) $this->status) {
            1 => 'Registrada',
            2 => 'Cumplida',
            3 => 'Anulada',
            default => '—',
        };
    }

    public function getStatusColorAttribute(): string
    {
        return match ((int) $this->status) {
            1 => 'warning',
            2 => 'positive',
            3 => 'negative',
            default => 'grey',
        };
    }
}
