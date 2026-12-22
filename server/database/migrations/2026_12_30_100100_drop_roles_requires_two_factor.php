<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Contract step for ADR 0027: two-factor sign-in is each user's choice, so
 * roles.requires_two_factor has been neither read nor written since that
 * release. The deployed release doesn't use it either, so it goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('roles', function (Blueprint $table): void {
            $table->dropColumn('requires_two_factor');
        });
    }

    public function down(): void
    {
        throw new LogicException('The column is gone for good; not reversed (expand/contract).');
    }
};
