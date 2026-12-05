<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ExamSession extends Model
{
    protected $table = 'cbt_exam_sessions';

    protected $primaryKey = 'sessionId';

    protected $fillable = [
        'examId',
        'clientId',
        'seed',
        'startedAt',
        'endsAt',
        'submittedAt',
        'masterId',
    ];

    protected $casts = [
        'startedAt' => 'datetime',
        'endsAt' => 'datetime',
        'submittedAt' => 'datetime',
    ];
}
