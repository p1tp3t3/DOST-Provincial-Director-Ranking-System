<?php

use App\Models\ClassificationVersion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Saved versions of the province classification: which classification
// (Micro / Small / Medium / Large) every province is in. Restoring one moves
// the provinces that differ, from a chosen year on (ClassificationVersionService).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('classification_versions', function (Blueprint $table) {
            $table->id();
            $table->string('label', 120);
            $table->text('note')->nullable();
            // {"version": 1, "provinces": [{"id": 1, "name": "Abra", "tier": "medium"}, ...]}
            $table->longText('payload');
            // The classification in use when versions were introduced. Locked:
            // it can't be deleted, so there is always a way back to it.
            $table->boolean('is_baseline')->default(false);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        // The classification in use right now becomes the default. On a fresh
        // database (no provinces yet) it is saved on first use instead.
        ClassificationVersion::ensureDefault();
    }

    public function down(): void
    {
        Schema::dropIfExists('classification_versions');
    }
};
