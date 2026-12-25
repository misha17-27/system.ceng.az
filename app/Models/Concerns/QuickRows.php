<?php

namespace App\Models\Concerns;

/** For what pages read by the thousand: lines of an estimate, of the drawings, of the schedule. */
trait QuickRows
{
    /**
     * Eloquent builds the object of every row from nothing: its casts, its defaults, its table, always the same ones. That takes longer than the database needs for the rows.
     * A copy of the empty object that asks for them is no different, and is there ten times as fast. Only the event about every row that was read is left out: nobody here listens to it.
     */
    public function newFromBuilder($attributes = [], $connection = null)
    {
        if ($this->exists || $this->relations) {
            return parent::newFromBuilder($attributes, $connection);
        }
        $model = clone $this;
        $model->exists = true;
        $model->attributes = $model->original = (array) $attributes;
        $model->connection = $connection ?? $this->connection;

        return $model;
    }

    /** Plain columns, and what the row belongs to, at once. Eloquent looks for casts, mutators and dates first, every time, and that takes ten times longer. */
    public function getAttribute($key)
    {
        if (array_key_exists($key, $this->attributes) && $key !== self::CREATED_AT && $key !== self::UPDATED_AT) {
            [$value, $cast] = [$this->attributes[$key], $this->casts[$key] ?? null];
            if ($value === null || $cast === null) {
                return $value;
            }
            if ($cast === 'integer') {
                return (int) $value;
            }
            if ($cast === 'boolean') {
                return (bool) $value;
            }
            if ($cast === 'decimal:4') {
                return (string) decimal($value);
            }
        }

        return $this->relations[$key] ?? parent::getAttribute($key);
    }

    /** The day as it is in the database: "2027-03-10". A schedule has thousands of days, and only numbers are made of them. */
    public function day(string $field): string
    {
        return substr($this->attributes[$field], 0, 10);
    }
}
