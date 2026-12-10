<?php

declare(strict_types=1);

namespace Manager\Orders\Infrastructure\Api\Requests;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Manager\Orders\Domain\ValueObject\Quantity;
use Manager\Orders\Infrastructure\Api\Responses\OrderProblemResponse;

final class CreateOrderRequest extends FormRequest
{
	public function authorize(): bool
	{
		return true;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function rules(): array
	{
		return [
			'lines' => ['required', 'array', 'min:1'],
			'lines.*' => ['required', 'array'],
			'lines.*.productId' => ['required', 'uuid'],
			'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:' . Quantity::MAX],
			'id' => ['prohibited'],
			'status' => ['prohibited'],
		];
	}

	/**
	 * @return list<array{productId: string, quantity: int}>
	 */
	public function lines(): array
	{
		/** @var array<int, array{productId: string, quantity: int}> $lines */
		$lines = $this->validated('lines');

		return array_values(array_map(
			static fn (array $line): array => [
				'productId' => (string) $line['productId'],
				'quantity' => (int) $line['quantity'],
			],
			$lines
		));
	}

	protected function failedValidation(Validator $validator): void
	{
		$quantity = $this->quantityAboveMaximum();

		if ($quantity !== null) {
			throw new HttpResponseException(OrderProblemResponse::quantityExceedsMaximum($quantity));
		}

		/** @var array<string, list<string>> $errors */
		$errors = $validator->errors()->toArray();

		throw new HttpResponseException(OrderProblemResponse::validationFailed($errors));
	}

	private function quantityAboveMaximum(): ?int
	{
		$lines = $this->input('lines');

		if (!is_array($lines)) {
			return null;
		}

		foreach ($lines as $line) {
			if (!is_array($line) || !isset($line['quantity'])) {
				continue;
			}

			$quantity = $this->integerQuantity($line['quantity']);

			if ($quantity !== null && $quantity > Quantity::MAX) {
				return $quantity;
			}
		}

		return null;
	}

	private function integerQuantity(mixed $quantity): ?int
	{
		if (is_int($quantity)) {
			return $quantity;
		}

		if (!is_string($quantity)) {
			return null;
		}

		$validatedInteger = filter_var($quantity, FILTER_VALIDATE_INT);

		return is_int($validatedInteger) ? $validatedInteger : null;
	}
}
