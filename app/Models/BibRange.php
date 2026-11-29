<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\HasPublicUlid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property Race $race
 */
final class BibRange extends Model
{
    use HasPublicUlid;

    protected $fillable = ['ulid', 'race_id', 'bib_from', 'bib_to'];

    protected function casts(): array
    {
        return [
            'bib_from' => 'integer',
            'bib_to' => 'integer',
        ];
    }

    /** @return BelongsTo<Race, $this> */
    public function race(): BelongsTo
    {
        return $this->belongsTo(Race::class);
    }
}
