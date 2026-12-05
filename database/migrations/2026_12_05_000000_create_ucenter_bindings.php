<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ucenter_bindings', function (Blueprint $table): void {
            $table->char('instance', 64);
            $table->unsignedBigInteger('ucenter_uid');
            $table->unsignedInteger('user_id');
            $table->primary(['instance', 'ucenter_uid']);
            $table->unique(['instance', 'user_id']);
            $table->foreign('user_id')->references('uid')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ucenter_bindings');
    }
};
