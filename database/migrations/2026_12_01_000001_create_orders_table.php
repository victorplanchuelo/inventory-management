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
		Schema::create('orders', function (Blueprint $table) {
			$table->uuid('id');
			$table->string('status', 16);

			// UTC wall-clock values. DATETIME avoids MySQL session-timezone conversions.
			$table->dateTime('created_at');
			$table->dateTime('updated_at');

			$table->primary('id', 'orders_id_primary');
		});

		DB::statement(
			"ALTER TABLE orders ADD CONSTRAINT orders_status_valid CHECK (status IN ('pending', 'confirmed', 'cancelled'))"
		);
	}

	/**
	 * Reverse the migrations.
	 */
	public function down(): void
	{
		Schema::dropIfExists('orders');
	}
};
