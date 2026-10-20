<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('mail_logs', function (Blueprint $table) {
            if (! Schema::hasColumn('mail_logs', 'delivered_at')) {
                $table->timestamp('delivered_at')->nullable()->after('error_message');
            }
            if (! Schema::hasColumn('mail_logs', 'opened_at')) {
                $table->timestamp('opened_at')->nullable()->after('delivered_at');
            }
            if (! Schema::hasColumn('mail_logs', 'clicked_at')) {
                $table->timestamp('clicked_at')->nullable()->after('opened_at');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('mail_logs', function (Blueprint $table) {
            $table->dropColumn(['delivered_at', 'opened_at', 'clicked_at']);
        });
    }
};
