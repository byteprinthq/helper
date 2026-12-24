<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('helpx_talks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('user_id');
            $table->text('title');
            $table->timestamps();
            $table->index(['server_id', 'user_id', 'updated_at']);
            $table->foreign('server_id')->references('id')->on('servers')->cascadeOnDelete();
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
        });
        // What people wrote and what came back is encrypted, like everything below that may hold a piece of a server.
        Schema::create('helpx_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('talk_id')->constrained('helpx_talks')->cascadeOnDelete();
            $table->string('who', 10);
            $table->longText('text');
            $table->text('steps')->nullable();
            $table->string('state', 10);
            $table->string('problem', 40)->nullable();
            $table->timestamps();
        });
        Schema::create('helpx_proposals', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('talk_id')->constrained('helpx_talks')->cascadeOnDelete();
            $table->foreignId('message_id')->constrained('helpx_messages')->cascadeOnDelete();
            $table->unsignedInteger('server_id')->index();
            $table->unsignedInteger('user_id');
            $table->string('kind', 10);
            $table->longText('data');
            $table->string('state', 10);
            // The file as it was before the press.
            $table->longText('copy')->nullable();
            $table->timestamp('ran_at')->nullable();
            $table->timestamps();
        });
        // Only numbers. It stays when a talk is deleted, so nobody gets round a limit that way.
        Schema::create('helpx_use', function (Blueprint $table): void {
            $table->id();
            $table->date('day');
            $table->unsignedInteger('user_id');
            $table->unsignedInteger('server_id');
            $table->unsignedInteger('questions')->default(0);
            $table->unsignedBigInteger('tokens_in')->default(0);
            $table->unsignedBigInteger('tokens_out')->default(0);
            $table->unique(['day', 'user_id', 'server_id']);
        });
    }

    public function down(): void
    {
        foreach (['helpx_use', 'helpx_proposals', 'helpx_messages', 'helpx_talks'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
