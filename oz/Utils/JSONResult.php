<?php

/**
 * Copyright (c) 2017-present, Emile Silas Sare
 *
 * This file is part of OZone package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace OZONE\Core\Utils;

use Gobl\DBAL\Types\Utils\JsonOfInterface;
use Override;
use PHPUtils\Interfaces\ArrayCapableInterface;
use PHPUtils\Json;
use PHPUtils\Traits\ArrayCapableTrait;

/**
 * Class JSONResult.
 */
class JSONResult implements ArrayCapableInterface, JsonOfInterface
{
	use ArrayCapableTrait;

	/**
	 * @var int success code
	 */
	public const int SUCCESS = 0;

	/**
	 * @var int error code
	 */
	public const int ERROR = 1;

	protected int $error;
	protected string $msg;
	protected array $data;

	/**
	 * JSONResult constructor.
	 */
	public function __construct()
	{
		$this->error = static::SUCCESS;
		$this->msg   = 'OK';
		$this->data  = [];
	}

	/**
	 * Checks if the result is an error.
	 */
	public function isError(): bool
	{
		return $this->error === static::ERROR;
	}

	/**
	 * Checks if the result is done.
	 */
	public function isDone(): bool
	{
		return $this->error === static::SUCCESS;
	}

	/**
	 * Sets an error message.
	 *
	 * @param string $msg the error message
	 *
	 * @return $this
	 */
	public function setError(string $msg = 'OZ_ERROR_INTERNAL'): static
	{
		$this->error = static::ERROR;
		$this->msg   = $msg;

		return $this;
	}

	/**
	 * Sets a successful message.
	 *
	 * @param string $msg the message
	 *
	 * @return $this
	 */
	public function setDone(string $msg = 'OK'): static
	{
		$this->error = static::SUCCESS;
		$this->msg   = $msg;

		return $this;
	}

	/**
	 * Sets the result data.
	 *
	 * @param array|ArrayCapableInterface $data the data
	 *
	 * @return $this
	 */
	public function setData(array|ArrayCapableInterface $data): static
	{
		$this->data = $data instanceof ArrayCapableInterface ? $data->toArray() : $data;

		return $this;
	}

	/**
	 * Sets a custom key/value to the result data.
	 *
	 * @param string $key   the key name
	 * @param mixed  $value the value to be added
	 *
	 * @return $this
	 */
	public function setDataKey(string $key, mixed $value): static
	{
		if (!empty($key)) {
			$this->data[$key] = $value;
		}

		return $this;
	}

	/**
	 * Gets the result data.
	 */
	public function getData(): array
	{
		return $this->data;
	}

	/**
	 * Gets a custom key/value from the result data.
	 *
	 * @param string $key the key name
	 */
	public function getDataKey(string $key, mixed $def = null): mixed
	{
		return $this->data[$key] ?? $def;
	}

	/**
	 * Merge json result from a given instance.
	 *
	 * @return $this
	 */
	public function merge(self $other): static
	{
		$this->error = $other->error;
		$this->msg   = $other->msg;
		$this->data  = \array_merge($this->data, $other->data);

		return $this;
	}

	#[Override]
	public function toArray(): array
	{
		return [
			'error' => $this->error,
			'msg'   => $this->msg,
			'data'  => $this->data,
		];
	}

	/**
	 * The result as JSON reads it: its `data` an object even when empty, which a PHP array alone
	 * writes as `[]` -- every answer with no data was a list where a reader reads a map.
	 *
	 * @return array<string, mixed>
	 */
	#[Override]
	public function jsonSerialize(): array
	{
		$result         = $this->toArray();
		$result['data'] = Json::map($this->data);

		return $result;
	}

	#[Override]
	public static function revive(mixed $payload): static
	{
		$r = new static();

		if (\is_array($payload)) {
			$err = static::SUCCESS;

			if (isset($payload['error'])) {
				$err = $payload['error'] ? static::ERROR : static::SUCCESS;
			}

			$r->error = $err;
			$r->msg   = $payload['msg'] ?? 'OK';
			$r->data  = $payload['data'] ?? [];
		}

		return $r;
	}
}
