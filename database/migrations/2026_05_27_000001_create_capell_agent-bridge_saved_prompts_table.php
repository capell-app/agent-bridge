<?php

declare(strict_types=1);

use Capell\Core\Support\TableName;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (TableName::existsAndIsOwned('capell_agent_bridge_saved_prompts', basename(__FILE__, '.php'))) {
            return;
        }

        Schema::create(TableName::resolve('capell_agent_bridge_saved_prompts'), function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->text('description')->nullable();
            $table->json('form_state');
            $table->longText('prompt');
            $table->morphs('user', TableName::index('capell_agent_bridge_saved_prompts', ['user_type', 'user_id'], 'index'));
            $table->timestamps();

            $table->index(['user_type', 'user_id', 'name'], TableName::index('capell_agent_bridge_saved_prompts', ['user_type', 'user_id', 'name'], 'index'));
        });
    }

    public function down(): void
    {
        Schema::dropIfExists(TableName::resolve('capell_agent_bridge_saved_prompts'));
    }
};
