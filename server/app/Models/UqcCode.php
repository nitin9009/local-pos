<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A GST Unit Quantity Code (ADR 0026 §2). A platform master: the runtime
 * user may only read it, and rows change only by migration.
 *
 * @property string $code three capital letters, such as KGS or PCS
 * @property string $name in English; translated where shown
 */
class UqcCode extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'code';

    protected $keyType = 'string';

    protected function performDeleteOnModel(): never
    {
        throw new LogicException('Unit quantity codes change only by migration.');
    }
}
