<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = Schema::getConnection()->getDriverName();

        Schema::create('profanity_rules', function (Blueprint $table) use ($driver): void {
            if (in_array($driver, ['mysql', 'mariadb'], true)) {
                $table->charset('utf8mb4');
                $table->collation('utf8mb4_bin');
            }

            $table->id();
            $table->string('pattern', 255);
            $table->string('pattern_type', 16);
            $table->string('effect', 16)->default('block');
            $table->boolean('is_active')->default(true);
            $table->text('note')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->unique(['pattern_type', 'pattern']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('profanity_rules');
    }
};
