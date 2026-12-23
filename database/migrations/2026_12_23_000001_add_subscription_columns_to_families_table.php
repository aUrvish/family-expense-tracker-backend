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
        Schema::table('families', function (Blueprint $table) {
            $table->string('plan', 20)->default('free')->after('currency');
            $table->unsignedInteger('member_limit_override')->nullable()->after('plan');
            $table->unsignedInteger('recurring_limit_override')->nullable()->after('member_limit_override');
            $table->unsignedInteger('owned_families_limit_override')->nullable()->after('recurring_limit_override');
            $table->unsignedInteger('history_days_override')->nullable()->after('owned_families_limit_override');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('families', function (Blueprint $table) {
            $table->dropColumn([
                'plan',
                'member_limit_override',
                'recurring_limit_override',
                'owned_families_limit_override',
                'history_days_override',
            ]);
        });
    }
};
