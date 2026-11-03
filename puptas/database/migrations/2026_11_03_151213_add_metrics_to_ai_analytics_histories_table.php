<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_analytics_histories', function (Blueprint $table) {
            // How long the DeepSeek API call took, in milliseconds.
            // NULL means the record pre-dates this column or the call failed.
            $table->unsignedInteger('latency_ms')->nullable()->after('summary');

            // Optional thumbs feedback submitted by the superadmin after reading the summary.
            // NULL = no feedback given yet.
            $table->enum('feedback', ['positive', 'negative'])->nullable()->after('latency_ms');
        });
    }

    public function down(): void
    {
        Schema::table('ai_analytics_histories', function (Blueprint $table) {
            $table->dropColumn(['latency_ms', 'feedback']);
        });
    }
};
