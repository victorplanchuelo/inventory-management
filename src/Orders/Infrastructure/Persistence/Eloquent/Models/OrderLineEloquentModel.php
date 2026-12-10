<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $order_id
 * @property string $product_id
 * @property int $quantity
 * @property int $position
 * @property string $created_at
 * @property string $updated_at
 * @property-read OrderEloquentModel $order
 */
final class OrderLineEloquentModel extends Model
{
	protected $table = 'orders_order_lines';
	protected $primaryKey = 'id';
	public $incrementing = true;
	protected $keyType = 'int';
	public $timestamps = false;

	/** @var list<string> */
	protected $fillable = ['order_id', 'product_id', 'quantity', 'position', 'created_at', 'updated_at'];

	/**
	 * @return BelongsTo<OrderEloquentModel, $this>
	 */
	public function order(): BelongsTo
	{
		return $this->belongsTo(OrderEloquentModel::class, 'order_id', 'id');
	}

	/**
	 * @return array<string, string>
	 */
	protected function casts(): array
	{
		return [
			'id' => 'integer',
			'quantity' => 'integer',
			'position' => 'integer',
		];
	}
}
