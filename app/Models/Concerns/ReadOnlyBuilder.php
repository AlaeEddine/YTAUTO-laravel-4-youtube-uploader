<?php

namespace App\Models\Concerns;

use App\Exceptions\L4ReadOnlyException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Builder Eloquent en LECTURE SEULE : tout appel de méthode d'écriture
 * (insert / update / delete / truncate / upsert / increment...) est bloqué.
 *
 * Complète App\Models\Concerns\ReadOnlyModel qui bloque les écritures au
 * niveau du modèle (save, create, delete...).
 */
class ReadOnlyBuilder extends Builder
{
    /** Méthodes d'écriture bloquées (niveau query builder inclus). */
    protected const BLOCKED_METHODS = [
        'insert', 'insertGetId', 'insertOrIgnore', 'insertUsing',
        'update', 'updateOrIgnore', 'updateFrom', 'updateOrInsert',
        'upsert', 'delete', 'forceDelete', 'truncate',
        'increment', 'decrement', 'incrementEach', 'decrementEach',
        'drop', 'dropIfExists', 'rename', 'renameColumn', 'dropColumn',
        'fromQuery', 'fromWriteConnection',
    ];

    public function insert(array $values)
    {
        throw new L4ReadOnlyException($this->model->getTable());
    }

    public function insertGetId(array $values, $sequence = null)
    {
        throw new L4ReadOnlyException($this->model->getTable());
    }

    public function update(array $values)
    {
        throw new L4ReadOnlyException($this->model->getTable());
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        throw new L4ReadOnlyException($this->model->getTable());
    }

    public function delete()
    {
        throw new L4ReadOnlyException($this->model->getTable());
    }

    public function truncate()
    {
        throw new L4ReadOnlyException($this->model->getTable());
    }

    public function __call($method, $parameters)
    {
        if (in_array($method, static::BLOCKED_METHODS, true)) {
            throw new L4ReadOnlyException($this->model->getTable());
        }

        return parent::__call($method, $parameters);
    }
}
