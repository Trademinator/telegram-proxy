<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proxy_instances', function (Blueprint $table): void {
            $table->collation = 'utf8mb4_bin';
            $table->string('id', 128)->primary();
            $table->string('credential_hash', 255);
            $table->unsignedBigInteger('credential_version')->default(1);
            $table->boolean('offline_notifications')->default(true);
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
        Schema::create('proxy_pairings', function (Blueprint $table): void {
            $table->collation = 'utf8mb4_bin';
            $table->string('id', 128)->primary();
            $table->string('instance_id', 128);
            $table->string('bot_id', 19);
            $table->string('user_id', 19);
            $table->timestamp('approved_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->foreign('instance_id')->references('id')->on('proxy_instances')->cascadeOnDelete();
            $table->unique(['instance_id', 'bot_id', 'user_id'], 'proxy_pairings_scope_unique');
        });
        Schema::create('proxy_message_references', function (Blueprint $table): void {
            $table->collation = 'utf8mb4_bin';
            $table->id();
            $table->string('instance_id', 128);
            $table->string('bot_id', 19);
            $table->string('user_id', 19);
            $table->string('chat_id', 20);
            $table->string('message_id', 19);
            $table->timestamp('created_at')->index();
            $table->timestamp('expires_at')->index();
            $table->foreign('instance_id')->references('id')->on('proxy_instances')->cascadeOnDelete();
            $table->unique(['instance_id', 'bot_id', 'user_id', 'chat_id', 'message_id'], 'proxy_messages_scope_unique');
        });
        Schema::create('proxy_file_references', function (Blueprint $table): void {
            $table->collation = 'utf8mb4_bin';
            $table->id();
            $table->string('instance_id', 128);
            $table->string('bot_id', 19);
            $table->string('user_id', 19);
            $table->string('chat_id', 20);
            $table->string('authorization_scope', 512);
            $table->string('authorization_version', 128);
            $table->string('etag', 512);
            $table->string('format', 128);
            $table->string('content_type', 255);
            $table->string('content_length', 19);
            $table->string('file_id', 4096);
            $table->timestamp('created_at')->index();
            $table->timestamp('expires_at')->index();
            $table->foreign('instance_id')->references('id')->on('proxy_instances')->cascadeOnDelete();
            $table->index(['instance_id', 'bot_id', 'user_id', 'chat_id'], 'proxy_files_scope_index');
        });
        foreach (['proxy_security_events', 'proxy_delivery_diagnostics'] as $name) {
            Schema::create($name, function (Blueprint $table): void {
                $table->collation = 'utf8mb4_bin';
                $table->id();
                $table->string('event', 64);
                $table->timestamp('created_at')->index();
            });
        }
        Schema::create('proxy_settings', function (Blueprint $table): void {
            $table->collation = 'utf8mb4_bin';
            $table->string('name', 64)->primary();
            $table->unsignedBigInteger('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['proxy_settings', 'proxy_delivery_diagnostics', 'proxy_security_events',
            'proxy_file_references', 'proxy_message_references', 'proxy_pairings', 'proxy_instances'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
