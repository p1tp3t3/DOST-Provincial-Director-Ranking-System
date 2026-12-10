<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// A province's classification over time: each row is "this classification
// from effective_year on", so a move changes the rankings from a chosen year
// and leaves the earlier years as they were ranked. effective_year 0 is the
// classification the province had before its first move. A province with no
// rows has never moved: provinces.category applies to every year. See
// ProvinceClassification and ProvinceClassificationService.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('province_classifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('province_id')->constrained('provinces')->cascadeOnDelete();
            $table->unsignedSmallInteger('effective_year');
            $table->string('category', 16);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('note', 500)->nullable();
            $table->timestamps();

            $table->unique(['province_id', 'effective_year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('province_classifications');
    }
};
