<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Persistence\Eloquent\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $status
 * @property string $created_at
 * @property string $updated_at
 * @property-read Collection<int, OrderLineEloquentModel> $lines
 */
final class OrderEloquentModel extends Model
{
	protected $table = 'orders';
	protected $primaryKey = 'id';
	public $incrementing = false;
	protected $keyType = 'string';
	public $timestamps = false;

	/** @var list<string> */
	protected $fillable = ['id', 'status', 'created_at', 'updated_at'];

	/**
	 * @return HasMany<OrderLineEloquentModel, $this>
	 */
	public function lines(): HasMany
	{
		return $this->hasMany(OrderLineEloquentModel::class, 'order_id', 'id')
			->orderBy('position');
	}
}
