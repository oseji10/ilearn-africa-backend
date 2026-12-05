<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per exam attempt. Holds the server-side start/end time so the
 * countdown cannot be paused or reset from the browser, and makes
 * submission idempotent (a retried submit returns the same result).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cbt_exam_sessions')) {
            return;
        }

        Schema::create('cbt_exam_sessions', function (Blueprint $table) {
            $table->id('sessionId');
            $table->unsignedBigInteger('examId');
            $table->string('clientId');
            $table->unsignedInteger('seed');
            $table->dateTime('startedAt');
            $table->dateTime('endsAt')->nullable();
            $table->dateTime('submittedAt')->nullable();
            $table->unsignedBigInteger('masterId')->nullable();
            $table->timestamps();

            $table->index(['examId', 'clientId', 'submittedAt']);
            $table->foreign('examId')->references('examId')->on('cbt_exams')->onDelete('cascade');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cbt_exam_sessions');
    }
};
