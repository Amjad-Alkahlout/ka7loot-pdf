<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('upload_files', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('upload_session_id')->constrained('upload_sessions')->cascadeOnDelete();
            $table->string('client_file_id', 64);
            $table->string('original_name', 255);
            $table->unsignedBigInteger('declared_size')->nullable();
            $table->unsignedBigInteger('stored_size')->nullable();
            $table->string('detected_mime', 100)->nullable();
            $table->char('sha256', 64)->nullable();
            $table->string('status', 16)->default('uploading')->index();
            $table->string('error_code', 40)->nullable();
            $table->string('storage_path')->nullable();
            $table->string('thumb_status', 16)->default('none');
            $table->timestamps();

            $table->unique(['upload_session_id', 'client_file_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_files');
    }
};
