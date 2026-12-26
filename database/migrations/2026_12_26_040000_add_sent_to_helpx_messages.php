<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What went to the service for an answer, encrypted. Answers from before have nothing here.
        Schema::table('helpx_messages', function (Blueprint $table): void {
            $table->longText('sent')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('helpx_messages', function (Blueprint $table): void {
            $table->dropColumn('sent');
        });
    }
};
