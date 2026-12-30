<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proxy_registration_budget', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('window_end');
            $table->unsignedInteger('attempts');
        });
        DB::table('proxy_registration_budget')->insert(['id' => 1, 'window_end' => 0, 'attempts' => 0]);
    }

    public function down(): void
    {
        if (Schema::hasTable('proxy_settings')) {
            DB::table('proxy_settings')->where('name', 'registration_attempts_per_minute')->delete();
        }
        Schema::dropIfExists('proxy_registration_budget');
    }
};
