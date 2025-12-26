<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('articles', function (Blueprint $table) {
            $table->id();
            $table->string('source_url')->nullable()->index();
            $table->string('title');
            $table->text('summary')->nullable();
            $table->longText('content_html');
            $table->longText('content_text');
            $table->boolean('updated')->default(false)->index();
            $table->json('references')->nullable();
            $table->unsignedBigInteger('original_id')->nullable()->index();
            $table->foreign('original_id')->references('id')->on('articles')->onDelete('cascade');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('articles');
    }
};
