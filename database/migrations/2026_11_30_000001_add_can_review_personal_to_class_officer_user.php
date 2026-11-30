<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('class_officer_user', function (Blueprint $table) {
            $table->boolean('can_review_personal')->default(false)->after('title');
        });
    }

    public function down(): void
    {
        Schema::table('class_officer_user', function (Blueprint $table) {
            $table->dropColumn('can_review_personal');
        });
    }
};
