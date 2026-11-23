<?php

namespace App\Models\Concerns;

use App\Exceptions\L4ReadOnlyException;
use Illuminate\Database\Eloquent\Model;

/**
 * Modèle Eloquent en LECTURE SEULE STRICTE.
 *
 * Utilisé pour NarrationJob (table `narration_jobs` de L3) : tout appel à
 * save()/create()/delete()/updateOrCreate()... lève une exception.
 * Les lectures (find, where, get, first...) fonctionnent normalement.
 */
abstract class ReadOnlyModel extends Model
{
    public function save(array $options = [])
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public static function create(array $attributes = [])
    {
        throw new L4ReadOnlyException((new static)->getTable());
    }

    public static function forceCreate(array $attributes = [])
    {
        throw new L4ReadOnlyException((new static)->getTable());
    }

    public function update(array $attributes = [], array $options = [])
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public function delete()
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public function forceDelete()
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public function restore()
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public function push()
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        throw new L4ReadOnlyException($this->getTable());
    }

    public function newEloquentBuilder($query)
    {
        return new ReadOnlyBuilder($query);
    }
}
