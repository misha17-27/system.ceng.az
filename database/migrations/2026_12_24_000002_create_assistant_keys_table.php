<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // With a key a program with artificial intelligence asks the system questions in the name of one person. The key itself is shown once and kept nowhere.
        Schema::create('assistant_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->index()->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('hash', 64)->unique();
            // The end of the key, to tell one from another on the page.
            $table->string('tail', 4);
            $table->timestamp('expires_at');
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        // What a person asks goes to a service abroad, so the director decides who may.
        Schema::table('users', fn (Blueprint $table) => $table->boolean('can_use_assistant')->default(false));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('can_use_assistant'));
        Schema::dropIfExists('assistant_keys');
    }
};
