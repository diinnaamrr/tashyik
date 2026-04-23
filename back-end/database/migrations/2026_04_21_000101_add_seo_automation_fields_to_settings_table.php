<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    //comment
    public function up(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->boolean('ai_blog_automation_enabled')->default(false);
            $table->unsignedInteger('ai_blog_daily_limit')->default(1);
            $table->unsignedInteger('ai_blog_monthly_limit')->default(20);
            $table->text('ai_blog_prompt')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('settings', function (Blueprint $table) {
            $table->dropColumn([
                'ai_blog_automation_enabled',
                'ai_blog_daily_limit',
                'ai_blog_monthly_limit',
                'ai_blog_prompt',
            ]);
        });
    }
};
