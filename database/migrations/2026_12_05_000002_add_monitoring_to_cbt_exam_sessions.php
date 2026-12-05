<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live-monitor fields: autosaved answers, heartbeat, focus-loss count, device.
 */
return new class extends Migration
{
    private array $columns = [
        'answers', 'answeredCount', 'totalQuestions', 'currentIndex',
        'lastSeenAt', 'focusLost', 'ipAddress', 'userAgent', 'submittedBy', 'extraMinutes',
    ];

    public function up(): void
    {
        Schema::table('cbt_exam_sessions', function (Blueprint $table) {
            if (! Schema::hasColumn('cbt_exam_sessions', 'answers')) {
                $table->longText('answers')->nullable()->after('masterId');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'answeredCount')) {
                $table->unsignedInteger('answeredCount')->default(0)->after('answers');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'totalQuestions')) {
                $table->unsignedInteger('totalQuestions')->default(0)->after('answeredCount');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'currentIndex')) {
                $table->unsignedInteger('currentIndex')->default(0)->after('totalQuestions');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'lastSeenAt')) {
                $table->dateTime('lastSeenAt')->nullable()->after('currentIndex');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'focusLost')) {
                $table->unsignedInteger('focusLost')->default(0)->after('lastSeenAt');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'ipAddress')) {
                $table->string('ipAddress', 45)->nullable()->after('focusLost');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'userAgent')) {
                $table->string('userAgent', 255)->nullable()->after('ipAddress');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'submittedBy')) {
                $table->string('submittedBy', 20)->nullable()->after('userAgent');
            }
            if (! Schema::hasColumn('cbt_exam_sessions', 'extraMinutes')) {
                $table->unsignedInteger('extraMinutes')->default(0)->after('submittedBy');
            }
        });
    }

    public function down(): void
    {
        Schema::table('cbt_exam_sessions', function (Blueprint $table) {
            foreach ($this->columns as $column) {
                if (Schema::hasColumn('cbt_exam_sessions', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
