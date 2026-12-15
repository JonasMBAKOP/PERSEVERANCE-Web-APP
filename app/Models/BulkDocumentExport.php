<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class BulkDocumentExport extends Model
{
    use HasUuids;

    protected $fillable = [
        'user_id',
        'class_group_id',
        'document_type',
        'period_type',
        'sequence_id',
        'trimester_id',
        'student_ids',
        'status',
        'total_students',
        'processed_students',
        'output_path',
        'error_message',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'student_ids' => 'array',
            'total_students' => 'integer',
            'processed_students' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}