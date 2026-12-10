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
		Schema::create('orders_order_lines', function (Blueprint $table) {
			$table->id();
			$table->uuid('order_id');
			$table->uuid('product_id');
			$table->unsignedBigInteger('quantity');
			$table->unsignedInteger('position');

			// UTC wall-clock values. DATETIME avoids MySQL session-timezone conversions.
			$table->dateTime('created_at');
			$table->dateTime('updated_at');

			$table->unique(['order_id', 'product_id'], 'orders_order_lines_order_id_product_id_unique');
			$table->unique(['order_id', 'position'], 'orders_order_lines_order_id_position_unique');
			$table->foreign('order_id', 'orders_order_lines_order_id_foreign')
				->references('id')
				->on('orders')
				->cascadeOnDelete();
		});

		DB::statement(
			'ALTER TABLE orders_order_lines ADD CONSTRAINT orders_order_lines_quantity_valid CHECK (quantity >= 1 AND quantity <= 1000000)'
		);
	}

	/**
	 * Reverse the migrations.
	 */
	public function down(): void
	{
		Schema::dropIfExists('orders_order_lines');
	}
};
