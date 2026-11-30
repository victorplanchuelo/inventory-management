<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class() extends Migration {
	/**
	 * Run the migrations.
	 */
	public function up(): void
	{
		Schema::create('inventory_stock_mutation_fence', function (Blueprint $table) {
			$table->unsignedTinyInteger('id')->primary();

			// UTC wall-clock value. DATETIME avoids MySQL session-timezone conversions.
			$table->dateTime('fence_until')->nullable();
		});

		DB::table('inventory_stock_mutation_fence')->insert([
			'id' => 1,
			'fence_until' => null,
		]);
	}

	/**
	 * Reverse the migrations.
	 */
	public function down(): void
	{
		Schema::dropIfExists('inventory_stock_mutation_fence');
	}
};
