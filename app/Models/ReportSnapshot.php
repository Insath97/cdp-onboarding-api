<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReportSnapshot extends Model
{
    protected $fillable = [
        'report_type',
        'title',
        'filters',
        'payload',
        'summary',
        'root_employee_id',
        'as_of_date',
        'created_by',
    ];

    protected $casts = [
        'filters' => 'array',
        'payload' => 'array',
        'summary' => 'array',
        'as_of_date' => 'date',
    ];

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function rootEmployee(): BelongsTo
    {
        return $this->belongsTo(Employee::class, 'root_employee_id');
    }
}
