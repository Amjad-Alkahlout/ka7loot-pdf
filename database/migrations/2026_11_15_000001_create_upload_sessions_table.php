<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upload_sessions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('guest_key', 64)->nullable()->index();
            $table->string('tool', 40);
            $table->string('status', 16)->default('open')->index();
            $table->unsignedInteger('max_files');
            $table->unsignedBigInteger('max_total_bytes');
            $table->unsignedBigInteger('max_file_bytes');
            $table->timestamp('expires_at')->index();
            $table->timestamps();

            $table->index('user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_sessions');
    }
};
