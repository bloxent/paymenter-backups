<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ext_bloxent_backups_places', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 100);
            $table->string('kind', 10);
            $table->text('config');
            $table->boolean('is_active')->default(true);
            $table->string('problem', 250)->nullable();
            $table->timestamps();
        });
        Schema::create('ext_bloxent_backups_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->string('state', 10)->index();
            $table->string('by', 10)->default('clock');
            $table->string('step', 120)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->char('sum', 64)->nullable();
            $table->unsignedInteger('tables')->default(0);
            $table->unsignedBigInteger('rows')->default(0);
            $table->unsignedInteger('files')->default(0);
            $table->json('at')->nullable();
            $table->string('problem', 250)->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->boolean('look')->default(false);
            $table->boolean('here')->default(false);
            $table->timestamps();
        });
        Schema::create('ext_bloxent_backups_keys', function (Blueprint $table): void {
            $table->id();
            $table->text('key');
            $table->dateTime('kept_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['places', 'runs', 'keys'] as $one) {
            Schema::dropIfExists("ext_bloxent_backups_$one");
        }
    }
};
